<?php

namespace CampusDrive\Infrastructure\Storage;

use CampusDrive\Infrastructure\Queue\JobQueue;
use CampusDrive\Infrastructure\Queue\JobType;

/**
 * Removes the stored content of a file row.
 *  - S3 rows: queues one delete_object job per area (call it inside the transaction that deletes the row,
 *    so the row and the jobs disappear/appear together). Both areas are covered because a scan may be
 *    running at the same moment and could still promote the file.
 *  - Legacy local rows (transition period): the file is deleted from disk right away.
 */
final class StoredFileRemover
{
    public function __construct(private readonly JobQueue $queue, private readonly ?UploadStorage $legacy = null)
    {
    }

    /** @param array{promotion_id: string, file_path: string, storage_backend?: string} $file */
    public function remove(array $file): void
    {
        if (($file['storage_backend'] ?? 's3') === 'local') {
            ($this->legacy ?? new UploadStorage())->delete((string) $file['file_path']);

            return;
        }

        try {
            $key = ObjectKey::forFile((string) $file['promotion_id'], (string) $file['file_path']);
        } catch (\InvalidArgumentException) {
            error_log('Skipping object removal: the stored name does not match the expected format.');

            return; // no object can exist under such a name
        }
        foreach (StorageArea::cases() as $area) {
            $this->queue->enqueue(JobType::DeleteObject, null, ['area' => $area->value, 'key' => $key]);
        }
    }
}
