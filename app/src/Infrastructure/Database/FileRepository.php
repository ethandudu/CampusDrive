<?php

namespace CampusDrive\Infrastructure\Database;

use CampusDrive\Infrastructure\Queue\DatabaseJobQueue;
use CampusDrive\Infrastructure\Storage\StoredFileRemover;
use PDO;
use RuntimeException;

final class FileRepository extends DatabaseRepository
{
    private ?StoredFileRemover $remover;

    public function __construct(?PDO $connection = null, ?StoredFileRemover $remover = null)
    {
        parent::__construct($connection);
        $this->remover = $remover;
    }

    private function remover(): StoredFileRemover
    {
        return $this->remover ??= new StoredFileRemover(new DatabaseJobQueue($this->connection()));
    }

    public function createFileRecord(string $user_id, string $promotion_id, string $original_name, string $file_path, string $file_type, ?string $folder_id = null): bool
    {
        $stmt = $this->connection()->prepare("INSERT INTO files (user_id, promotion_id, original_name, file_path, file_type, folder_id, status) VALUES (?, ?, ?, ?, ?, ?, 'pending')");
        return $stmt->execute([
            $user_id,
            $promotion_id,
            $original_name,
            $file_path,
            $file_type,
            $folder_id
        ]);
    }

    public function getPromotionFolders(string $promotion_id): array
    {
        $stmt = $this->connection()->prepare("SELECT * FROM folders WHERE promotion_id = ? ORDER BY created_at DESC");
        $stmt->execute([InputSanitizer::sanitize($promotion_id)]);
        return $stmt->fetchAll();
    }

    public function getPromotionFolderFiles(?string $folder_id, string $promotion_id): array
    {
        if ($folder_id === null) {
            $foldersStmt = $this->connection()->prepare("SELECT id, parent_id, promotion_id, name, created_at FROM folders WHERE promotion_id = ? ORDER BY name ");
            $foldersStmt->execute([$promotion_id]);
            $allFolders = $foldersStmt->fetchAll();

            $rootFolders = array_values(array_filter($allFolders, static function (array $candidate) use ($allFolders): bool {
                if (empty($candidate['parent_id'])) {
                    return true;
                }

                foreach ($allFolders as $folder) {
                    if ((string) $folder['id'] === (string) $candidate['parent_id']) {
                        return false;
                    }
                }

                return true;
            }));

            $rootFolders = $this->withFileCounts($rootFolders);

            $filesStmt = $this->connection()->prepare("SELECT f.id, f.created_at, f.folder_id, f.original_name FROM files f WHERE f.promotion_id = ? AND f.folder_id IS NULL AND f.status = 'approved' ORDER BY f.created_at DESC");
            $filesStmt->execute([$promotion_id]);
            $rootFiles = $filesStmt->fetchAll();

            return [
                'folder' => null,
                'parent_folder' => null,
                'folders' => $rootFolders,
                'files' => $rootFiles,
            ];
        }

        $folderStmt = $this->connection()->prepare("SELECT id, parent_id, promotion_id, name, created_at FROM folders WHERE id = ?");
        $folderStmt->execute([$folder_id]);
        $folder = $folderStmt->fetch();

        if (!$folder || $folder['promotion_id'] !== $promotion_id) {
            return ['folder' => null, 'parent_folder' => null, 'folders' => [], 'files' => []];
        }

        $foldersStmt = $this->connection()->prepare("SELECT id, parent_id, promotion_id, name, created_at FROM folders WHERE promotion_id = ? ORDER BY name ");
        $foldersStmt->execute([$promotion_id]);
        $allFolders = $foldersStmt->fetchAll();

        $subfolders = array_values(array_filter($allFolders, static function (array $candidate) use ($folder_id): bool {
            return !empty($candidate['parent_id']) && (string) $candidate['parent_id'] === $folder_id;
        }));
        $subfolders = $this->withFileCounts($subfolders);

        $filesStmt = $this->connection()->prepare("SELECT f.id, f.created_at, f.folder_id, f.original_name FROM files f WHERE f.folder_id = ? AND f.promotion_id = ? AND f.status = 'approved' ORDER BY f.created_at DESC");
        $filesStmt->execute([$folder_id, $promotion_id]);
        $files = $filesStmt->fetchAll();

        $parentFolder = null;
        if (!empty($folder['parent_id'])) {
            $parentStmt = $this->connection()->prepare("SELECT id, parent_id, promotion_id, name, created_at FROM folders WHERE id = ?");
            $parentStmt->execute([$folder['parent_id']]);
            $parentFolder = $parentStmt->fetch() ?: null;
        }

        return [
            'folder' => $folder,
            'parent_folder' => $parentFolder,
            'folders' => $subfolders,
            'files' => $files
        ];
    }

