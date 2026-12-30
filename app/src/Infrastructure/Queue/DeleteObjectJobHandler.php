<?php

namespace CampusDrive\Infrastructure\Queue;

use CampusDrive\Infrastructure\Storage\FileStorage;
use CampusDrive\Infrastructure\Storage\ObjectKey;
use CampusDrive\Infrastructure\Storage\StorageArea;
use CampusDrive\Infrastructure\Storage\StorageException;

/** Deletes one object after its database row is gone. Payload: {"area": "files|quarantine", "key": "..."}. */
final class DeleteObjectJobHandler implements JobHandler
{
    public function __construct(private readonly FileStorage $storage)
    {
    }

    public function type(): JobType
    {
        return JobType::DeleteObject;
    }

    public function handle(Job $job): void
    {
        $area = StorageArea::tryFrom((string) ($job->payload['area'] ?? ''));
        $key = (string) ($job->payload['key'] ?? '');
        if ($area === null || !ObjectKey::isValid($key)) {
            throw new PermanentJobException('Invalid delete_object payload.');
        }

        try {
            $this->storage->delete($area, $key);
        } catch (StorageException $e) {
            throw new RetryableJobException($e->getMessage(), self::backoff($job->attempts), $e);
        }
    }

    public static function backoff(int $attempts): int
    {
        return min(3600, 30 * (2 ** max(0, min($attempts - 1, 7))));
    }
}
