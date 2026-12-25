<?php

namespace CampusDrive\Infrastructure\Storage;

use CampusDrive\Infrastructure\Database\FileRepository;
use CampusDrive\Infrastructure\Database\RateLimitRepository;
use CampusDrive\Infrastructure\Queue\JobQueue;
use CampusDrive\Infrastructure\Queue\JobType;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Accepts an upload without scanning it: stores it in quarantine, records it as "uploaded" and queues
 * a scan job. The row and the job are created in one transaction; if anything fails the quarantine
 * object is removed again.
 */
final class UploadService
{
    /** Files of one person waiting for the scan or for an ambassador, in each promotion. */
    public const MAX_PENDING_FILES = 10;
    /** What one person can send in 24 hours, in all their promotions. A cancelled file still counts. */
    public const MAX_DAILY_BYTES = 100 * 1024 * 1024;
    private const DAY = 86400;

    /** @param int|null $promotionLimit bytes each promotion can use, null for no limit */
    public function __construct(
        private readonly PDO $db,
        private readonly FileStorage $storage,
        private readonly JobQueue $queue,
        private readonly ?int $promotionLimit = null,
    ) {
    }

    /**
     * The file is recorded under $displayName, ending with $extension (see FileName).
     *
     * @return string the new file id
     * @throws InvalidArgumentException when the target folder does not belong to the promotion
     * @throws UploadLimitException when the author or the promotion has reached a limit
     * @throws StorageException when the object could not be stored
     */
    public function submit(
        string $temporaryPath,
        string $extension,
        string $mimeType,
        string $userId,
        string $promotionId,
        string $displayName,
        ?string $folderId,
    ): string {
        if ($folderId !== null && !$this->folderBelongsToPromotion($folderId, $promotionId)) {
            throw new InvalidArgumentException('Folder does not belong to the promotion.');
        }

        $storedName = 'file_' . bin2hex(random_bytes(16)) . '.' . $extension;
        $key = ObjectKey::forFile($promotionId, $storedName);
        $size = filesize($temporaryPath);
        $sha256 = hash_file('sha256', $temporaryPath);
        if ($size === false || $sha256 === false) {
            throw new StorageException('Unable to read the uploaded file.');
        }

        $limits = new RateLimitRepository($this->db);
        $this->checkPendingFiles($userId, $promotionId);
        if ($limits->count('upload_bytes', $userId) + $size > self::MAX_DAILY_BYTES) {
            throw new UploadLimitException('upload_daily_limit');
        }
        $this->checkPromotionStorage($promotionId, $size);
        $this->storage->put(StorageArea::Quarantine, $key, $temporaryPath, $mimeType);

        try {
            $fileId = (string) $this->db->query('SELECT UUID()')->fetchColumn();
            $this->db->beginTransaction();
            // Checked again, one upload of this person at a time: simultaneous ones cannot exceed the limits.
            $this->db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);
            if ($this->promotionLimit !== null) {
                // Likewise for the promotion. Locked before the first plain read, which decides what this transaction sees.
                $this->db->prepare('SELECT id FROM promotions WHERE id = ? FOR UPDATE')->execute([$promotionId]);
            }
            $this->checkPendingFiles($userId, $promotionId);
            $this->checkPromotionStorage($promotionId, $size);
            if ($limits->hit('upload_bytes', $userId, self::DAY, $size) > self::MAX_DAILY_BYTES) {
                throw new UploadLimitException('upload_daily_limit'); // rolled back: this file is not counted
            }
            $this->db->prepare(
                "INSERT INTO files
                    (id, user_id, promotion_id, original_name, file_path, file_type, folder_id, status,
                     storage_backend, processing_status, size_bytes, sha256)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', 's3', 'uploaded', ?, ?)"
            )->execute([$fileId, $userId, $promotionId, FileName::withStoredExtension($displayName, $storedName), $storedName, $mimeType, $folderId, $size, $sha256]);
            $this->queue->enqueue(JobType::Scan, $fileId, ['key' => $key]);
            $this->db->commit();

            return $fileId;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            try {
                $this->storage->delete(StorageArea::Quarantine, $key);
            } catch (StorageException) {
                // A leftover quarantine object is harmless: it is never served.
            }
            throw $e;
        }
    }

    /** @throws UploadLimitException */
    private function checkPendingFiles(string $userId, string $promotionId): void
    {
        // A file refused by the antivirus, or that could not be scanned, no longer waits for anything.
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM files
              WHERE user_id = ? AND promotion_id = ? AND status = 'pending' AND processing_status NOT IN ('infected', 'failed')"
        );
        $stmt->execute([$userId, $promotionId]);
        if ((int) $stmt->fetchColumn() >= self::MAX_PENDING_FILES) {
            throw new UploadLimitException('upload_pending_limit');
        }
    }

    /** @throws UploadLimitException */
    private function checkPromotionStorage(string $promotionId, int $size): void
    {
        if ($this->promotionLimit !== null
            && (new FileRepository($this->db))->getPromotionStorageUsed($promotionId) + $size > $this->promotionLimit) {
            throw new UploadLimitException('upload_promotion_limit');
        }
    }

    private function folderBelongsToPromotion(string $folderId, string $promotionId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM folders WHERE id = ? AND promotion_id = ?');
        $stmt->execute([$folderId, $promotionId]);

        return $stmt->fetchColumn() !== false;
    }
}
