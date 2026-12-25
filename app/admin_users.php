<?php
use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\MfaRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UniversityRepository;
use CampusDrive\Infrastructure\Database\UserRepository;

require_once 'utils/db.php';
require_once 'utils/session.php';
require_once 'utils/i18n.php';
require_once 'utils/mail.php';
require_once 'utils/emailTemplates/password_reset.php';
require_once 'utils/mfa_reset.php';
require_once 'utils/admin_memberships.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$users = new UserRepository();
$promotions = new PromotionRepository();
$logs = new LogRepository();
$mfa = new MfaRepository();
$adminId = (string) $_SESSION['user_id'];
$error = '';
$search = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$promotionFilter = isset($_GET['promotion']) && is_string($_GET['promotion']) ? trim($_GET['promotion']) : '';
$universityFilter = isset($_GET['university']) && is_string($_GET['university']) ? trim($_GET['university']) : '';
$filterParams = [];
if ($search !== '') {
    $filterParams['q'] = $search;
}
if ($promotionFilter !== '') {
    $filterParams['promotion'] = $promotionFilter;
}
if ($universityFilter !== '') {
    $filterParams['university'] = $universityFilter;
}
$searchQuery = $filterParams ? '?' . http_build_query($filterParams) : '';
$successKeys = ['admin_updated', 'admin_user_deleted', 'admin_reset_sent', 'admin_mfa_reset_done', 'admin_member_added', 'admin_member_removed'];
$success = isset($_GET['success']) && is_string($_GET['success']) && in_array($_GET['success'], $successKeys, true)
    ? t($_GET['success']) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        http_response_code(400);
        die(t('security_error'));
    }
    $action = $_POST['action'] ?? '';
    $userId = $_POST['user_id'] ?? '';
    try {
        if (!is_string($action) || !is_string($userId) || $userId === '') {
            throw new InvalidArgumentException('admin_record_missing');
        }
        if ($action === 'email') {
            if (!isset($_POST['email']) || !is_string($_POST['email'])) {
                throw new InvalidArgumentException('invalid_admin_email');
            }
            $oldEmail = $users->getUserDetails($userId)['email'] ?? null;
            $users->updateEmail($userId, $_POST['email']);
            $newEmail = $users->getUserDetails($userId)['email'] ?? null;
            if ($newEmail !== $oldEmail) {
                $logs->logChange(LogRepository::ACTION_ACCOUNT_EMAIL_CHANGED, $adminId, ['account' => $oldEmail . ' (' . $userId . ')', 'new email' => $newEmail]);
            }
            $result = 'admin_updated';
        } elseif ($action === 'add_membership' || $action === 'remove_membership') {
            $promotionId = $_POST['promotion_id'] ?? '';
            if (!is_string($promotionId) || $promotionId === '') {
                throw new InvalidArgumentException('admin_record_missing');
            }
            if ($action === 'add_membership') {
                adminAddMember($promotionId, $userId, is_string($_POST['role'] ?? null) ? $_POST['role'] : '');
                $result = 'admin_member_added';
            } else {
                adminRemoveMember($promotionId, $userId);
                $result = 'admin_member_removed';
            }
        } elseif ($action === 'delete') {
            $deletedEmail = $users->getUserDetails($userId)['email'] ?? null;
            if (!$users->deleteUserForAdmin($userId, $adminId)) {
                throw new InvalidArgumentException('admin_record_missing');
            }
            $logs->logChange(LogRepository::ACTION_ACCOUNT_DELETED, $adminId, ['account' => $deletedEmail . ' (' . $userId . ')']);
            $result = 'admin_user_deleted';
        } elseif ($action === 'reset') {
            $token = bin2hex(random_bytes(32));
            $accountEmail = $users->createPasswordResetTokenForUser($userId, hash('sha256', $token), time() + 3600);
            if ($accountEmail === null) {
                throw new InvalidArgumentException('admin_record_missing');
            }
            $link = rtrim(APP_BASE_URL, '/') . '/reset_password.php?token=' . urlencode($token);
            $template = passwordResetEmailTemplate($link);
            $sent = (bool) (new Mailer())->sendMail(html_entity_decode($accountEmail, ENT_QUOTES, 'UTF-8'), $template['subject'], $template['body']);
            $logs->logChange(LogRepository::ACTION_PASSWORD_RESET_SENT, $adminId, ['account' => $accountEmail . ' (' . $userId . ')'], $sent);
            if (!$sent) {
                throw new RuntimeException('admin_mail_failed');
            }
            $result = 'admin_reset_sent';
        } elseif ($action === 'reset_mfa') {
            // A stolen administrator session must not be enough to remove its own second factor.
            if ($userId === $adminId) {
                throw new InvalidArgumentException('admin_mfa_reset_self');
            }
            $account = $users->getUserDetails($userId) ?? throw new InvalidArgumentException('admin_record_missing');
            if (!resetMfa($account, $adminId)) {
                throw new InvalidArgumentException('admin_mfa_not_set');
            }
            $result = 'admin_mfa_reset_done';
        } else {
            throw new InvalidArgumentException('generic_error');
        }
        header('Location: admin_users.php?' . http_build_query(['success' => $result] + $filterParams));
        exit;
    } catch (InvalidArgumentException $e) {
        $allowed = ['admin_record_missing', 'invalid_admin_email', 'admin_email_taken', 'admin_cannot_delete_self', 'admin_member_other_university',
            'admin_member_not_activated', 'admin_already_member', 'admin_last_ambassador', 'admin_mfa_reset_self', 'admin_mfa_not_set', 'generic_error'];
        $key = match ($e->getMessage()) {
            'last_ambassador' => 'admin_last_ambassador',
            'membership_missing', 'invalid_membership_role' => 'admin_record_missing',
            default => $e->getMessage(),
        };
        $error = t(in_array($key, $allowed, true) ? $key : 'generic_error');
    } catch (Throwable $e) {
        error_log('Admin user management: ' . $e->getMessage());
        $error = t($e->getMessage() === 'admin_mail_failed' ? 'admin_mail_failed' : 'generic_error');
    }
}

