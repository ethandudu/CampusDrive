<?php

namespace Tests\Support;

use CampusDrive\Infrastructure\Storage\ByteRange;
use CampusDrive\Infrastructure\Storage\FileStorage;
use CampusDrive\Infrastructure\Storage\ObjectKey;
use CampusDrive\Infrastructure\Storage\ObjectMetadata;
use CampusDrive\Infrastructure\Storage\ObjectNotFoundException;
use CampusDrive\Infrastructure\Storage\ObjectStream;
use CampusDrive\Infrastructure\Storage\StorageArea;
use CampusDrive\Infrastructure\Storage\StorageException;

/** FileStorage kept in memory, for tests. Set $failures to make operations throw. */
final class InMemoryFileStorage implements FileStorage
{
    /** @var array<string, array<string, array{body: string, type: string}>> */
    public array $objects = [];

    /** @var array<string, bool> operation name => fail (put, read, downloadTo, stat, delete) */
    public array $failures = [];

    public function put(StorageArea $area, string $key, string $sourcePath, string $contentType): void
    {
        $this->check('put', $key);
        $this->objects[$area->value][$key] = ['body' => (string) file_get_contents($sourcePath), 'type' => $contentType];
    }

    public function read(StorageArea $area, string $key, ?ByteRange $range = null): ObjectStream
    {
        $this->check('read', $key);
        $object = $this->require($area, $key);
        $body = $range === null ? $object['body'] : substr($object['body'], $range->start, $range->length());
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, $body);
        rewind($stream);

        return new ObjectStream($stream, strlen($body), strlen($object['body']), $object['type'], $range);
    }

    public function downloadTo(StorageArea $area, string $key, string $destinationPath): void
    {
        $this->check('downloadTo', $key);
        file_put_contents($destinationPath, $this->require($area, $key)['body']);
    }

    public function stat(StorageArea $area, string $key): ?ObjectMetadata
    {
        $this->check('stat', $key);
        $object = $this->objects[$area->value][$key] ?? null;

        return $object === null ? null : new ObjectMetadata(strlen($object['body']), $object['type']);
    }

    public function delete(StorageArea $area, string $key): void
    {
        $this->check('delete', $key);
        unset($this->objects[$area->value][$key]);
    }

    public function has(StorageArea $area, string $key): bool
    {
        return isset($this->objects[$area->value][$key]);
    }

    private function check(string $operation, string $key): void
    {
        if (!ObjectKey::isValid($key)) {
            throw new StorageException('Invalid object key.');
        }
        if (!empty($this->failures[$operation])) {
            throw new StorageException('Simulated ' . $operation . ' failure.');
        }
    }

    /** @return array{body: string, type: string} */
    private function require(StorageArea $area, string $key): array
    {
        return $this->objects[$area->value][$key] ?? throw new ObjectNotFoundException('Object not found.');
    }
}
