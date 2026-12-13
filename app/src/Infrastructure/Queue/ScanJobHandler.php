<?php

namespace CampusDrive\Infrastructure\Queue;

use Closure;
use CampusDrive\Infrastructure\Security\UploadScanner;
use CampusDrive\Infrastructure\Storage\FileStorage;
use CampusDrive\Infrastructure\Storage\ObjectKey;
use CampusDrive\Infrastructure\Storage\ObjectNotFoundException;
use CampusDrive\Infrastructure\Storage\StorageArea;
use CampusDrive\Infrastructure\Storage\StorageException;
use PDO;
use RuntimeException;

/**
 * Scans a quarantined upload, then promotes it to the "files" area (clean) or discards it (infected).
 * Fail-closed: while no verdict is available the file stays in quarantine and cannot be served.
 * Idempotent: running it again after a crash at any point leads to the same final state.
 */
final class ScanJobHandler implements JobHandler
{
    /** About 24 hours of retries with the capped backoff. */
    public const MAX_ATTEMPTS = 30;

    /**
     * @param null|Closure(array<string, mixed>, string): void $onVerdict called with the file row and 'clean' or 'infected'
     */
    public function __construct(
        private readonly PDO $db,
        private readonly FileStorage $storage,
        private readonly UploadScanner $scanner,
        private readonly ?Closure $onVerdict = null,
        private readonly ?string $tempDirectory = null,
    ) {
    }

    public function type(): JobType
    {
        return JobType::Scan;
    }

    public function handle(Job $job): void
    {
        if ($job->fileId === null) {
            throw new PermanentJobException('Scan job without file id.');
        }

        $stmt = $this->db->prepare(
            'SELECT id, user_id, promotion_id, original_name, file_path, file_type, processing_status
               FROM files WHERE id = ?'
        );
        $stmt->execute([$job->fileId]);
        $file = $stmt->fetch();

        if ($file === false) {
            // The file was deleted while waiting: make sure nothing is left in quarantine.
            $key = (string) ($job->payload['key'] ?? '');
            if (ObjectKey::isValid($key)) {
                $this->deleteQuietly(StorageArea::Quarantine, $key);
            }

            return;
        }
        if (!in_array($file['processing_status'], ['uploaded', 'scanning'], true)) {
            return; // already clean, infected or failed: nothing to do
        }

        $key = ObjectKey::forFile((string) $file['promotion_id'], (string) $file['file_path']);
        $this->setStatus($file['id'], 'scanning', ['uploaded', 'scanning']);

        $temporary = tempnam($this->tempDirectory ?? sys_get_temp_dir(), 'cdscan_');
        if ($temporary === false) {
            throw new RetryableJobException('Unable to create a temporary file.', DeleteObjectJobHandler::backoff($job->attempts));
        }

        try {
            try {
                $this->storage->downloadTo(StorageArea::Quarantine, $key, $temporary);
            } catch (ObjectNotFoundException) {
                $this->recoverMissingQuarantineObject($file, $key);

                return;
            } catch (StorageException $e) {
                $this->retryOrGiveUp($job, $file['id'], $e->getMessage(), $e);
            }

            try {
                $clean = $this->scanner->isClean($temporary);
            } catch (RuntimeException $e) {
                error_log('Upload antivirus scan failed: ' . $e->getMessage());
                $this->retryOrGiveUp($job, $file['id'], 'Antivirus scan unavailable.', $e);
            }

            if (!$clean) {
                $this->setStatus($file['id'], 'infected');
                $this->deleteQuietly(StorageArea::Quarantine, $key);
                $this->notify($file, 'infected');

                return;
            }

            $size = filesize($temporary);
            $sha256 = hash_file('sha256', $temporary);
            try {
                $this->storage->put(StorageArea::Files, $key, $temporary, (string) $file['file_type']);
            } catch (StorageException $e) {
                $this->retryOrGiveUp($job, $file['id'], $e->getMessage(), $e);
            }

            $update = $this->db->prepare(
                "UPDATE files
                    SET processing_status = 'clean', processed_at = NOW(), size_bytes = ?, sha256 = ?
                  WHERE id = ? AND processing_status IN ('uploaded', 'scanning')"
            );
            $update->execute([$size, $sha256, $file['id']]);
            if ($update->rowCount() === 0) {
                // The row vanished (or changed) while we were working: do not leave an orphan object.
                $this->deleteQuietly(StorageArea::Files, $key);
                $this->deleteQuietly(StorageArea::Quarantine, $key);

                return;
            }

            $this->deleteQuietly(StorageArea::Quarantine, $key);
            $this->notify($file, 'clean');
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * Crash recovery: the quarantine object is gone. If the clean copy exists, the previous run
     * promoted it and only the database update is missing; otherwise the upload is lost.
     *
     * @param array<string, mixed> $file
     */
    private function recoverMissingQuarantineObject(array $file, string $key): void
    {
        $promoted = $this->storage->stat(StorageArea::Files, $key);
        if ($promoted === null) {
            $this->setStatus($file['id'], 'failed');

            return;
        }

        $this->db->prepare(
            "UPDATE files SET processing_status = 'clean', processed_at = NOW(), size_bytes = ?
              WHERE id = ? AND processing_status IN ('uploaded', 'scanning')"
        )->execute([$promoted->size, $file['id']]);
    }

    /** @throws RetryableJobException|PermanentJobException always */
    private function retryOrGiveUp(Job $job, string $fileId, string $reason, \Throwable $previous): never
    {
        if ($job->attempts >= self::MAX_ATTEMPTS) {
            $this->setStatus($fileId, 'failed');
            throw new PermanentJobException('Giving up after ' . $job->attempts . ' attempts: ' . $reason, 0, $previous);
        }

        throw new RetryableJobException($reason, DeleteObjectJobHandler::backoff($job->attempts), $previous);
    }

    /** @param list<string>|null $onlyFrom only change the status when it currently has one of these values */
    private function setStatus(string $fileId, string $status, ?array $onlyFrom = null): void
    {
        $sql = 'UPDATE files SET processing_status = ?, processed_at = NOW() WHERE id = ?';
        $params = [$status, $fileId];
        if ($onlyFrom !== null) {
            $sql .= ' AND processing_status IN (' . implode(',', array_fill(0, count($onlyFrom), '?')) . ')';
            array_push($params, ...$onlyFrom);
        }
        $this->db->prepare($sql)->execute($params);
    }

    private function deleteQuietly(StorageArea $area, string $key): void
    {
        try {
            $this->storage->delete($area, $key);
        } catch (StorageException $e) {
            // The cleanup job removes leftovers later; the verdict must not depend on this.
            error_log('Could not delete a storage object: ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $file */
    private function notify(array $file, string $verdict): void
    {
        if ($this->onVerdict === null) {
            return;
        }
        try {
            ($this->onVerdict)($file, $verdict);
        } catch (\Throwable $e) {
            error_log('Scan notification failed: ' . $e->getMessage());
        }
    }
}
