<?php
use CampusDrive\Infrastructure\Database\FileRepository;
use CampusDrive\Infrastructure\Database\JoinRequestRepository;
use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;

require_once 'utils/db.php';
require_once 'utils/session.php';
require_once 'utils/i18n.php';
require_once 'utils/admin_memberships.php';
require_once 'utils/storage.php';

/*
 * One promotion for the administration: its details, its members and their roles, renaming and deletion.
 * Unlike an ambassador, an administrator can take the role away from an ambassador; an active promotion
 * keeps at least one.
 */

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$promotions = new PromotionRepository();
$memberships = new MembershipRepository();
$users = new UserRepository();
$promotionId = $_POST['promotion_id'] ?? $_GET['id'] ?? '';
$promotion = is_string($promotionId) && $promotionId !== '' ? $promotions->getPromotionOverview($promotionId) : null;
if ($promotion === null) {
    header('Location: admin_promotions.php?error=admin_record_missing');
    exit;
}
$promotionId = (string) $promotion['id'];
$pageUrl = 'admin_promotion.php?id=' . urlencode($promotionId);
$promotionName = html_entity_decode((string) $promotion['name'], ENT_QUOTES, 'UTF-8');

// Only known keys reach t(): the translations may contain trusted HTML.
$successKeys = ['admin_updated', 'admin_member_added', 'admin_member_removed', 'admin_role_changed', 'privacy_updated'];
$errorKeys = ['admin_record_missing', 'admin_invalid_promotion_name', 'invalid_privacy_settings', 'promotion_description_too_long', 'admin_member_other_university', 'admin_member_not_activated',
    'admin_already_member', 'admin_member_unknown', 'admin_last_ambassador', 'generic_error'];
$success = in_array($_GET['success'] ?? null, $successKeys, true) ? t($_GET['success']) : '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        http_response_code(400);
        die(t('security_error'));
    }
    $action = $_POST['action'] ?? '';
    $role = $_POST['role'] ?? '';
    $memberId = is_string($_POST['user_id'] ?? null) ? $_POST['user_id'] : '';
    try {
        if ($action === 'add_member') {
            $email = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
            $memberId = $users->findIdByEmail($email) ?? throw new InvalidArgumentException('admin_member_unknown');
            adminAddMember($promotionId, $memberId, is_string($role) ? $role : '');
            $result = 'admin_member_added';
        } elseif ($action === 'set_role') {
            adminSetRole($promotionId, $memberId, is_string($role) ? $role : '');
            $result = 'admin_role_changed';
        } elseif ($action === 'remove_member') {
            adminRemoveMember($promotionId, $memberId);
            $result = 'admin_member_removed';
        } elseif ($action === 'rename') {
            $promotions->renameForAdmin($promotionId, is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
            $newName = (string) $promotions->getPromotionDetails($promotionId)['name'];
            if ($newName !== (string) $promotion['name']) {
                (new LogRepository())->logChange(LogRepository::ACTION_PROMOTION_RENAMED, (string) $_SESSION['user_id'],
                    ['promotion' => $promotion['name'] . ' (' . $promotionId . ')', 'new name' => $newName]);
            }
            $result = 'admin_updated';
        } elseif ($action === 'privacy') {
            $promotions->updatePrivacy($promotionId, is_string($_POST['description'] ?? null) ? $_POST['description'] : '',
                is_string($_POST['visibility'] ?? null) ? $_POST['visibility'] : '', is_string($_POST['join_policy'] ?? null) ? $_POST['join_policy'] : '');
            $saved = $promotions->getPromotionDetails($promotionId);
            (new LogRepository())->logPromotionPrivacy((string) $_SESSION['user_id'], $promotionId, (string) $saved['visibility'], (string) $saved['join_policy']);
            $result = 'privacy_updated';
        } elseif ($action === 'delete') {
            $promotions->deleteForAdmin($promotionId);
            (new LogRepository())->logChange(LogRepository::ACTION_PROMOTION_DELETED, (string) $_SESSION['user_id'],
                ['promotion' => $promotion['name'] . ' (' . $promotionId . ')', 'members' => (string) $promotion['member_count']]);
            header('Location: admin_promotions.php?success=admin_promotion_deleted');
            exit;
        } else {
            throw new InvalidArgumentException('generic_error');
        }
        header('Location: ' . $pageUrl . '&success=' . $result);
        exit;
    } catch (InvalidArgumentException $e) {
        $key = match ($e->getMessage()) {
            'last_ambassador' => 'admin_last_ambassador',
            'membership_missing', 'invalid_membership_role' => 'admin_record_missing',
            default => $e->getMessage(),
        };
        $error = t(in_array($key, $errorKeys, true) ? $key : 'generic_error');
    } catch (Throwable $e) {
        error_log('Admin promotion: ' . $e->getMessage());
        $error = t($action === 'delete' ? 'admin_delete_promotion_error' : 'generic_error');
    }
    $promotion = $promotions->getPromotionOverview($promotionId) ?? $promotion;
}