    public function deletePromotionFolder(string $promotion_id, string $folder_id): bool
    {
        $folderStmt = $this->connection()->prepare("SELECT id FROM folders WHERE id = ? AND promotion_id = ?");
        $folderStmt->execute([$folder_id, $promotion_id]);
        $folder = $folderStmt->fetch();

        if (!$folder) {
            return false;
        }

        foreach ($this->getChildFolderIds($folder_id) as $childFolderId) {
            $this->deletePromotionFolder($promotion_id, $childFolderId);
        }

        $filesStmt = $this->connection()->prepare("SELECT id FROM files WHERE folder_id = ? AND promotion_id = ?");
        $filesStmt->execute([$folder_id, $promotion_id]);
        $fileIds = $filesStmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($fileIds as $fileId) {
            $this->rejectPromotionFile($promotion_id, (string) $fileId);
        }

        $stmt = $this->connection()->prepare("DELETE FROM folders WHERE id = ? AND promotion_id = ?");
        return $stmt->execute([$folder_id, $promotion_id]);
    }

    public function getUserPendingFiles(string $user_id, string $promotionId): array
    {
        $stmt = $this->connection()->prepare("SELECT * FROM files WHERE user_id = ? AND promotion_id = ? AND status = 'pending' ORDER BY created_at DESC");
        $stmt->execute([InputSanitizer::sanitize($user_id), $promotionId]);
        return $stmt->fetchAll();
    }

    public function getPromotionPendingFiles(string $promotion_id): array
    {
        $stmt = $this->connection()->prepare("SELECT f.*, u.email as uploader_email FROM files f LEFT JOIN users u ON f.user_id = u.id WHERE f.promotion_id = ? AND f.status = 'pending' AND f.processing_status = 'clean' ORDER BY f.created_at ");
        $stmt->execute([$promotion_id]);
        return $this->withPaths($stmt->fetchAll(), $promotion_id, 'folder_id');
    }

    /**
     * Bytes used by the files of a promotion, approved or not. The files the antivirus refused, or that could not
     * be scanned, are not kept. A file still on local storage has no known size: it counts once moved to S3.
     */
    public function getPromotionStorageUsed(string $promotionId): int
    {
        $stmt = $this->connection()->prepare("SELECT COALESCE(SUM(size_bytes), 0) FROM files WHERE promotion_id = ? AND processing_status NOT IN ('infected', 'failed')");
        $stmt->execute([$promotionId]);
        return (int) $stmt->fetchColumn();
    }

    public function approvePromotionFile(string $promotion_id, string $file_id): bool
    {
        $stmt = $this->connection()->prepare("UPDATE files SET status = 'approved' WHERE id = ? AND promotion_id = ? AND processing_status = 'clean'");
        return $stmt->execute([InputSanitizer::sanitize($file_id), $promotion_id]);
    }

