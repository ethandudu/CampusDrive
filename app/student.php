<?php
use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\FileRepository;
use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\SettingsRepository;
use CampusDrive\Infrastructure\Queue\DatabaseJobQueue;
use CampusDrive\Infrastructure\Storage\S3FileStorage;
use CampusDrive\Infrastructure\Storage\StorageException;
use CampusDrive\Infrastructure\Storage\UploadLimitException;
use CampusDrive\Infrastructure\Storage\UploadService;

require_once 'utils/db.php';

$promotionRepository = new PromotionRepository();
$fileRepository = new FileRepository();
require_once 'utils/session.php';
require_once 'utils/access.php';
require_once 'utils/i18n.php';
require_once 'utils/input.php';
require_once 'utils/storage.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// The promotion comes from the request, never from the session: ?promotion= for the page and its JSON
// requests, the hidden promotion_id field for an upload. Without one, open the user's home page.
// PHP drops every field of a request above post_max_size: a file too large is recognised by its empty form, and
// the promotion is then the one of the form's address.
$uploadTooLarge = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
$requestedPromotion = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$uploadTooLarge ? ($_POST['promotion_id'] ?? null) : ($_GET['promotion'] ?? null);
if ($requestedPromotion === null) {
    header('Location: ' . userHomePage((string) $_SESSION['user_id'], (string) $_SESSION['role']));
    exit;
}
$access = requirePromotionMember($requestedPromotion);
$promotion = $access['promotion'];
$promotionRole = $access['role'];

$user_id = $_SESSION['user_id'];
$promo_id = (string) $promotion['id'];
$promotionQuery = '?promotion=' . urlencode($promo_id);
$message = ''; $error = '';

if (isset($_GET['search'])) {
    $term = trim(inputString($_GET, 'search'));
    header('Content-Type: application/json');
    echo json_encode($term === '' ? ['folders' => [], 'files' => []] : [
            'folders' => $fileRepository->searchFolders($term, $promo_id),
            'files' => $fileRepository->searchFiles($term, $promo_id),
    ]);
    exit;
}

if (isset($_GET['folderId'])) {
    $folder_id = !in_array(inputString($_GET, 'folderId'), ['', '0', 'null'], true)
            ? $_GET['folderId']
            : null;
    $folder_details = $fileRepository->getPromotionFolderFiles($folder_id, $promo_id);

    header('Content-Type: application/json');
    echo json_encode($folder_details);
    exit;
}


// Announcements are stored already HTML-encoded: escaping them again keeps the page safe even if one was stored as is.
$escapeStored = static fn(string $value): string => htmlspecialchars(html_entity_decode($value, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
$settingsRepository = new SettingsRepository();
$adminAnnouncement = $settingsRepository->getEnabledAnnouncement();
$announcement_storage_key = $adminAnnouncement === null
        ? null
        : 'campusdrive_announcement_' . $user_id . '_' . hash('sha256', $adminAnnouncement);

$studentAnnouncement = $promotionRepository->getEnabledAnnouncement($promo_id);
$studentAnnouncement_storage_key = $studentAnnouncement === null
        ? null
        : 'campusdrive_student_announcement_' . $user_id . '_' . hash('sha256', $studentAnnouncement);

if (isset($_GET['cancelled'])) {
    $message = t('upload_cancelled');
}

// Withdraw a file of this student that is still pending
if ($_SERVER['REQUEST_METHOD'] === 'POST' && inputString($_POST, 'action') === 'cancel_upload') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        die(t('security_error'));
    }
    $cancelled = $fileRepository->cancelPendingFile((string) $user_id, $promo_id, inputString($_POST, 'file_id'));
    (new LogRepository())->log('file_upload_cancelled', $cancelled, (string) $user_id);
    if ($cancelled) {
        header('Location: student.php' . $promotionQuery . '&cancelled=1');
        exit;
    }
    $error = t('upload_cancel_failed');
}