$allUsers = $users->getAllUsers();
$protectedIds = $mfa->protectedUserIds();
$allPromotions = $promotions->listPromotionsForAdmin();
$universities = (new UniversityRepository())->listUniversities();
// Each account's university, from the domain of its address (the same rule as registration).
$universityByDomain = [];
foreach ($universities as $university) {
    foreach ($university['domains'] as $domain) {
        $universityByDomain[$domain] = $university;
    }
}
$allUsers = array_map(static function (array $user) use ($universityByDomain): array {
    $domain = UniversityRepository::emailDomain(html_entity_decode((string) $user['email'], ENT_QUOTES, 'UTF-8'));
    return $user + ['university' => $domain === null ? null : ($universityByDomain[$domain] ?? null)];
}, $allUsers);
if ($universityFilter !== '') {
    $allUsers = array_filter($allUsers, static fn(array $user): bool => ($user['university']['id'] ?? null) === $universityFilter);
}
$selectedPromotion = null;
if ($promotionFilter !== '') {
    foreach ($allPromotions as $promotion) {
        if ($promotion['id'] === $promotionFilter) {
            $selectedPromotion = $promotion;
            break;
        }
    }
    if ($selectedPromotion === null) {
        $error = t('admin_record_missing');
        $allUsers = [];
    } else {
        $allUsers = array_filter($allUsers, static fn(array $user): bool => in_array($promotionFilter, array_column($user['memberships'], 'promotion_id'), true));
    }
}
if ($search !== '') {
    $allUsers = array_filter($allUsers, static function (array $user) use ($search): bool {
        $fields = [
            html_entity_decode($user['email'], ENT_QUOTES, 'UTF-8'),
            t($user['role']),
        ];
        foreach ($user['memberships'] ?: [['name' => t('admin_unassigned')]] as $membership) {
            $fields[] = html_entity_decode($membership['name'], ENT_QUOTES, 'UTF-8');
        }
        foreach ($fields as $field) {
            if (mb_stripos($field, $search, 0, 'UTF-8') !== false) {
                return true;
            }
        }
        return false;
    });
}
function adminUserEscape(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
/** "Promo A (Ambassador), Promo B", or "No promotion". */
function adminUserMemberships(array $user): string
{
    if (!$user['memberships']) {
        return t('admin_unassigned');
    }
    return implode(', ', array_map(static fn(array $m): string => html_entity_decode($m['name'], ENT_QUOTES, 'UTF-8')
        . ($m['role'] === 'ambassador' ? ' (' . t('role_ambassador') . ')' : ''), $user['memberships']));
}
?>
<!DOCTYPE html>
<html lang="<?= adminUserEscape(locale()) ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('manage_users') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
</head>
<body class="bg-light">
<?php require 'utils/admin_header.php'; ?>
<main class="container">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3><?= t('manage_users') ?></h3>
        <a class="btn btn-outline-secondary" href="<?= $promotionFilter !== '' ? 'admin_promotions.php' : 'admin.php' ?>"><?= t('back') ?></a>
    </div>
    <?php if ($success): ?><div class="alert alert-success"><?= adminUserEscape($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= adminUserEscape($error) ?></div><?php endif; ?>
    <?php if ($selectedPromotion): ?>
        <p><?= t('admin_promotion_users') ?>: <strong><?= adminUserEscape(html_entity_decode($selectedPromotion['name'], ENT_QUOTES, 'UTF-8')) ?></strong>
            <a href="admin_users.php"><?= t('admin_show_all_users') ?></a>
        </p>
    <?php endif; ?>
    <form method="GET" action="admin_users.php" class="mb-3">
        <?php if ($promotionFilter !== ''): ?><input type="hidden" name="promotion" value="<?= adminUserEscape($promotionFilter) ?>"><?php endif; ?>
        <label for="user-search" class="form-label"><?= t('admin_search_users') ?></label>
        <div class="input-group">
            <input id="user-search" type="search" name="q" class="form-control" value="<?= adminUserEscape($search) ?>">
            <select name="university" class="form-select" style="max-width: 16rem" aria-label="<?= t('university') ?>">
                <option value=""><?= t('admin_all') ?></option>
                <?php foreach ($universities as $university): ?>
                    <option value="<?= adminUserEscape((string) $university['id']) ?>" <?= $universityFilter === (string) $university['id'] ? 'selected' : '' ?>><?= adminUserEscape(html_entity_decode((string) $university['name'], ENT_QUOTES, 'UTF-8')) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-secondary"><?= t('search') ?></button>
            <?php if ($search !== '' || $universityFilter !== ''): ?><a href="admin_users.php<?= $promotionFilter !== '' ? '?promotion=' . adminUserEscape(urlencode($promotionFilter)) : '' ?>" class="btn btn-outline-secondary"><?= t('admin_clear_search') ?></a><?php endif; ?>
        </div>
    </form>
    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light"><tr>
                    <th scope="col"><?= t('email') ?></th>
                    <th scope="col"><?= t('current_role') ?></th>
                    <th scope="col"><?= t('promotion_name') ?></th>
                    <th scope="col"><?= t('action') ?></th>
                </tr></thead>
                <tbody>
                <?php if (!$allUsers): ?>
                    <tr><td colspan="4" class="text-center text-muted p-4"><?= t('no_results') ?></td></tr>
                <?php endif; ?>
                <?php foreach ($allUsers as $user): ?>
                    <?php $id = adminUserEscape((string) $user['id']); $email = html_entity_decode($user['email'], ENT_QUOTES, 'UTF-8'); ?>
                    <tr>
                        <td><?= adminUserEscape($email) ?></td>
                        <td><?= adminUserEscape(t($user['role'])) ?></td>
                        <td><?= adminUserEscape(adminUserMemberships($user)) ?></td>
                        <td>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#email-modal-<?= $id ?>"><?= t('admin_change_email') ?></button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#promotion-modal-<?= $id ?>"><?= t('admin_user_promotions') ?></button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#mail-modal-<?= $id ?>"><?= t('admin_send_email') ?></button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#reset-modal-<?= $id ?>"><?= t('admin_reset') ?></button>
                                <?php if ($user['id'] !== $_SESSION['user_id'] && in_array((string) $user['id'], $protectedIds, true)): ?>
                                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#mfa-modal-<?= $id ?>"><?= t('admin_mfa_reset') ?></button>
                                <?php endif; ?>
                                <?php if ($user['id'] !== $_SESSION['user_id']): ?>
                                    <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#delete-modal-<?= $id ?>"><?= t('delete_account') ?></button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>
<?php foreach ($allUsers as $user): ?>
    <?php
    $id = adminUserEscape((string) $user['id']);
    $email = html_entity_decode($user['email'], ENT_QUOTES, 'UTF-8');
    $memberOf = array_column($user['memberships'], 'promotion_id');
    // Promotions the account can be added to: those of its university it is not a member of yet.
    $joinable = $user['university'] === null ? [] : array_filter($allPromotions, static fn(array $p): bool
        => (string) $p['university_id'] === (string) $user['university']['id'] && !in_array((string) $p['id'], $memberOf, true));
    // Its deletion is refused while it is the last ambassador of an active promotion.
    $lastAmbassadorOf = array_filter($user['memberships'], static fn(array $m): bool
        => $m['role'] === MembershipRepository::ROLE_AMBASSADOR && $m['status'] === 'active' && $m['ambassador_count'] === 1);
    ?>
    <div class="modal fade" id="email-modal-<?= $id ?>" tabindex="-1" aria-labelledby="email-title-<?= $id ?>" aria-hidden="true">
        <div class="modal-dialog">
            <form method="POST" action="admin_users.php<?= adminUserEscape($searchQuery) ?>" class="modal-content">
                <input type="hidden" name="csrf_token" value="<?= adminUserEscape($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="email"><input type="hidden" name="user_id" value="<?= $id ?>">
                <div class="modal-header">
                    <h2 class="modal-title fs-5" id="email-title-<?= $id ?>"><?= t('admin_change_email') ?></h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('close') ?>"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label" for="email-<?= $id ?>"><?= t('email') ?></label>
                    <input class="form-control" type="email" id="email-<?= $id ?>" name="email" maxlength="255" value="<?= adminUserEscape($email) ?>" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                    <button type="submit" class="btn btn-secondary"><?= t('save') ?></button>
                </div>
            </form>
        </div>
    </div>
    <div class="modal fade" id="promotion-modal-<?= $id ?>" tabindex="-1" aria-labelledby="promotion-title-<?= $id ?>" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title fs-5" id="promotion-title-<?= $id ?>"><?= t('admin_user_promotions') ?> : <?= adminUserEscape($email) ?></h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('close') ?>"></button>
                </div>
                <div class="modal-body">
                    <p class="small text-muted"><?= t('university') ?> : <?= $user['university'] !== null ? adminUserEscape(html_entity_decode((string) $user['university']['name'], ENT_QUOTES, 'UTF-8')) : t('admin_no_university') ?></p>
                    <?php if (!$user['memberships']): ?>
                        <p class="text-muted"><?= t('admin_unassigned') ?></p>
                    <?php else: ?>
                        <ul class="list-group mb-3">
                            <?php foreach ($user['memberships'] as $membership): ?>
                                <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                    <span>
                                        <a href="admin_promotion.php?id=<?= adminUserEscape(urlencode($membership['promotion_id'])) ?>"><?= adminUserEscape(html_entity_decode((string) $membership['name'], ENT_QUOTES, 'UTF-8')) ?></a>
                                        <span class="badge <?= $membership['role'] === MembershipRepository::ROLE_AMBASSADOR ? 'bg-success' : 'bg-secondary' ?> ms-1"><?= t('role_' . $membership['role']) ?></span>
                                    </span>
                                    <form method="POST" action="admin_users.php<?= adminUserEscape($searchQuery) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= adminUserEscape($_SESSION['csrf_token']) ?>">
                                        <input type="hidden" name="action" value="remove_membership"><input type="hidden" name="user_id" value="<?= $id ?>">
                                        <input type="hidden" name="promotion_id" value="<?= adminUserEscape($membership['promotion_id']) ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm" onclick="return confirm(<?= adminUserEscape(json_encode(t('admin_remove_member_confirmation'))) ?>);"><?= t('remove_member') ?></button>
                                    </form>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($joinable): ?>
                        <form method="POST" action="admin_users.php<?= adminUserEscape($searchQuery) ?>" class="row g-2">
                            <input type="hidden" name="csrf_token" value="<?= adminUserEscape($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="action" value="add_membership"><input type="hidden" name="user_id" value="<?= $id ?>">
                            <div class="col-md-6">
                                <select class="form-select" name="promotion_id" aria-label="<?= t('promotion_name') ?>">
                                    <?php foreach ($joinable as $promotion): ?>
                                        <option value="<?= adminUserEscape((string) $promotion['id']) ?>"><?= adminUserEscape(html_entity_decode((string) $promotion['name'], ENT_QUOTES, 'UTF-8')) ?> (<?= adminUserEscape(t((string) $promotion['status'])) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <select class="form-select" name="role" aria-label="<?= t('promotion_role') ?>">
                                    <option value="member"><?= t('role_member') ?></option>
                                    <?php if ($user['activation_token'] === null): ?><option value="ambassador"><?= t('role_ambassador') ?></option><?php endif; ?>
                                </select>
                            </div>
                            <div class="col-md-3"><button type="submit" class="btn btn-primary w-100"><?= t('admin_add') ?></button></div>
                        </form>
                    <?php elseif ($user['university'] === null): ?>
                        <p class="small text-muted mb-0"><?= t('admin_no_university_help') ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="modal fade" id="mail-modal-<?= $id ?>" tabindex="-1" aria-labelledby="mail-title-<?= $id ?>" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title fs-5" id="mail-title-<?= $id ?>"><?= t('admin_send_email') ?></h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('close') ?>"></button>
                </div>
                <div class="modal-body"><?= t('admin_mail_confirm') ?> <strong><?= adminUserEscape($email) ?></strong>?</div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                    <a class="btn btn-secondary" href="mailto:<?= adminUserEscape(rawurlencode($email)) ?>"><?= t('admin_send_email') ?></a>
                </div>
            </div>
        </div>
    </div>
    <div class="modal fade" id="reset-modal-<?= $id ?>" tabindex="-1" aria-labelledby="reset-title-<?= $id ?>" aria-hidden="true">
        <div class="modal-dialog">
            <form method="POST" action="admin_users.php<?= adminUserEscape($searchQuery) ?>" class="modal-content">
                <input type="hidden" name="csrf_token" value="<?= adminUserEscape($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="reset"><input type="hidden" name="user_id" value="<?= $id ?>">
                <div class="modal-header">
                    <h2 class="modal-title fs-5" id="reset-title-<?= $id ?>"><?= t('admin_reset') ?></h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('close') ?>"></button>
                </div>
                <div class="modal-body"><?= t('admin_reset_confirm') ?> <strong><?= adminUserEscape($email) ?></strong>?</div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                    <button type="submit" class="btn btn-secondary"><?= t('admin_reset') ?></button>
                </div>
            </form>
        </div>
    </div>
    <?php if ($user['id'] !== $_SESSION['user_id'] && in_array((string) $user['id'], $protectedIds, true)): ?>
        <div class="modal fade" id="mfa-modal-<?= $id ?>" tabindex="-1" aria-labelledby="mfa-title-<?= $id ?>" aria-hidden="true">
            <div class="modal-dialog">
                <form method="POST" action="admin_users.php<?= adminUserEscape($searchQuery) ?>" class="modal-content">
                    <input type="hidden" name="csrf_token" value="<?= adminUserEscape($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="reset_mfa"><input type="hidden" name="user_id" value="<?= $id ?>">
                    <div class="modal-header">
                        <h2 class="modal-title fs-5" id="mfa-title-<?= $id ?>"><?= t('admin_mfa_reset') ?></h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('close') ?>"></button>
                    </div>
                    <div class="modal-body">
                        <p><strong><?= adminUserEscape($email) ?></strong></p>
                        <p class="mb-0"><?= t('admin_mfa_reset_confirm') ?></p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                        <button type="submit" class="btn btn-danger"><?= t('admin_mfa_reset') ?></button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($user['id'] !== $_SESSION['user_id']): ?>
        <div class="modal fade" id="delete-modal-<?= $id ?>" tabindex="-1" aria-labelledby="delete-title-<?= $id ?>" aria-hidden="true">
            <div class="modal-dialog">
                <form method="POST" action="admin_users.php<?= adminUserEscape($searchQuery) ?>" class="modal-content">
                    <input type="hidden" name="csrf_token" value="<?= adminUserEscape($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="delete"><input type="hidden" name="user_id" value="<?= $id ?>">
                    <div class="modal-header">
                        <h2 class="modal-title fs-5" id="delete-title-<?= $id ?>"><?= t('delete_account') ?></h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('close') ?>"></button>
                    </div>
                    <div class="modal-body">
                        <p><strong><?= adminUserEscape($email) ?></strong></p>
                        <p class="mb-0"><?= t('admin_delete_user_warning') ?></p>
                        <?php if ($lastAmbassadorOf): ?>
                            <div class="alert alert-warning mt-3 mb-0" data-warning="last-ambassador">
                                <?= t('admin_last_ambassador') ?>
                                <ul class="mb-0">
                                    <?php foreach ($lastAmbassadorOf as $membership): ?>
                                        <li><a href="admin_promotion.php?id=<?= adminUserEscape(urlencode($membership['promotion_id'])) ?>"><?= adminUserEscape(html_entity_decode((string) $membership['name'], ENT_QUOTES, 'UTF-8')) ?></a></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                        <button type="submit" class="btn btn-danger" <?= $lastAmbassadorOf ? 'disabled' : '' ?>><?= t('delete_account') ?></button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>
<?php endforeach; ?>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
</body>
</html>