$members = $memberships->listMembers($promotionId);
$pendingRequests = (new JoinRequestRepository())->listPending($promotionId);
function adminPromotionPageEscape(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="<?= adminPromotionPageEscape(locale()) ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= adminPromotionPageEscape($promotionName) ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
    <?= displayStylesheet() ?>
</head>
<body class="bg-light">
<?php require 'utils/admin_header.php'; ?>
<main class="container">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3><?= adminPromotionPageEscape($promotionName) ?></h3>
        <a class="btn btn-outline-secondary" href="admin_promotions.php"><?= t('back') ?></a>
    </div>
    <?php if ($success): ?><div class="alert alert-success"><?= adminPromotionPageEscape($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= adminPromotionPageEscape($error) ?></div><?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><?= t('admin_promotion_details') ?></div>
                <ul class="list-group list-group-flush" id="promotion-details">
                    <li class="list-group-item"><?= t('university') ?> : <strong><?= adminPromotionPageEscape(html_entity_decode((string) $promotion['university_name'], ENT_QUOTES, 'UTF-8')) ?></strong></li>
                    <li class="list-group-item"><?= t('status') ?> : <strong><?= adminPromotionPageEscape(t((string) $promotion['status'])) ?></strong></li>
                    <li class="list-group-item"><?= t('created_at') ?> : <?= adminPromotionPageEscape(date('d/m/Y', strtotime((string) $promotion['created_at']))) ?></li>
                    <li class="list-group-item"><?= t('admin_creator') ?> : <?= $promotion['creator_email'] !== null ? adminPromotionPageEscape(html_entity_decode((string) $promotion['creator_email'], ENT_QUOTES, 'UTF-8')) : '—' ?></li>
                    <li class="list-group-item"><?= t('members') ?> : <?= (int) $promotion['member_count'] ?> (<?= t('admin_ambassador_count', ['count' => (int) $promotion['ambassador_count']]) ?>)</li>
                    <li class="list-group-item"><?= t('admin_file_count') ?> : <?= (int) $promotion['file_count'] ?></li>
                    <li class="list-group-item"><?= t('storage_used') ?> : <?= storageUsage((new FileRepository())->getPromotionStorageUsed($promotionId), promotionStorageLimit()) ?></li>
                    <li class="list-group-item"><?= t('promotion_visibility') ?> : <?= t('hub_visibility_' . $promotion['visibility']) ?> · <?= t('hub_join_' . $promotion['join_policy']) ?></li>
                </ul>
            </div>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><?= t('admin_rename_promotion') ?></div>
                <div class="card-body">
                    <form method="POST" action="<?= adminPromotionPageEscape($pageUrl) ?>">
                        <input type="hidden" name="csrf_token" value="<?= adminPromotionPageEscape($_SESSION['csrf_token']) ?>"><input type="hidden" name="promotion_id" value="<?= adminPromotionPageEscape($promotionId) ?>"><input type="hidden" name="action" value="rename">
                        <input class="form-control mb-2" name="name" maxlength="255" value="<?= adminPromotionPageEscape($promotionName) ?>" required aria-label="<?= t('promotion_name') ?>">
                        <button type="submit" class="btn btn-secondary w-100"><?= t('save') ?></button>
                    </form>
                </div>
            </div>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><?= t('promotion_privacy') ?></div>
                <div class="card-body">
                    <form method="POST" action="<?= adminPromotionPageEscape($pageUrl) ?>" id="privacy">
                        <input type="hidden" name="csrf_token" value="<?= adminPromotionPageEscape($_SESSION['csrf_token']) ?>"><input type="hidden" name="promotion_id" value="<?= adminPromotionPageEscape($promotionId) ?>"><input type="hidden" name="action" value="privacy">
                        <?php $privacyPromotion = $promotion; require 'utils/promotion_privacy_fields.php'; ?>
                        <button type="submit" class="btn btn-secondary w-100"><?= t('save') ?></button>
                    </form>
                </div>
            </div>
            <div class="card shadow-sm border-danger mb-4">
                <div class="card-header bg-white fw-bold text-danger"><?= t('admin_delete_promotion') ?></div>
                <div class="card-body">
                    <p class="small"><?= t('admin_delete_promotion_warning') ?></p>
                    <form method="POST" action="<?= adminPromotionPageEscape($pageUrl) ?>" onsubmit="return confirm(<?= adminPromotionPageEscape(json_encode(t('admin_delete_promotion_warning'))) ?>);">
                        <input type="hidden" name="csrf_token" value="<?= adminPromotionPageEscape($_SESSION['csrf_token']) ?>"><input type="hidden" name="promotion_id" value="<?= adminPromotionPageEscape($promotionId) ?>"><input type="hidden" name="action" value="delete">
                        <button type="submit" class="btn btn-danger w-100"><?= t('admin_delete_promotion') ?></button>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-lg-8">
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><?= t('admin_add_member') ?></div>
                <div class="card-body">
                    <form method="POST" action="<?= adminPromotionPageEscape($pageUrl) ?>" class="row g-2">
                        <input type="hidden" name="csrf_token" value="<?= adminPromotionPageEscape($_SESSION['csrf_token']) ?>"><input type="hidden" name="promotion_id" value="<?= adminPromotionPageEscape($promotionId) ?>"><input type="hidden" name="action" value="add_member">
                        <div class="col-md-6"><input type="email" class="form-control" name="email" required placeholder="<?= t('email') ?>" aria-label="<?= t('email') ?>"></div>
                        <div class="col-md-3">
                            <select class="form-select" name="role" aria-label="<?= t('promotion_role') ?>">
                                <option value="member"><?= t('role_member') ?></option>
                                <option value="ambassador"><?= t('role_ambassador') ?></option>
                            </select>
                        </div>
                        <div class="col-md-3"><button type="submit" class="btn btn-primary w-100"><?= t('admin_add') ?></button></div>
                        <div class="form-text"><?= t('admin_add_member_help') ?></div>
                    </form>
                </div>
            </div>
            <div class="card shadow-sm mb-4" id="join-requests">
                <div class="card-header bg-white fw-bold"><?= t('join_requests') ?> (<?= count($pendingRequests) ?>)</div>
                <?php if (!$pendingRequests): ?>
                    <div class="card-body text-muted"><?= t('no_join_requests') ?></div>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($pendingRequests as $joinRequest): ?>
                            <li class="list-group-item d-flex justify-content-between">
                                <span><?= adminPromotionPageEscape(html_entity_decode((string) $joinRequest['email'], ENT_QUOTES, 'UTF-8')) ?></span>
                                <span class="text-muted small"><?= adminPromotionPageEscape(date('d/m/Y H:i', strtotime((string) $joinRequest['created_at']))) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="card-footer small text-muted"><?= t('admin_join_requests_help') ?></div>
                <?php endif; ?>
            </div>
            <div class="card shadow-sm">
                <div class="card-header bg-white fw-bold"><?= t('members') ?> (<?= count($members) ?>)</div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="members">
                        <thead class="table-light"><tr>
                            <th scope="col"><?= t('email') ?></th>
                            <th scope="col"><?= t('promotion_role') ?></th>
                            <th scope="col"><?= t('joined_on') ?></th>
                            <th scope="col"><?= t('action') ?></th>
                        </tr></thead>
                        <tbody>
                        <?php if (!$members): ?><tr><td colspan="4" class="text-center text-muted p-4"><?= t('admin_no_members') ?></td></tr><?php endif; ?>
                        <?php foreach ($members as $member): ?>
                            <?php $isAmbassador = $member['role'] === MembershipRepository::ROLE_AMBASSADOR; ?>
                            <tr>
                                <td>
                                    <?= adminPromotionPageEscape(html_entity_decode((string) $member['email'], ENT_QUOTES, 'UTF-8')) ?>
                                    <?php if ($member['activation_token'] !== null): ?><span class="badge bg-warning text-dark ms-1"><?= t('admin_not_activated') ?></span><?php endif; ?>
                                </td>
                                <td><span class="badge <?= $isAmbassador ? 'bg-success' : 'bg-secondary' ?>"><?= t('role_' . $member['role']) ?></span></td>
                                <td><?= adminPromotionPageEscape(date('d/m/Y', strtotime((string) $member['joined_at']))) ?></td>
                                <td>
                                    <form method="POST" action="<?= adminPromotionPageEscape($pageUrl) ?>" class="d-inline-flex flex-wrap gap-2">
                                        <input type="hidden" name="csrf_token" value="<?= adminPromotionPageEscape($_SESSION['csrf_token']) ?>"><input type="hidden" name="promotion_id" value="<?= adminPromotionPageEscape($promotionId) ?>"><input type="hidden" name="user_id" value="<?= adminPromotionPageEscape((string) $member['id']) ?>">
                                        <?php if ($isAmbassador): ?>
                                            <input type="hidden" name="role" value="member">
                                            <button type="submit" name="action" value="set_role" class="btn btn-outline-secondary btn-sm"><?= t('admin_remove_ambassador_role') ?></button>
                                        <?php elseif ($member['activation_token'] === null): ?>
                                            <input type="hidden" name="role" value="ambassador">
                                            <button type="submit" name="action" value="set_role" class="btn btn-outline-success btn-sm"><?= t('appoint_ambassador') ?></button>
                                        <?php endif; ?>
                                        <button type="submit" name="action" value="remove_member" class="btn btn-outline-danger btn-sm" onclick="return confirm(<?= adminPromotionPageEscape(json_encode(t('admin_remove_member_confirmation'))) ?>);"><?= t('remove_member') ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</main>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
</body>
</html>
