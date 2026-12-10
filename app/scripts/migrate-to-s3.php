<?php
/**
 * Moves the files stored on disk (files.storage_backend = 'local') to S3.
 *
 *   docker compose exec php php scripts/migrate-to-s3.php [--dry-run] [--limit=N]
 *
 * Safe to run again: rows already on S3 are skipped and an object that already exists with the right
 * size is not uploaded twice. Local files are NOT deleted: remove them yourself once the migration
 * is verified (the upload volume is the rollback copy).
 */

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Storage\ObjectKey;
use CampusDrive\Infrastructure\Storage\S3FileStorage;
use CampusDrive\Infrastructure\Storage\StorageArea;
use CampusDrive\Infrastructure\Storage\StorageException;
use CampusDrive\Infrastructure\Storage\UploadStorage;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../utils/db.php';

$options = getopt('', ['dry-run', 'limit::']);
$dryRun = isset($options['dry-run']);
$limit = isset($options['limit']) ? max(1, (int) $options['limit']) : PHP_INT_MAX;

$db = DatabaseConnection::getConnection();
$local = new UploadStorage();
$s3 = S3FileStorage::fromConstants();

$rows = $db->query(
    "SELECT id, promotion_id, file_path, file_type FROM files WHERE storage_backend = 'local' ORDER BY created_at"
)->fetchAll();
printf("%d file(s) to migrate%s.\n", count($rows), $dryRun ? ' (dry run)' : '');

$stats = ['migrated' => 0, 'already_uploaded' => 0, 'missing_on_disk' => 0, 'failed' => 0];
$update = $db->prepare(
    "UPDATE files SET storage_backend = 's3', size_bytes = ?, sha256 = ? WHERE id = ? AND storage_backend = 'local'"
);

foreach ($rows as $row) {
    if ($stats['migrated'] + $stats['already_uploaded'] >= $limit) {
        break;
    }

    $path = $local->find((string) $row['file_path']);
    if ($path === null) {
        $stats['missing_on_disk']++;
        fprintf(STDERR, "Missing on disk: file %s\n", $row['id']); // ids only: names may be personal data
        continue;
    }

    try {
        $key = ObjectKey::forFile((string) $row['promotion_id'], (string) $row['file_path']);
        $size = filesize($path);
        $sha256 = hash_file('sha256', $path);

        $existing = $s3->stat(StorageArea::Files, $key);
        if ($existing !== null && $existing->size === $size) {
            $stats['already_uploaded']++;
        } elseif (!$dryRun) {
            $s3->put(StorageArea::Files, $key, $path, (string) $row['file_type']);
            $uploaded = $s3->stat(StorageArea::Files, $key);
            if ($uploaded === null || $uploaded->size !== $size) {
                throw new StorageException('Size check failed after upload.');
            }
            $stats['migrated']++;
        } else {
            $stats['migrated']++;
        }

        if (!$dryRun) {
            $update->execute([$size, $sha256, $row['id']]);
        }
    } catch (StorageException | InvalidArgumentException $e) {
        $stats['failed']++;
        fprintf(STDERR, "Failed: file %s (%s)\n", $row['id'], $e::class);
    }
}

foreach ($stats as $name => $count) {
    printf("%-18s %d\n", $name . ':', $count);
}
$remaining = (int) $db->query("SELECT COUNT(*) FROM files WHERE storage_backend = 'local'")->fetchColumn();
printf("Still on local storage: %d\n", $remaining);
exit($stats['failed'] > 0 || $stats['missing_on_disk'] > 0 ? 1 : 0);