    /**
     * Withdraws a file its author sent and no ambassador has approved yet.
     *
     * @return bool false if there is no such file: another person's, or approved in the meantime
     */
    public function cancelPendingFile(string $userId, string $promotionId, string $fileId): bool
    {
        $db = $this->connection();
        $db->beginTransaction();
        try {
            // Locked, so that an ambassador cannot approve it at the same moment.
            $stmt = $db->prepare("SELECT id FROM files WHERE id = ? AND promotion_id = ? AND user_id = ? AND status = 'pending' FOR UPDATE");
            $stmt->execute([$fileId, $promotionId, $userId]);
            $cancelled = $stmt->fetchColumn() !== false && $this->rejectPromotionFile($promotionId, $fileId);
            $db->commit();
            return $cancelled;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    public function rejectPromotionFile(string $promotion_id, string $file_id): bool
    {
        $db = $this->connection();
        $ownTransaction = !$db->inTransaction();
        if ($ownTransaction) {
            $db->beginTransaction();
        }

        try {
            $fileStmt = $db->prepare("SELECT promotion_id, file_path, storage_backend FROM files WHERE id = ? AND promotion_id = ?");
            $fileStmt->execute([$file_id, $promotion_id]);
            $file = $fileStmt->fetch();

            // For S3 files this only queues delete_object jobs; they are committed together with the row deletion.
            if ($file && !empty($file['file_path'])) {
                $this->remover()->remove($file);
            }

            $stmt = $db->prepare("DELETE FROM files WHERE id = ? AND promotion_id = ?");
            $deleted = $stmt->execute([$file_id, $promotion_id]);
            if ($ownTransaction) {
                $db->commit();
            }

            return $deleted;
        } catch (\Throwable $e) {
            if ($ownTransaction && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * A file whatever its promotion: the caller must check that the user may read it (FileAccessPolicy).
     */
    public function getFileById(string $fileId): ?array
    {
        $stmt = $this->connection()->prepare('SELECT * FROM files WHERE id = ?');
        $stmt->execute([$fileId]);
        return $stmt->fetch() ?: null;
    }

    public function getFile(string $promotion_id, string $file_id): ?array
    {
        $stmt = $this->connection()->prepare("SELECT * FROM files WHERE id = ? AND promotion_id = ?");
        $stmt->execute([InputSanitizer::sanitize($file_id), $promotion_id]);
        return $stmt->fetch() ?: null;
    }

    public function createFolder(string $promotion_id, int|string|null $parent_id, string $folder_name): string
    {
        if ($parent_id === '' || $parent_id === 'null') {
            $parent_id = null;
        }

        $folderId = $this->connection()->query('SELECT UUID()')->fetchColumn();
        if (!is_string($folderId)) {
            throw new RuntimeException('Could not generate a folder UUID.');
        }

        $stmt = $this->connection()->prepare("SELECT id FROM folders WHERE id = ? AND promotion_id = ?");
        $stmt->execute([$parent_id, $promotion_id]);
        $parentFolder = $stmt->fetch();

        if ($parent_id !== null && !$parentFolder) {
            throw new RuntimeException('Parent folder does not exist or does not belong to the specified promotion.');
        }

        $stmt = $this->connection()->prepare("INSERT INTO folders (id, promotion_id, parent_id, name) VALUES (?, ?, ?, ?)");
        $stmt->execute([$folderId, $promotion_id, $parent_id, InputSanitizer::sanitize($folder_name)]);
        return $folderId;
    }

    private function withFileCounts(array $folders): array
    {
        foreach ($folders as &$folder) {
            $folder['file_count'] = $this->getFolderTotalFiles((string) $folder['id']);
        }
        unset($folder);
        return $folders;
    }

    private function getFolderTotalFiles(string $folder_id): int
    {
        $id = InputSanitizer::sanitize($folder_id);
        $stmt = $this->connection()->prepare("SELECT (SELECT COUNT(*) FROM files WHERE folder_id = ? AND status = 'approved') + (SELECT COUNT(*) FROM folders WHERE parent_id = ?)");
        $stmt->execute([$id, $id]);
        return (int) $stmt->fetchColumn();
    }

    public function searchFiles(string $searchTerm, string $promotion_id): array
    {
        $stmt = $this->connection()->prepare("SELECT f.id, f.created_at, f.folder_id, f.original_name FROM files f WHERE f.promotion_id = ? AND f.status = 'approved' AND f.original_name LIKE ? ORDER BY f.created_at DESC");
        // File names are stored as is, unlike folder names.
        $stmt->execute([$promotion_id, '%' . trim($searchTerm) . '%']);
        return $this->withPaths($stmt->fetchAll(), $promotion_id, 'folder_id');
    }

    public function searchFolders(string $searchTerm, string $promotion_id): array
    {
        $stmt = $this->connection()->prepare("SELECT id, parent_id, promotion_id, name, created_at FROM folders WHERE promotion_id = ? AND name LIKE ? ORDER BY name");
        $stmt->execute([$promotion_id, '%' . InputSanitizer::sanitize($searchTerm) . '%']);
        return $this->withPaths($this->withFileCounts($stmt->fetchAll()), $promotion_id, 'parent_id');
    }

    // Adds a "path" key (names of the ancestor folders) to each row, based on the folder id found in $parentKey.
    private function withPaths(array $rows, string $promotion_id, string $parentKey): array
    {
        $stmt = $this->connection()->prepare("SELECT id, parent_id, name FROM folders WHERE promotion_id = ?");
        $stmt->execute([$promotion_id]);
        $folders = [];
        foreach ($stmt->fetchAll() as $folder) {
            $folders[(string) $folder['id']] = $folder;
        }

        foreach ($rows as &$row) {
            $names = [];
            $currentId = empty($row[$parentKey]) ? null : (string) $row[$parentKey];
            $seen = [];
            while ($currentId !== null && isset($folders[$currentId]) && !isset($seen[$currentId])) {
                $seen[$currentId] = true;
                array_unshift($names, $folders[$currentId]['name']);
                $currentId = empty($folders[$currentId]['parent_id']) ? null : (string) $folders[$currentId]['parent_id'];
            }
            $row['path'] = '/' . implode('/', $names);
        }
        unset($row);
        return $rows;
    }
    private function getChildFolderIds(string $folder_id): array
    {
        $stmt = $this->connection()->prepare("SELECT id FROM folders WHERE parent_id = ?");
        $stmt->execute([$folder_id]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
