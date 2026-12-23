<?php
use CampusDrive\Infrastructure\Database\JoinRequestRepository;
use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UniversityRepository;

require_once 'utils/db.php';
require_once 'utils/session.php';
require_once 'utils/access.php';
require_once 'utils/i18n.php';
require_once 'utils/join_request_notifications.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$userId = (string) $_SESSION['user_id'];
$promotions = new PromotionRepository();
$memberships = new MembershipRepository();

// Only known keys reach t(): the translations may contain trusted HTML.
$errorKeys = ['promotion_inactive', 'promotion_missing', 'join_not_allowed', 'join_request_pending', 'join_request_too_soon'];
$joinRequests = new JoinRequestRepository();
$error = isset($_GET['error']) && is_string($_GET['error']) && in_array($_GET['error'], $errorKeys, true) ? t($_GET['error']) : '';
$success = match ($_GET['success'] ?? '') {
    'promo_created' => t('promotion_request_success'),
    'promotion_left' => t('promotion_left'),
    'join_request_sent' => t('join_request_sent'),
    'join_request_cancelled' => t('join_request_cancelled'),
    default => '',
};
$requestedName = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        http_response_code(400);
        die(t('security_error'));
    }
    if (($_POST['action'] ?? '') === 'join_promotion') {
        $joinId = is_string($_POST['promotion_id'] ?? null) ? $_POST['promotion_id'] : '';
        try {
            $memberships->joinOpenPromotion($joinId, $userId);
            (new LogRepository())->logMembership(LogRepository::ACTION_MEMBERSHIP_ADDED, $userId, $joinId, $userId, MembershipRepository::ROLE_MEMBER);
        } catch (InvalidArgumentException $e) {
            if ($e->getMessage() !== 'already_member') {
                header('Location: discover.php?error=join_not_allowed');
                exit;
            }
        }
        // Joined, or already a member: the promotion opens.
        header('Location: student.php?promotion=' . urlencode($joinId));
        exit;
    }
    if (in_array($_POST['action'] ?? '', ['request_join', 'cancel_join_request'], true)) {
        $joinId = is_string($_POST['promotion_id'] ?? null) ? $_POST['promotion_id'] : '';
        if ($_POST['action'] === 'cancel_join_request') {
            if ($joinRequests->cancel($joinId, $userId)) {
                (new LogRepository())->logMembership(LogRepository::ACTION_JOIN_REQUEST_CANCELLED, $userId, $joinId, $userId);
            }
            header('Location: discover.php?success=join_request_cancelled');
            exit;
        }
        try {
            $joinRequests->request($joinId, $userId);
            (new LogRepository())->logMembership(LogRepository::ACTION_JOIN_REQUEST_SENT, $userId, $joinId, $userId);
            notifyJoinRequest($joinId, $userId);
            header('Location: discover.php?success=join_request_sent');
        } catch (InvalidArgumentException $e) {
            header($e->getMessage() === 'already_member'
                ? 'Location: student.php?promotion=' . urlencode($joinId)
                : 'Location: discover.php?error=' . (in_array($e->getMessage(), $errorKeys, true) ? $e->getMessage() : 'join_not_allowed'));
        }
        exit;
    }
    if (($_POST['action'] ?? '') === 'request_promotion') {
        $requestedName = is_string($_POST['promo_name'] ?? null) ? $_POST['promo_name'] : '';
        try {
            $promotions->requestPromotion($requestedName);
            header('Location: discover.php?success=promo_created');
            exit;
        } catch (InvalidArgumentException $e) {
            $allowed = ['admin_invalid_promotion_name', 'promotion_request_pending', 'promotion_university_unknown'];
            $error = t(in_array($e->getMessage(), $allowed, true) ? $e->getMessage() : 'promotion_request_error');
        } catch (Throwable $e) {
            error_log('Promotion request: ' . $e->getMessage());
            $error = t('promotion_request_error');
        }
    }
}

