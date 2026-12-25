<?php
use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\UniversityRepository;

require_once 'utils/db.php';
require_once 'utils/session.php';
require_once 'utils/i18n.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$universities = new UniversityRepository();
$error = '';
$successKeys = ['admin_university_created', 'admin_updated', 'admin_university_deleted'];
$success = isset($_GET['success']) && is_string($_GET['success']) && in_array($_GET['success'], $successKeys, true)
    ? t($_GET['success']) : '';
// Values of a refused form, shown again in it.
$submitted = ['action' => '', 'university_id' => '', 'name' => '', 'domains' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        http_response_code(400);
        die(t('security_error'));
    }
    foreach (array_keys($submitted) as $field) {
        $submitted[$field] = isset($_POST[$field]) && is_string($_POST[$field]) ? $_POST[$field] : '';
    }
    $action = $submitted['action'];
    $universityId = $submitted['university_id'];
    $move = ($_POST['move_domains'] ?? '') === '1';
    $logs = new LogRepository();
    $adminId = (string) $_SESSION['user_id'];
    $describe = static fn(?array $university): string => ($university['name'] ?? '') . ' [' . implode(', ', $university['domains'] ?? []) . ']';
    try {
        if ($action === 'create') {
            $universityId = $universities->createUniversity($submitted['name'], $submitted['domains']);
            $logs->logChange(LogRepository::ACTION_UNIVERSITY_CREATED, $adminId, ['university' => $describe($universities->getUniversity($universityId))]);
            $result = 'admin_university_created';
        } elseif ($action === 'update') {
            $before = $describe($universities->getUniversity($universityId));
            $universities->updateUniversity($universityId, $submitted['name'], $submitted['domains'], $move);
            $after = $describe($universities->getUniversity($universityId));
            if ($after !== $before) {
                $logs->logChange(LogRepository::ACTION_UNIVERSITY_UPDATED, $adminId, ['university' => $before, 'now' => $after]);
            }
            $result = 'admin_updated';
        } elseif ($action === 'delete') {
            $before = $describe($universities->getUniversity($universityId));
            $universities->deleteUniversity($universityId);
            $logs->logChange(LogRepository::ACTION_UNIVERSITY_DELETED, $adminId, ['university' => $before]);
            $result = 'admin_university_deleted';
        } else {
            throw new InvalidArgumentException('generic_error');
        }
        header('Location: admin_universities.php?success=' . urlencode($result));
        exit;
    } catch (InvalidArgumentException $e) {
        $allowed = [
            'admin_record_missing', 'invalid_university_name', 'university_name_taken', 'invalid_university_domain',
            'university_domain_taken', 'university_has_promotions', 'generic_error',
        ];
        $error = t(in_array($e->getMessage(), $allowed, true) ? $e->getMessage() : 'generic_error');
    } catch (Throwable $e) {
        error_log('Admin university management: ' . $e->getMessage());
        $error = t('generic_error');
    }
}

