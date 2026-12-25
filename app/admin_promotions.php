<?php
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UniversityRepository;

require_once 'utils/db.php';
require_once 'utils/session.php';
require_once 'utils/i18n.php';

/*
 * List of the promotions for the administration. Each one is managed on its own page (admin_promotion.php):
 * members, roles, name and deletion.
 */

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$filter = static fn(string $name): string => isset($_GET[$name]) && is_string($_GET[$name]) ? trim($_GET[$name]) : '';
$search = $filter('q');
$universityFilter = $filter('university');
$statusFilter = in_array($filter('status'), ['active', 'pending'], true) ? $filter('status') : '';

// Only known keys reach t(): the translations may contain trusted HTML.
$success = ($_GET['success'] ?? '') === 'admin_promotion_deleted' ? t('admin_promotion_deleted') : '';
// Set by admin_promotion.php when the promotion does not exist.
$error = ($_GET['error'] ?? '') === 'admin_record_missing' ? t('admin_record_missing') : '';

$universities = (new UniversityRepository())->listUniversities();
$allPromotions = array_filter(
    (new PromotionRepository())->listPromotionsForAdmin(),
    static function (array $promotion) use ($search, $universityFilter, $statusFilter): bool {
        if (($universityFilter !== '' && (string) $promotion['university_id'] !== $universityFilter)
            || ($statusFilter !== '' && $promotion['status'] !== $statusFilter)) {
            return false;
        }
        if ($search === '') {
            return true;
        }
        $fields = [
            html_entity_decode((string) $promotion['name'], ENT_QUOTES, 'UTF-8'),
            html_entity_decode((string) $promotion['university_name'], ENT_QUOTES, 'UTF-8'),
            t((string) $promotion['status']),
            html_entity_decode((string) ($promotion['ambassador_emails'] ?? ''), ENT_QUOTES, 'UTF-8'),
        ];
        foreach ($fields as $field) {
            if (mb_stripos($field, $search, 0, 'UTF-8') !== false) {
                return true;
            }
        }
        return false;
    }
);
$filtered = $search !== '' || $universityFilter !== '' || $statusFilter !== '';
function adminPromotionEscape(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="<?= adminPromotionEscape(locale()) ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('manage_promotions') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
    <?= displayStylesheet() ?>
</head>
<body class="bg-light">
<?php require 'utils/admin_header.php'; ?>
<main class="container">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3><?= t('manage_promotions') ?></h3>
        <a class="btn btn-outline-secondary" href="admin.php"><?= t('back') ?></a>
    </div>
    <?php if ($success): ?><div class="alert alert-success"><?= adminPromotionEscape($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= adminPromotionEscape($error) ?></div><?php endif; ?>
    <form method="GET" action="admin_promotions.php" class="row g-2 mb-3 align-items-end">
        <div class="col-md-5">
            <label for="promotion-search" class="form-label"><?= t('admin_search_promotions') ?></label>
            <input id="promotion-search" type="search" name="q" class="form-control" value="<?= adminPromotionEscape($search) ?>">
        </div>
        <div class="col-md-3">
            <label for="promotion-university" class="form-label"><?= t('university') ?></label>
            <select id="promotion-university" name="university" class="form-select">
                <option value=""><?= t('admin_all') ?></option>
                <?php foreach ($universities as $university): ?>
                    <option value="<?= adminPromotionEscape((string) $university['id']) ?>" <?= $universityFilter === (string) $university['id'] ? 'selected' : '' ?>><?= adminPromotionEscape(html_entity_decode((string) $university['name'], ENT_QUOTES, 'UTF-8')) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label for="promotion-status" class="form-label"><?= t('status') ?></label>
            <select id="promotion-status" name="status" class="form-select">
                <option value=""><?= t('admin_all') ?></option>
                <?php foreach (['active', 'pending'] as $status): ?>
                    <option value="<?= $status ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= adminPromotionEscape(t($status)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2 d-flex gap-2">
            <button type="submit" class="btn btn-secondary flex-fill"><?= t('search') ?></button>
            <?php if ($filtered): ?><a href="admin_promotions.php" class="btn btn-outline-secondary"><?= t('admin_clear_search') ?></a><?php endif; ?>
        </div>
    </form>
    <div class="card shadow-sm"><div class="table-responsive">
        <table class="table table-hover align-middle mb-0" id="promotions">
            <thead class="table-light"><tr>
                <th scope="col"><?= t('promotion_name') ?></th>
                <th scope="col"><?= t('university') ?></th>
                <th scope="col"><?= t('status') ?></th>
                <th scope="col"><?= t('members') ?></th>
                <th scope="col"><?= t('admin_ambassadors') ?></th>
                <th scope="col"><?= t('action') ?></th>
            </tr></thead>
            <tbody>
            <?php if (!$allPromotions): ?><tr><td colspan="6" class="text-center text-muted p-4"><?= t('no_results') ?></td></tr><?php endif; ?>
            <?php foreach ($allPromotions as $promotion): ?>
                <?php $id = urlencode((string) $promotion['id']); ?>
                <tr>
                    <td><?= adminPromotionEscape(html_entity_decode((string) $promotion['name'], ENT_QUOTES, 'UTF-8')) ?></td>
                    <td><?= adminPromotionEscape(html_entity_decode((string) $promotion['university_name'], ENT_QUOTES, 'UTF-8')) ?></td>
                    <td><?= adminPromotionEscape(t((string) $promotion['status'])) ?></td>
                    <td><?= (int) $promotion['member_count'] ?></td>
                    <td>
                        <?php if ($promotion['ambassador_emails'] !== null): ?>
                            <?= adminPromotionEscape(str_replace(',', ', ', html_entity_decode((string) $promotion['ambassador_emails'], ENT_QUOTES, 'UTF-8'))) ?>
                        <?php elseif ($promotion['status'] === 'active'): ?>
                            <span class="badge bg-danger" data-warning="no-ambassador"><?= t('admin_no_ambassadors') ?></span>
                        <?php else: ?>
                            <span class="text-muted"><?= t('admin_no_ambassadors') ?></span>
                        <?php endif; ?>
                    </td>
                    <td><div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-primary btn-sm" href="admin_promotion.php?id=<?= adminPromotionEscape($id) ?>"><?= t('admin_promotion_open') ?></a>
                        <a class="btn btn-outline-secondary btn-sm" href="admin_users.php?promotion=<?= adminPromotionEscape($id) ?>"><?= t('admin_view_users') ?></a>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div></div>
</main>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
</body>
</html>