$myPromotions = $memberships->listForUser($userId);
$pendingRequest = $promotions->getPendingRequest($userId);
$university = (new UniversityRepository())->findForUser($userId);
// The visible promotions of the user's university; none without a university.
$search = isset($_GET['q']) && is_string($_GET['q']) ? mb_substr(trim($_GET['q']), 0, 255) : '';
$hubPromotions = $university === null ? [] : $promotions->listForHub((string) $university['id'], $userId);
$myRequests = $joinRequests->forUser($userId);
$waitingRequests = $joinRequests->countPendingForAmbassador($userId);
if ($search !== '') {
    $hubPromotions = array_values(array_filter($hubPromotions, static fn(array $p): bool
        => mb_stripos(html_entity_decode((string) $p['name'], ENT_QUOTES, 'UTF-8') . ' ' . (string) $p['description'], $search, 0, 'UTF-8') !== false));
}
function hubEscape(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="<?= hubEscape(locale()) ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('hub') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
</head>
<body class="bg-light">
<nav class="navbar navbar-dark bg-primary mb-4 shadow">
    <div class="container">
        <span class="navbar-brand mb-0 h1"><?= t('hub') ?></span>
        <img src="assets/img/campusdrivewhite.webp" alt="Logo" class="img-fluid" style="max-height: 50px;">
        <div>
            <a href="discover.php" class="btn btn-light btn-sm me-2"><?= t('hub') ?></a>
            <a href="settings.php" class="btn btn-outline-light btn-sm me-2"><?= t('settings') ?></a>
            <form method="POST" action="logout.php" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= hubEscape($_SESSION['csrf_token']) ?>">
                <button type="submit" class="btn btn-outline-danger btn-sm"><?= t('logout') ?></button>
            </form>
        </div>
    </div>
</nav>
<main class="container">
    <?php if ($error): ?><div class="alert alert-danger"><?= hubEscape($error) ?></div><?php endif; ?>
    <?php if ($success): ?><div class="alert alert-success"><?= hubEscape($success) ?></div><?php endif; ?>
    <?php if ($university !== null): ?>
        <p class="text-muted"><?= t('hub_university', ['university' => hubEscape($university['name'])]) ?></p>
    <?php endif; ?>

    <section class="card shadow-sm mb-4" id="my-promotions">
        <div class="card-header bg-white fw-bold"><?= t('my_promotions') ?></div>
        <?php if (!$myPromotions): ?>
            <div class="card-body"><p class="text-muted mb-0"><?= t('no_promotion') ?></p></div>
        <?php else: ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($myPromotions as $promotion): ?>
                    <?php $query = '?promotion=' . urlencode((string) $promotion['id']); ?>
                    <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div>
                            <strong><?= hubEscape(html_entity_decode((string) $promotion['name'], ENT_QUOTES, 'UTF-8')) ?></strong>
                            <span class="badge bg-secondary ms-2"><?= t('role_' . $promotion['role']) ?></span>
                            <?php if ($promotion['status'] !== 'active'): ?>
                                <span class="badge bg-warning text-dark ms-1"><?= t('pending_approval') ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($promotion['status'] === 'active'): ?>
                            <div class="d-flex gap-2">
                                <a class="btn btn-primary btn-sm" href="student.php<?= hubEscape($query) ?>"><?= t('open_promotion') ?></a>
                                <?php if ($promotion['role'] === MembershipRepository::ROLE_AMBASSADOR): ?>
                                    <a class="btn btn-outline-secondary btn-sm" href="ambassador.php<?= hubEscape($query) ?>"><?= t('ambassador_area') ?><?php if (($waitingRequests[(string) $promotion['id']] ?? 0) > 0): ?> <span class="badge bg-danger" title="<?= hubEscape(t('join_requests')) ?>" data-waiting-requests><?= $waitingRequests[(string) $promotion['id']] ?></span><?php endif; ?></a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <div class="row g-4">
        <div class="col-lg-8">
            <section class="card shadow-sm h-100" id="join-promotion">
                <div class="card-header bg-white fw-bold"><?= t('join_promotion') ?></div>
                <div class="card-body">
                    <p><?= t('join_promotion_help') ?></p>
                    <?php if ($university !== null): ?>
                        <form method="GET" action="discover.php" class="input-group mb-3">
                            <input type="search" name="q" class="form-control" value="<?= hubEscape($search) ?>" aria-label="<?= hubEscape(t('hub_search')) ?>" placeholder="<?= hubEscape(t('hub_search')) ?>">
                            <button type="submit" class="btn btn-secondary"><?= t('search') ?></button>
                            <?php if ($search !== ''): ?><a href="discover.php" class="btn btn-outline-secondary"><?= t('admin_clear_search') ?></a><?php endif; ?>
                        </form>
                    <?php endif; ?>
                    <?php if (!$hubPromotions): ?>
                        <p class="text-muted mb-0" id="hub-empty"><?= t($search !== '' ? 'no_results' : 'hub_no_promotions') ?></p>
                    <?php else: ?>
                        <ul class="list-group" id="hub-promotions">
                            <?php foreach ($hubPromotions as $promotion): ?>
                                <li class="list-group-item" data-promotion="<?= hubEscape((string) $promotion['id']) ?>">
                                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                        <div>
                                            <strong><?= hubEscape(html_entity_decode((string) $promotion['name'], ENT_QUOTES, 'UTF-8')) ?></strong>
                                            <span class="text-muted small ms-2"><?= t('hub_member_count', ['count' => $promotion['member_count']]) ?></span>
                                            <?php if ($promotion['description'] !== null): ?>
                                                <p class="mb-0 small" style="white-space: pre-line"><?= hubEscape((string) $promotion['description']) ?></p>
                                            <?php endif; ?>
                                        </div>
                                        <div class="text-end">
                                            <?php $joinRequest = $myRequests[(string) $promotion['id']] ?? null; ?>
                                            <?php if ($promotion['is_member']): ?>
                                                <a class="btn btn-primary btn-sm" href="student.php?promotion=<?= hubEscape(urlencode((string) $promotion['id'])) ?>"><?= t('open_promotion') ?></a>
                                            <?php elseif (($joinRequest['status'] ?? null) === JoinRequestRepository::STATUS_PENDING): ?>
                                                <span class="badge bg-warning text-dark d-block mb-1" data-request="pending"><?= t('join_request_waiting') ?></span>
                                                <form method="POST" action="discover.php">
                                                    <input type="hidden" name="csrf_token" value="<?= hubEscape($_SESSION['csrf_token']) ?>">
                                                    <input type="hidden" name="action" value="cancel_join_request">
                                                    <input type="hidden" name="promotion_id" value="<?= hubEscape((string) $promotion['id']) ?>">
                                                    <button type="submit" class="btn btn-outline-secondary btn-sm"><?= t('join_request_cancel') ?></button>
                                                </form>
                                            <?php elseif ($promotion['join_policy'] === 'request' && ($joinRequest['can_ask_again_at'] ?? null) !== null): ?>
                                                <span class="badge bg-danger" data-request="rejected"><?= t('join_request_rejected') ?></span>
                                                <small class="text-muted d-block"><?= t('join_request_again_on', ['date' => date('d/m/Y H:i', strtotime((string) $joinRequest['can_ask_again_at']))]) ?></small>
                                            <?php elseif ($promotion['join_policy'] === 'request'): ?>
                                                <form method="POST" action="discover.php">
                                                    <input type="hidden" name="csrf_token" value="<?= hubEscape($_SESSION['csrf_token']) ?>">
                                                    <input type="hidden" name="action" value="request_join">
                                                    <input type="hidden" name="promotion_id" value="<?= hubEscape((string) $promotion['id']) ?>">
                                                    <button type="submit" class="btn btn-outline-primary btn-sm"><?= t('join_request_send') ?></button>
                                                </form>
                                            <?php elseif ($promotion['join_policy'] === 'open'): ?>
                                                <form method="POST" action="discover.php">
                                                    <input type="hidden" name="csrf_token" value="<?= hubEscape($_SESSION['csrf_token']) ?>">
                                                    <input type="hidden" name="action" value="join_promotion">
                                                    <input type="hidden" name="promotion_id" value="<?= hubEscape((string) $promotion['id']) ?>">
                                                    <button type="submit" class="btn btn-success btn-sm"><?= t('hub_join') ?></button>
                                                </form>
                                            <?php else: ?>
                                                <span class="badge bg-light text-dark border"><?= t('hub_join_' . $promotion['join_policy']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </section>
        </div>
        <div class="col-lg-4">
            <section class="card shadow-sm h-100 border-primary" id="request-promotion">
                <div class="card-header bg-primary text-white fw-bold"><?= t('request_promotion') ?></div>
                <div class="card-body">
                    <?php if ($pendingRequest !== null): ?>
                        <p class="mb-0"><?= t('promotion_request_waiting', ['name' => hubEscape(html_entity_decode((string) $pendingRequest['name'], ENT_QUOTES, 'UTF-8'))]) ?></p>
                    <?php elseif ($university === null): ?>
                        <p class="mb-0"><?= t('promotion_university_unknown') ?></p>
                    <?php else: ?>
                        <p><?= t('request_promotion_help') ?></p>
                        <form method="POST" action="discover.php">
                            <input type="hidden" name="csrf_token" value="<?= hubEscape($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="action" value="request_promotion">
                            <div class="mb-3">
                                <label class="form-label" for="promo-name"><?= t('promotion_name') ?></label>
                                <input type="text" class="form-control" id="promo-name" name="promo_name" maxlength="255" value="<?= hubEscape($requestedName) ?>" placeholder="<?= hubEscape(t('promotion_placeholder')) ?>" required>
                            </div>
                            <button type="submit" class="btn btn-primary"><?= t('submit_request') ?></button>
                        </form>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    </div>
</main>
</body>
</html>