$allUniversities = $universities->listUniversities();
// Without any domain, nobody can register nor be invited.
$hasDomains = array_filter($allUniversities, static fn(array $university): bool => $university['domains'] !== []) !== [];
$createForm = $submitted['action'] === 'create' ? $submitted : ['name' => '', 'domains' => ''];
function adminUniversityEscape(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="<?= adminUniversityEscape(locale()) ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('manage_universities') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
    <?= displayStylesheet() ?>
</head>
<body class="bg-light">
<?php require 'utils/admin_header.php'; ?>
<main class="container">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3><?= t('manage_universities') ?></h3>
        <a class="btn btn-outline-secondary" href="admin.php"><?= t('back') ?></a>
    </div>
    <?php if ($success): ?><div class="alert alert-success"><?= adminUniversityEscape($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= adminUniversityEscape($error) ?></div><?php endif; ?>
    <p class="text-muted"><?= t('admin_universities_help') ?></p>
    <?php if (!$hasDomains): ?>
        <div class="alert alert-warning" id="no-registration-domain"><?= t('admin_no_registration_domain') ?></div>
    <?php endif; ?>

    <section class="card shadow-sm mb-4">
        <div class="card-header fw-bold"><?= t('admin_add_university') ?></div>
        <div class="card-body">
            <form method="POST" action="admin_universities.php">
                <input type="hidden" name="csrf_token" value="<?= adminUniversityEscape($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="create">
                <div class="row g-3">
                    <div class="col-md-5">
                        <label class="form-label" for="new-name"><?= t('university_name') ?></label>
                        <input class="form-control" id="new-name" name="name" maxlength="255" value="<?= adminUniversityEscape($createForm['name']) ?>" required>
                    </div>
                    <div class="col-md-7">
                        <label class="form-label" for="new-domains"><?= t('university_domains') ?></label>
                        <textarea class="form-control" id="new-domains" name="domains" rows="2" aria-describedby="new-domains-help"><?= adminUniversityEscape($createForm['domains']) ?></textarea>
                        <div class="form-text" id="new-domains-help"><?= t('university_domains_help') ?></div>
                    </div>
                </div>
                <button type="submit" class="btn btn-secondary mt-3"><?= t('admin_add_university') ?></button>
            </form>
        </div>
    </section>

    <div class="card shadow-sm"><div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light"><tr>
                <th scope="col"><?= t('university_name') ?></th>
                <th scope="col"><?= t('university_domains') ?></th>
                <th scope="col"><?= t('university_promotions') ?></th>
                <th scope="col"><?= t('action') ?></th>
            </tr></thead>
            <tbody>
            <?php if (!$allUniversities): ?><tr><td colspan="4" class="text-center text-muted p-4"><?= t('admin_no_universities') ?></td></tr><?php endif; ?>
            <?php foreach ($allUniversities as $university): ?>
                <?php $id = adminUniversityEscape($university['id']); ?>
                <tr>
                    <td><?= adminUniversityEscape($university['name']) ?></td>
                    <td>
                        <?php if (!$university['domains']): ?><span class="text-muted"><?= t('admin_no_domain') ?></span><?php endif; ?>
                        <?php foreach ($university['domains'] as $domain): ?><span class="badge text-bg-light border me-1"><?= adminUniversityEscape($domain) ?></span><?php endforeach; ?>
                    </td>
                    <td><?= (int) $university['promotion_count'] ?></td>
                    <td><div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#edit-modal-<?= $id ?>"><?= t('admin_edit_university') ?></button>
                        <?php if ($university['promotion_count'] === 0): ?>
                            <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#delete-modal-<?= $id ?>"><?= t('admin_delete_university') ?></button>
                        <?php else: ?>
                            <span class="d-inline-block" tabindex="0" title="<?= adminUniversityEscape(t('admin_university_delete_blocked')) ?>">
                                <button type="button" class="btn btn-outline-danger btn-sm" disabled><?= t('admin_delete_university') ?></button>
                            </span>
                        <?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div></div>
</main>
<?php foreach ($allUniversities as $university): ?>
    <?php
    $id = adminUniversityEscape($university['id']);
    $refused = $submitted['action'] === 'update' && $submitted['university_id'] === $university['id'];
    $name = $refused ? $submitted['name'] : $university['name'];
    $domains = $refused ? $submitted['domains'] : implode("\n", $university['domains']);
    ?>
    <div class="modal fade" id="edit-modal-<?= $id ?>" tabindex="-1" aria-labelledby="edit-title-<?= $id ?>" aria-hidden="true">
        <div class="modal-dialog"><form method="POST" action="admin_universities.php" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= adminUniversityEscape($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="update"><input type="hidden" name="university_id" value="<?= $id ?>">
            <div class="modal-header"><h2 class="modal-title fs-5" id="edit-title-<?= $id ?>"><?= t('admin_edit_university') ?></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('close') ?>"></button></div>
            <div class="modal-body">
                <label class="form-label" for="name-<?= $id ?>"><?= t('university_name') ?></label>
                <input class="form-control mb-3" id="name-<?= $id ?>" name="name" maxlength="255" value="<?= adminUniversityEscape($name) ?>" required>
                <label class="form-label" for="domains-<?= $id ?>"><?= t('university_domains') ?></label>
                <textarea class="form-control" id="domains-<?= $id ?>" name="domains" rows="4" aria-describedby="domains-help-<?= $id ?>"><?= adminUniversityEscape($domains) ?></textarea>
                <div class="form-text mb-3" id="domains-help-<?= $id ?>"><?= t('university_domains_help') ?></div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="move-<?= $id ?>" name="move_domains" value="1">
                    <label class="form-check-label" for="move-<?= $id ?>"><?= t('admin_move_domains') ?></label>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                <button type="submit" class="btn btn-secondary"><?= t('save') ?></button></div>
        </form></div>
    </div>
    <?php if ($university['promotion_count'] === 0): ?>
    <div class="modal fade" id="delete-modal-<?= $id ?>" tabindex="-1" aria-labelledby="delete-title-<?= $id ?>" aria-hidden="true">
        <div class="modal-dialog"><form method="POST" action="admin_universities.php" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= adminUniversityEscape($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="delete"><input type="hidden" name="university_id" value="<?= $id ?>">
            <div class="modal-header"><h2 class="modal-title fs-5" id="delete-title-<?= $id ?>"><?= t('admin_delete_university') ?></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('close') ?>"></button></div>
            <div class="modal-body"><p><strong><?= adminUniversityEscape($university['name']) ?></strong></p><p class="mb-0"><?= t('admin_delete_university_warning') ?></p></div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                <button type="submit" class="btn btn-danger"><?= t('admin_delete_university') ?></button></div>
        </form></div>
    </div>
    <?php endif; ?>
<?php endforeach; ?>
<?php if ($submitted['action'] === 'update' && $error !== ''): ?>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        var modal = document.getElementById('edit-modal-' + <?= json_encode($submitted['university_id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
        if (modal) { bootstrap.Modal.getOrCreateInstance(modal).show(); }
    });
</script>
<?php endif; ?>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
</body>
</html>