// Upload file handling
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['file_upload'])) {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        die(t('security_error'));
    }
    $file = $_FILES['file_upload'];
    $folder_id = !in_array(inputString($_POST, 'folder_id'), ['', 'null'], true)
            ? $_POST['folder_id']
            : null;
    $display_name = trim(inputString($_POST, 'file_name')) !== ''
            ? trim($_POST['file_name'])
            : $file['name'];

    if ($file['error'] === UPLOAD_ERR_OK) {
        $allowed_types = [
                'application/pdf' => 'pdf',
                'image/jpeg'      => 'jpg',
                'image/png'       => 'png',
                'image/gif'       => 'gif',
                'video/mp4'       => 'mp4',
                'video/webm'      => 'webm',
                'application/msword' => 'doc',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
                'application/vnd.ms-excel' => 'xls',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
                'application/vnd.ms-powerpoint' => 'ppt',
                'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        ];

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime_type = finfo_file($finfo, $file['tmp_name']);

        if (array_key_exists($mime_type, $allowed_types)) {
            try {
                // The scan is done later by the worker: the request only stores the file in quarantine.
                $uploadService = new UploadService(
                        DatabaseConnection::getConnection(),
                        S3FileStorage::fromConstants(),
                        new DatabaseJobQueue(),
                        promotionStorageLimit()
                );
                $uploadService->submit(
                        $file['tmp_name'],
                        $allowed_types[$mime_type],
                        $mime_type,
                        (string) $user_id,
                        (string) $promo_id,
                        $display_name,
                        $folder_id
                );
                $result = 'queued';
            } catch (InvalidArgumentException) {
                $result = 'invalid_folder';
            } catch (UploadLimitException $exception) {
                $result = $exception->getMessage();
            } catch (StorageException | PDOException $exception) {
                error_log('Upload failed: ' . $exception::class);
                $result = 'save_error';
            }
            (new LogRepository())->logFileUpload($result === 'queued', (string) $user_id);
            if ($result === 'queued') {
                $message = t('file_upload_queued');
            } elseif ($result === 'invalid_folder') {
                $error = t('file_upload_error');
            } elseif (in_array($result, ['upload_pending_limit', 'upload_daily_limit'], true)) {
                $error = t($result, [
                        'files' => UploadService::MAX_PENDING_FILES,
                        'megabytes' => intdiv(UploadService::MAX_DAILY_BYTES, 1024 * 1024),
                ]);
            } elseif ($result === 'upload_promotion_limit') {
                $error = t('upload_promotion_limit', ['limit' => formatStorage((int) promotionStorageLimit())]);
            } else {
                $error = t('file_save_error');
            }
        } else {
            (new LogRepository())->logFileUpload(false, (string) $user_id);
            $error = t('file_type_error');
        }
    } elseif ($file['error'] === UPLOAD_ERR_INI_SIZE) {
        $uploadTooLarge = true;
    } else {
        (new LogRepository())->logFileUpload(false, (string) $user_id);
        $error = t('file_upload_error');
    }
}
$maxUploadBytes = ini_parse_quantity((string) ini_get('upload_max_filesize'));
$tooLargeMessage = t('upload_too_large', ['limit' => formatStorage($maxUploadBytes)]);
if ($uploadTooLarge) {
    (new LogRepository())->logFileUpload(false, (string) $user_id);
    $error = $tooLargeMessage;
}

$my_pending_files = $fileRepository->getUserPendingFiles((string) $user_id, $promo_id);
if (!$my_pending_files) {
    $count_pending = 0;
    $my_pending_files = [['original_name' => t('no_pending_uploads')]];
} else {
    $count_pending = count($my_pending_files);
}
?>
<!DOCTYPE html>
<html lang="<?= locale() ?>">
<head>
    <meta charset="UTF-8">
    <title><?= t('student_area') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
    <?= displayStylesheet() ?>
</head>
<body class="bg-light">
<?php $headerPage = 'student'; $headerPromotion = $promotion; $headerRole = $promotionRole; require 'utils/app_header.php'; ?>

