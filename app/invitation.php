<?php
use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\InvitationRepository;
use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;

require_once 'utils/db.php';
require_once 'utils/session.php';
require_once 'utils/i18n.php';

/*
 * Invitation page: the link of the invitation email leads here, for new and existing accounts alike.
 * Opening the link changes nothing (mail filters visit links on their own): the invited person joins
 * with a button, signed in to the account whose address is the invitation's.
 */

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$token = $_POST['token'] ?? $_GET['token'] ?? '';
$token = is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1 ? $token : '';
$invitations = new InvitationRepository();
$invitation = $token === '' ? null : $invitations->getInvitationByToken($token);
$promotion = $invitation === null ? null : (new PromotionRepository())->getPromotionDetails((string) $invitation['promotion_id']);
if ($promotion === null) {
    $invitation = null;
}

$userId = isset($_SESSION['user_id']) ? (string) $_SESSION['user_id'] : null;
$account = $userId === null ? null : (new UserRepository())->getUserDetails($userId);
$state = match (true) {
    $invitation === null => 'invalid',
    $account === null => 'signed_out',
    strtolower((string) $account['email']) !== strtolower((string) $invitation['email']) => 'other_account',
    (new MembershipRepository())->isMember((string) $promotion['id'], $userId) => 'already_member',
    default => 'can_join',
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        http_response_code(400);
        die(t('security_error'));
    }
    if ($state === 'can_join' || $state === 'already_member') {
        // The used invitation and the membership go together: a token can only be used once.
        $connection = DatabaseConnection::getConnection();
        $connection->beginTransaction();
        $joined = false;
        try {
            $consumed = (new InvitationRepository($connection))->consumeInvitation($token);
            if ($consumed !== null) {
                $joined = (new MembershipRepository($connection))->addMember((string) $consumed['promotion_id'], $userId);
            }
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        if ($joined) {
            (new LogRepository())->logMembership(LogRepository::ACTION_MEMBERSHIP_ADDED, $userId, (string) $consumed['promotion_id'], $userId, MembershipRepository::ROLE_MEMBER);
        }
        if ($consumed !== null) {
            header('Location: student.php?promotion=' . urlencode((string) $consumed['promotion_id']));
            exit;
        }
        $state = 'invalid';
    }
}

$promotionName = $promotion === null ? '' : html_entity_decode((string) $promotion['name'], ENT_QUOTES, 'UTF-8');
function invitationEscape(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="<?= invitationEscape(locale()) ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('invitation_title') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
    <?= displayStylesheet() ?>
</head>
<body class="bg-light d-flex align-items-center vh-100">
<main class="container">
    <div class="row justify-content-center">
        <div class="col-md-6">
            <div class="card shadow-sm" id="invitation" data-state="<?= invitationEscape($state) ?>">
                <div class="card-header bg-primary text-white text-center">
                    <img src="assets/img/campusdrivewhite.webp" alt="Logo" class="img-fluid" style="max-height: 100px;">
                    <h1 class="h5 mt-2 mb-0"><?= t('invitation_title') ?></h1>
                </div>
                <div class="card-body p-4">
                    <?php if ($state === 'invalid'): ?>
                        <div class="alert alert-danger"><?= t('invalid_invitation') ?></div>
                        <a href="index.php" class="btn btn-outline-secondary w-100"><?= t('home') ?></a>
                    <?php else: ?>
                        <p><?= t('invitation_to_promotion', ['promotion' => '<strong>' . invitationEscape($promotionName) . '</strong>']) ?></p>
                        <?php if ($state === 'signed_out'): ?>
                            <p class="text-muted"><?= t('invitation_sign_in_help') ?></p>
                            <a href="login.php?next=<?= invitationEscape(urlencode('invitation.php?token=' . $token)) ?>" class="btn btn-primary w-100 mb-2"><?= t('sign_in') ?></a>
                            <a href="register.php?token=<?= invitationEscape(urlencode($token)) ?>" class="btn btn-outline-primary w-100"><?= t('create_account') ?></a>
                        <?php elseif ($state === 'other_account'): ?>
                            <div class="alert alert-warning"><?= t('invitation_other_account') ?></div>
                            <form method="POST" action="logout.php">
                                <input type="hidden" name="csrf_token" value="<?= invitationEscape($_SESSION['csrf_token']) ?>">
                                <button type="submit" class="btn btn-outline-secondary w-100"><?= t('logout') ?></button>
                            </form>
                        <?php else: ?>
                            <?php if ($state === 'already_member'): ?>
                                <div class="alert alert-info"><?= t('invitation_already_member') ?></div>
                            <?php endif; ?>
                            <form method="POST" action="invitation.php">
                                <input type="hidden" name="csrf_token" value="<?= invitationEscape($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="token" value="<?= invitationEscape($token) ?>">
                                <button type="submit" class="btn btn-primary w-100"><?= t($state === 'already_member' ? 'open_promotion' : 'invitation_join') ?></button>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</main>
</body>
</html>
