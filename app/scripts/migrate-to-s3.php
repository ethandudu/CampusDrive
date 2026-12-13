<?php
/**
 * Moves the files stored on disk (files.storage_backend = 'local') to S3.
 *
 * Run it in the php container (it has the upload volume) with the WORKER S3 credentials: the web
 * identity can only read the files bucket, so every upload would be refused with AccessDenied.
 *
 *   set -a; . ./.env; set +a
 *   docker compose exec -e S3_ACCESS_KEY="$S3_WORKER_ACCESS_KEY" -e S3_SECRET_KEY="$S3_WORKER_SECRET_KEY" \
 *       php php scripts/migrate-to-s3.php [--dry-run] [--fix-names] [--limit=N]
 *
 * --dry-run only reads from S3, so it does not prove the credentials can write.
 *
 * Every stored name is checked first: a name that cannot be an object key (special characters, old
 * naming scheme...) is reported and its file is left on local storage. The other files are migrated.
 *
 * --fix-names gives those files a valid name first, on disk and in files.file_path, then migrates them.
 * The name shown to users (original_name) does not change. With --dry-run nothing is renamed.
 *
 * Safe to run again: rows already on S3 are skipped and an object that already exists with the right
 * size is not uploaded twice. Local files are NOT deleted: remove them yourself once the migration
 * is verified (the upload volume is the rollback copy).
 */

use Aws\Exception\AwsException;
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

$options = getopt('', ['dry-run', 'fix-names', 'limit::']);
$dryRun = isset($options['dry-run']);
$fixNames = isset($options['fix-names']);
$limit = isset($options['limit']) ? max(1, (int) $options['limit']) : PHP_INT_MAX;

$db = DatabaseConnection::getConnection();
$local = new UploadStorage();
$s3 = S3FileStorage::fromConstants();

$rows = $db->query(
    "SELECT id, promotion_id, file_path, file_type FROM files WHERE storage_backend = 'local' ORDER BY created_at"
)->fetchAll();
printf("%d file(s) to migrate%s.\n", count($rows), $dryRun ? ' (dry run)' : '');

$stats = ['migrated' => 0, 'already_uploaded' => 0, 'renamed' => 0, 'invalid_name' => 0, 'missing_on_disk' => 0, 'failed' => 0];

$rename = $db->prepare(
    "UPDATE files SET file_path = ? WHERE id = ? AND file_path = ? AND storage_backend = 'local'"
);

/**
 * Renames one local file on disk and in the database. The new name is derived from the file id, so a run
 * interrupted between the two steps is completed by the next one.
 *
 * @throws RuntimeException when the file could not be renamed; disk and database are then unchanged
 */
$fixName = static function (string $id, string $oldName, string $newName) use ($local, $rename, $dryRun): void {
    $oldPath = $local->find($oldName);
    $newPath = $local->pathFor($newName);
    $newExists = is_file($newPath);
    if ($oldPath === null && !$newExists) {
        throw new RuntimeException('not renamed: missing on disk');
    }
    if ($oldPath !== null && $newExists && hash_file('sha256', $oldPath) !== hash_file('sha256', $newPath)) {
        throw new RuntimeException('not renamed: the new name is already used by another file');
    }
    if ($dryRun) {
        return;
    }
    if ($oldPath !== null && !rename($oldPath, $newPath)) {
        throw new RuntimeException('not renamed: the file could not be renamed on disk');
    }

    try {
        $rename->execute([$newName, $id, $oldName]);
        if ($rename->rowCount() !== 1) {
            throw new RuntimeException('the row changed during the migration');
        }
    } catch (PDOException | RuntimeException $e) {
        if ($oldPath !== null && !rename($newPath, $oldPath)) {
            throw new RuntimeException('database not updated and the file kept its new name, run --fix-names again', 0, $e);
        }
        throw new RuntimeException('not renamed: database update failed', 0, $e);
    }
};

// Check all the names before any transfer (--limit does not apply), so one dry run lists every problem.
$keys = [];
foreach ($rows as $index => $row) {
    $id = (string) $row['id'];
    $name = (string) $row['file_path'];
    try {
        $keys[$id] = ObjectKey::forFile((string) $row['promotion_id'], $name);
        continue;
    } catch (InvalidArgumentException $e) {
        $reason = preg_match('/\A[A-Za-z0-9._-]+\z/D', $name) === 1
            ? $e->getMessage()
            : 'Empty name or special characters (space, accent, slash...).';
    }

    if ($fixNames) {
        try {
            $newName = 'file_' . md5($id) . '.' . strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $key = ObjectKey::forFile((string) $row['promotion_id'], $newName);
            $fixName($id, $name, $newName);
            $keys[$id] = $key;
            if (!$dryRun || $local->find($name) === null) { // null: already renamed on disk by an interrupted run
                $rows[$index]['file_path'] = $newName;
            }
            $stats['renamed']++;
            printf("%s: file %s -> %s\n", $dryRun ? 'Would rename' : 'Renamed', $id, $newName);
            continue;
        } catch (InvalidArgumentException) {
            $reason .= ' Not renamed: invalid extension or promotion id';
        } catch (RuntimeException $e) {
            $reason .= ' ' . ucfirst($e->getMessage());
        }
    }
    $stats['invalid_name']++;
    fprintf(STDERR, "Invalid object name: file %s (%s)\n", $id, $reason);
}
if ($stats['invalid_name'] > 0) {
    fprintf(
        STDERR,
        "%d file(s) cannot be stored on S3 under their current name and will be skipped%s.\n",
        $stats['invalid_name'],
        $fixNames ? '' : ' (--fix-names can rename them)'
    );
}

$update = $db->prepare(
    "UPDATE files SET storage_backend = 's3', size_bytes = ?, sha256 = ? WHERE id = ? AND storage_backend = 'local'"
);

foreach ($rows as $row) {
    if ($stats['migrated'] + $stats['already_uploaded'] >= $limit) {
        break;
    }

    $key = $keys[$row['id']] ?? null;
    if ($key === null) {
        continue; // invalid name, already reported
    }

    $path = $local->find((string) $row['file_path']);
    if ($path === null) {
        $stats['missing_on_disk']++;
        fprintf(STDERR, "Missing on disk: file %s\n", $row['id']); // ids only: names may be personal data
        continue;
    }

    try {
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
    } catch (StorageException $e) {
        $stats['failed']++;
        $aws = $e->getPrevious();
        $detail = $aws instanceof AwsException
            ? sprintf('%s, HTTP %s %s', $e::class, $aws->getStatusCode() ?? '?', $aws->getAwsErrorCode() ?? '')
            : $e::class . ': ' . $e->getMessage();
        fprintf(STDERR, "Failed: file %s (%s)\n", $row['id'], trim($detail));

        if ($aws instanceof AwsException && in_array($aws->getAwsErrorCode(), ['AccessDenied', 'InvalidAccessKeyId', 'SignatureDoesNotMatch'], true)) {
            fwrite(STDERR, "Credentials are refused: run with the worker S3 keys (see the comment at the top). Stopping.\n");
            break;
        }
    }
}

foreach ($stats as $name => $count) {
    printf("%-18s %d\n", $name . ':', $count);
}
$remaining = (int) $db->query("SELECT COUNT(*) FROM files WHERE storage_backend = 'local'")->fetchColumn();
printf("Still on local storage: %d\n", $remaining);
exit($stats['failed'] > 0 || $stats['missing_on_disk'] > 0 || $stats['invalid_name'] > 0 ? 1 : 0);