<div class="container">
    <?php if ($adminAnnouncement !== null): ?>
        <div id="announcement" class="alert alert-info alert-dismissible d-none" role="status">
            <strong><?= t('announcement') ?>:</strong> <?= $escapeStored($adminAnnouncement) ?>
            <button id="dismissAnnouncement" type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?= t('close') ?>"></button>
        </div>
    <?php endif; ?>
    <?php if ($studentAnnouncement !== null): ?>
        <div id="studentAnnouncement" class="alert alert-info alert-dismissible d-none" role="status">
            <strong><?= t('ambassador_announcement') ?>:</strong> <?= $escapeStored($studentAnnouncement) ?>
            <button id="dismissStudentAnnouncement" type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?= t('close') ?>"></button>
        </div>
    <?php endif; ?>
    <?php if ($message): ?><div class="alert alert-success py-2"><?= $message ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger py-2"><?= $error ?></div><?php endif; ?>
    <div class="row">
        <div class="accordion mb-4">
            <div class="accordion-item">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseOne" aria-expanded="false" aria-controls="collapseOne">
                        <?= t('pending_uploads')?> (<?= $count_pending ?>)
                    </button>
                </h2>
                <div id="collapseOne" class="accordion-collapse collapse">
                    <div class="accordion-body">
                        <ul class="list-group list-group-flush">
                            <?php foreach ($my_pending_files as $p_file): ?>
                                <li class="list-group-item d-flex justify-content-between align-items-center">
                                    <small class="text-truncate"><?php echo htmlspecialchars($p_file['original_name']) ?></small>
                                    <?php
                                    $processing = $p_file['processing_status'] ?? null;
                                    $badgeClass = match ($processing) {
                                        'infected', 'failed' => 'bg-danger',
                                        'uploaded', 'scanning' => 'bg-info text-dark',
                                        default => 'bg-secondary',
                                    };
                                    ?>
                                    <span class="d-flex align-items-center gap-2 flex-shrink-0">
                                        <span class="badge <?= $badgeClass ?>"><?= $processing !== null ? t('processing_' . $processing) : t('pending') ?></span>
                                        <?php if (isset($p_file['id'])): ?>
                                            <form method="POST" action="student.php<?= htmlspecialchars($promotionQuery, ENT_QUOTES, 'UTF-8') ?>" class="m-0">
                                                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                                <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promo_id, ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="file_id" value="<?= htmlspecialchars((string) $p_file['id'], ENT_QUOTES, 'UTF-8') ?>">
                                                <button type="submit" name="action" value="cancel_upload" class="btn btn-sm btn-outline-danger" onclick="return confirm(<?= htmlspecialchars(json_encode(t('cancel_upload_confirmation')), ENT_QUOTES, 'UTF-8') ?>);"><?= t('cancel') ?></button>
                                            </form>
                                        <?php endif; ?>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="row">
        <!-- Promotion folders and files -->
        <div class="col">
            <div class="card shadow-sm">
                <div class="card-header bg-white fw-bold d-flex justify-content-between align-items-center" id="folderHeader">
                    <span id="folderHeaderLabel"><?= t('folders') ?></span>
                    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#uploadFileModal"><?= t('share_document') ?></button>
                </div>
                <div class="card-body p-0">
                    <div class="p-3">
                        <div class="input-group">
                            <input type="text" class="form-control" id="searchInput" placeholder="<?= t('search') ?>" name="search">
                            <button class="btn btn-outline-secondary" type="button" id="searchButton"><?= t('search') ?></button>
                        </div>
                    </div>
                    <table class="table table-hover mb-0 sortable" id="folderTable">
                        <thead class="table-light">
                        <tr>
                            <th data-sort="text"><?= t('name') ?></th>
                            <th data-sort="number"><?= t('number_of_files') ?></th>
                            <th data-sort="date"><?= t('created_at') ?></th>
                            <th><?= t('action') ?></th>
                        </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="modal fade" id="uploadFileModal" tabindex="-1" aria-labelledby="uploadFileModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="student.php<?= htmlspecialchars($promotionQuery, ENT_QUOTES, 'UTF-8') ?>" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promo_id, ENT_QUOTES, 'UTF-8') ?>">
                <div class="modal-header">
                    <h5 class="modal-title" id="uploadFileModalLabel"><?= t('share_document') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('cancel') ?>"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label"><?= t('select_file') ?></label>
                        <input type="file" class="form-control" name="file_upload" id="uploadFileInput" required accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png,.gif,.mp4,.webm" data-max-bytes="<?= $maxUploadBytes ?>" aria-describedby="uploadFileTooLarge">
                        <div class="invalid-feedback" id="uploadFileTooLarge"><?= htmlspecialchars($tooLargeMessage, ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="form-text"><?= t('formats') ?></div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= t('file_name') ?></label>
                        <input type="text" class="form-control" name="file_name" id="uploadFileNameInput" required>
                    </div>
                    <input type="hidden" name="folder_id" id="uploadFolderIdInput" value="">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                    <button type="submit" class="btn btn-primary"><?= t('submit_for_approval') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/table-sort.js"></script>
<script>
    const locale = <?= json_encode(locale()) ?>;
    const promotionId = <?= json_encode($promo_id, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const folderStorageKey = <?= json_encode('student_current_folder_' . $promo_id, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const announcementStorageKey = <?= json_encode($announcement_storage_key, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const studentAnnouncementStorageKey = <?= json_encode($studentAnnouncement_storage_key, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const labels = <?= json_encode([
            'back' => t('back'),
            'view' => t('view'),
            'emptyFolder' => t('empty_folder'),
            'root' => t('root'),
            'error' => t('generic_error'),
            'noResults' => t('no_results'),
            'searchResults' => t('search_results'),
    ]) ?>;

    const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, char => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[char]));
    const decodeHtmlEntities = value => {
        const textarea = document.createElement('textarea');
        textarea.innerHTML = String(value ?? '');
        return textarea.value;
    };
    // Folder names and paths are stored already HTML-encoded (see FileRepository::createFolder): escaping them again
    // here keeps the page safe even if one was stored as is.
    const escapeStored = value => escapeHtml(decodeHtmlEntities(value));

    // The server sends UTC dates without a time zone ("2026-01-31 12:00:00"), which the browser would read as local time.
    const parseUtc = value => new Date(`${value.replace(' ', 'T')}Z`);
    const formatDate = value => parseUtc(value).toLocaleString(locale, {timeZone: <?= json_encode(displayTimeZone()) ?>});
    const timestamp = value => {
        const time = value ? parseUtc(value).getTime() : NaN;
        return Number.isNaN(time) ? '' : time;
    };

    const announcementElement = document.querySelector('#announcement');
    const studentAnnouncementElement = document.querySelector('#studentAnnouncement');
    if (studentAnnouncementElement && studentAnnouncementStorageKey) {
        if (localStorage.getItem(studentAnnouncementStorageKey) === null) {
            studentAnnouncementElement.classList.remove('d-none');
        }
        document.querySelector('#dismissStudentAnnouncement').addEventListener('click', () => {
            localStorage.setItem(studentAnnouncementStorageKey, '1');
        });
    }
    if (announcementElement && announcementStorageKey) {
        if (localStorage.getItem(announcementStorageKey) === null) {
            announcementElement.classList.remove('d-none');
        }
        document.querySelector('#dismissAnnouncement').addEventListener('click', () => {
            localStorage.setItem(announcementStorageKey, '1');
        });
    }

    function openFolder(folderId) {
        sessionStorage.setItem(folderStorageKey, folderId === null || folderId === undefined ? 'null' : folderId);
        document.querySelector('#uploadFolderIdInput').value = folderId === null || folderId === undefined ? '' : folderId;

        fetch(`student.php?promotion=${encodeURIComponent(promotionId)}&folderId=${encodeURIComponent(folderId)}`)
            .then(response => response.json())
            .then(data => {
                const rows = [];
                let hasContent = false;
                const currentFolder = data.folder;

                if (currentFolder) {
                    const previousFolderId = currentFolder.parent_id !== null ? currentFolder.parent_id : 'null';
                    rows.push(`
                        <tr data-sort-pinned>
                            <td>
                                <button class="btn btn-sm btn-link p-0 text-decoration-none" data-folder-id="${escapeHtml(previousFolderId)}">
                                    📁.. / ${labels.back}
                                </button>
                            </td>
                            <td></td>
                            <td></td>
                            <td></td>
                        </tr>
                    `);
                }

                if (data.folders && data.folders.length) {
                    hasContent = true;
                    data.folders.forEach(folder => {
                        rows.push(`
                            <tr data-sort-group="0">
                                <td data-sort-value="${escapeStored(folder.name)}">
                                    <button class="btn btn-sm btn-link p-0 text-decoration-none fw-bold" data-folder-id="${escapeHtml(folder.id)}">
                                        📁 ${escapeStored(folder.name)}
                                    </button>
                                </td>
                                <td>${Number(folder.file_count) || 0}</td>
                                <td data-sort-value="${timestamp(folder.created_at)}">${folder.created_at ? formatDate(folder.created_at) : ''}</td>
                                <td></td>
                            </tr>
                        `);
                    });
                }

                if (data.files && data.files.length) {
                    hasContent = true;
                    data.files.forEach(file => {
                        rows.push(`
                            <tr data-sort-group="1">
                                <td data-sort-value="${escapeHtml(file.original_name)}">📄 ${escapeHtml(file.original_name)}</td>
                                <td></td>
                                <td data-sort-value="${timestamp(file.created_at)}">${file.created_at ? formatDate(file.created_at) : ''}</td>
                                <td><a href="view.php?id=${escapeHtml(encodeURIComponent(file.id))}" target="_blank" class="btn btn-sm btn-outline-info">${labels.view}</a></td>
                            </tr>
                        `);
                    });
                }

                if (!hasContent) {
                    rows.push(`<tr><td colspan="4" class="text-center text-muted py-3">${labels.emptyFolder}</td></tr>`);
                }

                document.querySelector('#folderTable tbody').innerHTML = rows.join('');
                document.querySelector('#folderHeaderLabel').textContent =
                    currentFolder ? decodeHtmlEntities(currentFolder.name) : labels.root;
            })
            .catch(error => console.error(labels.error, error));
    }

    function searchFiles(term) {
        term = term.trim();
        if (term === '') {
            const saved = sessionStorage.getItem(folderStorageKey);
            openFolder(saved && saved !== 'null' ? saved : null);
            return;
        }

        fetch(`student.php?promotion=${encodeURIComponent(promotionId)}&search=${encodeURIComponent(term)}`)
            .then(response => response.json())
            .then(({folders = [], files = []}) => {
                const rows = folders.map(folder => `
                    <tr data-sort-group="0">
                        <td data-sort-value="${escapeStored(folder.name)}">
                            <div class="small text-muted">${escapeStored(folder.path)}</div>
                            <button class="btn btn-sm btn-link p-0 text-decoration-none fw-bold" data-folder-id="${escapeHtml(folder.id)}">
                                📁 ${escapeStored(folder.name)}
                            </button>
                        </td>
                        <td>${Number(folder.file_count) || 0}</td>
                        <td data-sort-value="${timestamp(folder.created_at)}">${folder.created_at ? formatDate(folder.created_at) : ''}</td>
                        <td></td>
                    </tr>
                `);
                files.forEach(file => rows.push(`
                    <tr data-sort-group="1">
                        <td data-sort-value="${escapeHtml(file.original_name)}">📄 <div class="small text-muted">${escapeStored(file.path)}</div>${escapeHtml(file.original_name)}</td>
                        <td></td>
                        <td data-sort-value="${timestamp(file.created_at)}">${file.created_at ? formatDate(file.created_at) : ''}</td>
                        <td><a href="view.php?id=${escapeHtml(encodeURIComponent(file.id))}" target="_blank" class="btn btn-sm btn-outline-info">${labels.view}</a></td>
                    </tr>
                `));
                if (!rows.length) {
                    rows.push(`<tr><td colspan="4" class="text-center text-muted py-3">${labels.noResults}</td></tr>`);
                }
                document.querySelector('#folderTable tbody').innerHTML = rows.join('');
                document.querySelector('#folderHeaderLabel').textContent = labels.searchResults;
            })
            .catch(error => console.error(labels.error, error));
    }

    const searchInput = document.querySelector('#searchInput');
    document.querySelector('#searchButton').addEventListener('click', () => searchFiles(searchInput.value));
    searchInput.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            searchFiles(searchInput.value);
        }
    });
    searchInput.addEventListener('input', () => {
        if (searchInput.value.trim() === '') {
            searchFiles('');
        }
    });

    document.querySelector('#folderTable tbody').addEventListener('click', event => {
        const button = event.target.closest('[data-folder-id]');
        if (button) {
            openFolder(button.dataset.folderId);
        }
    });

    document.querySelector('#uploadFileInput').addEventListener('change', function () {
        // Told at once rather than after the transfer; the server checks the size too.
        const tooLarge = this.files.length > 0 && this.files[0].size > Number(this.dataset.maxBytes);
        this.classList.toggle('is-invalid', tooLarge);
        this.setCustomValidity(tooLarge ? document.querySelector('#uploadFileTooLarge').textContent : '');
        const nameInput = document.querySelector('#uploadFileNameInput');
        if (this.files.length && !nameInput.value) {
            nameInput.value = this.files[0].name;
        }
    });

    document.addEventListener('DOMContentLoaded', function () {
        const savedFolder = sessionStorage.getItem(folderStorageKey);
        openFolder(savedFolder && savedFolder !== 'null' ? savedFolder : null);
    });
</script>
</body>
</html>
