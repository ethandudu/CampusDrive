<?php
use CampusDrive\Infrastructure\Database\FileRepository;
use CampusDrive\Infrastructure\Storage\ByteRange;
use CampusDrive\Infrastructure\Storage\ObjectKey;
use CampusDrive\Infrastructure\Storage\ObjectNotFoundException;
use CampusDrive\Infrastructure\Storage\S3FileStorage;
use CampusDrive\Infrastructure\Storage\StorageArea;
use CampusDrive\Infrastructure\Storage\StorageException;
use CampusDrive\Infrastructure\Storage\UploadStorage;

require_once 'utils/db.php';

$fileRepository = new FileRepository();
require_once 'utils/session.php';
require_once 'utils/i18n.php';

if (!isset($_SESSION['user_id'])) {
    die(t('unauthorized_access'));
}

$file_id = (string) ($_GET['id'] ?? 0);

$file = $fileRepository->getFile($_SESSION['promotion_id'], $file_id);

if (!$file) {
    die(t('file_not_found'));
}

if ($_SESSION['role'] !== 'admin' && $_SESSION['promotion_id'] !== $file['promotion_id']) {
    die(t('file_access_denied'));
}

if ($file['status'] !== 'approved' && $_SESSION['user_id'] !== $file['user_id'] && $_SESSION['role'] !== 'ambassador') {
    die(t('file_pending_approval'));
}

// A file is only served once the antivirus worker has declared it clean.
if (($file['processing_status'] ?? 'clean') !== 'clean') {
    die(t('file_not_ready'));
}

$disposition = 'inline; filename="' . basename($file['original_name']) . '"';

// Transition period: files not yet migrated to S3 are still read from the upload directory.
if (($file['storage_backend'] ?? 's3') === 'local') {
    $full_path = (new UploadStorage())->find($file['file_path']);

    if ($full_path === null) {
        die(t('file_missing'));
    }

    header('Content-Type: ' . $file['file_type']);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: ' . $disposition);
    header('Content-Length: ' . filesize($full_path));

    readfile($full_path);
    exit;
}

try {
    $storage = S3FileStorage::fromConstants();
    $key = ObjectKey::forFile((string) $file['promotion_id'], (string) $file['file_path']);
    $metadata = $storage->stat(StorageArea::Files, $key);
    if ($metadata === null) {
        die(t('file_missing'));
    }

    // Partial content, needed to seek inside videos. A malformed header is ignored (full response).
    $range = null;
    $rangeHeader = (string) ($_SERVER['HTTP_RANGE'] ?? '');
    if ($rangeHeader !== '') {
        $range = ByteRange::parse($rangeHeader, $metadata->size);
        if ($range === null && preg_match('/\Abytes=\d*-\d*\z/D', trim($rangeHeader)) === 1) {
            http_response_code(416);
            header('Content-Range: bytes */' . $metadata->size);
            exit;
        }
    }

    // Release the session lock: a long download must not block the user's other requests.
    session_write_close();

    $object = $storage->read(StorageArea::Files, $key, $range);
} catch (ObjectNotFoundException | InvalidArgumentException) {
    die(t('file_missing'));
} catch (StorageException $exception) {
    error_log('File read failed: ' . $exception::class);
    http_response_code(503);
    die(t('file_missing'));
}

if ($range !== null) {
    http_response_code(206);
    header('Content-Range: ' . $range->toContentRange($metadata->size));
}
header('Content-Type: ' . $file['file_type']);
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . $disposition);
header('Accept-Ranges: bytes');
header('Content-Length: ' . $object->contentLength);

while (!feof($object->stream)) {
    $chunk = fread($object->stream, 65536);
    if ($chunk === false || $chunk === '') {
        break;
    }
    echo $chunk;
    flush();
}
$object->close();
exit;
