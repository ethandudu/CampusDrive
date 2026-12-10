<?php

namespace Tests\Support;

use PDO;

/** An in-memory SQLite database with the subset of the schema the storage code needs. */
final class SqliteFiles
{
    public const PROMOTION = '0b9e1c9e-1a2b-4c3d-8e4f-0123456789ab';

    public static function create(): PDO
    {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->sqliteCreateFunction('NOW', static fn () => date('Y-m-d H:i:s'), 0);
        $pdo->sqliteCreateFunction('UUID', static function () {
            $b = random_bytes(16);
            $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
            $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

            return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
        }, 0);
        $pdo->exec("CREATE TABLE folders (id TEXT PRIMARY KEY, promotion_id TEXT NOT NULL)");
        $pdo->exec("CREATE TABLE files (
            id TEXT PRIMARY KEY, user_id TEXT, promotion_id TEXT NOT NULL, original_name TEXT NOT NULL,
            file_path TEXT NOT NULL, file_type TEXT NOT NULL, folder_id TEXT, status TEXT DEFAULT 'pending',
            storage_backend TEXT NOT NULL DEFAULT 'local', processing_status TEXT NOT NULL DEFAULT 'clean',
            size_bytes INTEGER, sha256 TEXT, processed_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");

        return $pdo;
    }

    /** Inserts an S3 file row waiting for its scan and returns [id, storedName, key]. */
    public static function insertUploaded(PDO $pdo, string $status = 'uploaded'): array
    {
        $id = (string) $pdo->query('SELECT UUID()')->fetchColumn();
        $stored = 'file_' . bin2hex(random_bytes(16)) . '.pdf';
        $pdo->prepare(
            "INSERT INTO files (id, user_id, promotion_id, original_name, file_path, file_type, storage_backend, processing_status)
             VALUES (?, 'user-1', ?, 'cours.pdf', ?, 'application/pdf', 's3', ?)"
        )->execute([$id, self::PROMOTION, $stored, $status]);

        return [$id, $stored, self::PROMOTION . '/' . $stored];
    }
}
