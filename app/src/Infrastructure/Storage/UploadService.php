<?php

namespace CampusDrive\Infrastructure\Storage;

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
    public function __construct(
        private readonly PDO $db,
        private readonly FileStorage $storage,
        private readonly JobQueue $queue,
    ) {
    }

    /**
     * The file is recorded under $displayName, ending with $extension (see FileName).
     *
     * @return string the new file id
     * @throws InvalidArgumentException when the target folder does not belong to the promotion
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

        $this->storage->put(StorageArea::Quarantine, $key, $temporaryPath, $mimeType);

        try {
            $fileId = (string) $this->db->query('SELECT UUID()')->fetchColumn();
            $this->db->beginTransaction();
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

    private function folderBelongsToPromotion(string $folderId, string $promotionId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM folders WHERE id = ? AND promotion_id = ?');
        $stmt->execute([$folderId, $promotionId]);

        return $stmt->fetchColumn() !== false;
    }
}
