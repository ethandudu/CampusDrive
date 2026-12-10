<?php

namespace CampusDrive\Infrastructure\Storage;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Throwable;

/**
 * FileStorage backed by an S3-compatible service (SeaweedFS by default).
 * Buckets are chosen by StorageArea. Uploads are limited to 10 MB by the application,
 * so a single PutObject is enough (no multipart upload).
 */
final class S3FileStorage implements FileStorage
{
    /** @param array<string, string> $buckets map of StorageArea value => bucket name */
    public function __construct(private readonly S3Client $client, private readonly array $buckets)
    {
        foreach (StorageArea::cases() as $area) {
            if (empty($buckets[$area->value])) {
                throw new StorageException('No S3 bucket configured for area ' . $area->value . '.');
            }
        }
    }

    /** Builds the storage from the constants defined by utils/config.php. */
    public static function fromConstants(): self
    {
        foreach (['S3_ACCESS_KEY', 'S3_SECRET_KEY', 'S3_BUCKET_FILES', 'S3_BUCKET_QUARANTINE'] as $name) {
            if (!defined($name)) {
                throw new StorageException('Missing S3 configuration: ' . $name . '.');
            }
        }

        $options = [
            'version' => 'latest',
            'region' => S3_REGION,
            'credentials' => ['key' => S3_ACCESS_KEY, 'secret' => S3_SECRET_KEY],
            'use_path_style_endpoint' => defined('S3_USE_PATH_STYLE') ? S3_USE_PATH_STYLE : true,
            // Recent SDK versions add checksum trailers that some S3-compatible servers reject.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'http' => ['connect_timeout' => 5, 'timeout' => 60],
        ];
        if (defined('S3_ENDPOINT')) {
            $options['endpoint'] = S3_ENDPOINT;
        }

        return new self(new S3Client($options), [
            StorageArea::Files->value => S3_BUCKET_FILES,
            StorageArea::Quarantine->value => S3_BUCKET_QUARANTINE,
        ]);
    }

    public function put(StorageArea $area, string $key, string $sourcePath, string $contentType): void
    {
        $this->assertKey($key);
        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new StorageException('Local file to upload is not readable.');
        }

        try {
            $this->client->putObject([
                'Bucket' => $this->bucket($area),
                'Key' => $key,
                'SourceFile' => $sourcePath,
                'ContentType' => $contentType,
            ]);
        } catch (Throwable $e) {
            throw $this->translate($e, 'upload');
        }
    }

    public function read(StorageArea $area, string $key, ?ByteRange $range = null): ObjectStream
    {
        $this->assertKey($key);
        $params = ['Bucket' => $this->bucket($area), 'Key' => $key];
        if ($range !== null) {
            $params['Range'] = $range->toRangeHeader();
        }

        try {
            $result = $this->client->getObject($params);
        } catch (Throwable $e) {
            throw $this->translate($e, 'read');
        }

        $stream = $result['Body']->detach();
        if (!is_resource($stream)) {
            throw new StorageException('Storage returned an unreadable body.');
        }
        if (stream_get_meta_data($stream)['seekable']) {
            rewind($stream);
        }

        $contentLength = (int) ($result['ContentLength'] ?? 0);
        $total = $contentLength;
        if ($range !== null && preg_match('#/(\d+)\z#', (string) ($result['ContentRange'] ?? ''), $m) === 1) {
            $total = (int) $m[1];
        }

        return new ObjectStream($stream, $contentLength, $total, $result['ContentType'] ?? null, $range);
    }

    public function downloadTo(StorageArea $area, string $key, string $destinationPath): void
    {
        $this->assertKey($key);

        try {
            $this->client->getObject([
                'Bucket' => $this->bucket($area),
                'Key' => $key,
                'SaveAs' => $destinationPath,
            ]);
        } catch (Throwable $e) {
            if (is_file($destinationPath)) {
                @unlink($destinationPath);
            }
            throw $this->translate($e, 'download');
        }
    }

    public function stat(StorageArea $area, string $key): ?ObjectMetadata
    {
        $this->assertKey($key);

        try {
            $result = $this->client->headObject(['Bucket' => $this->bucket($area), 'Key' => $key]);
        } catch (Throwable $e) {
            $translated = $this->translate($e, 'stat');
            if ($translated instanceof ObjectNotFoundException) {
                return null;
            }
            throw $translated;
        }

        return new ObjectMetadata(
            (int) $result['ContentLength'],
            $result['ContentType'] ?? null,
            isset($result['ETag']) ? trim((string) $result['ETag'], '"') : null,
            isset($result['LastModified']) ? \DateTimeImmutable::createFromInterface($result['LastModified']) : null,
        );
    }

    public function delete(StorageArea $area, string $key): void
    {
        $this->assertKey($key);

        try {
            $this->client->deleteObject(['Bucket' => $this->bucket($area), 'Key' => $key]);
        } catch (Throwable $e) {
            $translated = $this->translate($e, 'delete');
            if ($translated instanceof ObjectNotFoundException) {
                return; // deleting a missing object is not an error
            }
            throw $translated;
        }
    }

    private function bucket(StorageArea $area): string
    {
        return $this->buckets[$area->value];
    }

    private function assertKey(string $key): void
    {
        if (!ObjectKey::isValid($key)) {
            throw new StorageException('Invalid object key.');
        }
    }

    private function translate(Throwable $e, string $operation): StorageException
    {
        if ($e instanceof AwsException) {
            $status = $e->getStatusCode();
            $code = $e->getAwsErrorCode();
            if ($status === 404 || in_array($code, ['NoSuchKey', 'NotFound'], true)) {
                return new ObjectNotFoundException('Object not found.', 0, $e);
            }
        }

        // Never put keys or file names in the message: it ends up in the logs.
        return new StorageException('Storage ' . $operation . ' failed: ' . $e::class, 0, $e);
    }
}
