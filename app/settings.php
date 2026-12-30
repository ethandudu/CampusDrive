<?php
use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\RememberTokenRepository;
use CampusDrive\Infrastructure\Database\UserRepository;
use CampusDrive\Infrastructure\Security\PasswordPolicy;

require_once 'utils/db.php';

$userRepository = new UserRepository();
require_once 'utils/session.php';
require_once 'utils/access.php';
require_once 'utils/i18n.php';
require_once 'utils/input.php';
require_once 'utils/mail.php';
require_once 'utils/emails.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$success = ''; $error = '';
if (isset($_GET['error'])) {
    if ($_GET['error'] === 'promotion_inactive') {
        $error = t('promotion_inactive');
    } else {
        $error = t('generic_error');
    }
} elseif (isset($_GET['success'])) {
    // Only known keys reach t(): the translations may contain trusted HTML.
    if (in_array($_GET['success'], ['language_updated', 'display_updated', 'time_zone_updated', 'promotion_left', 'ambassador_stepped_down'], true)) {
        $success = t($_GET['success']);
    }
}

// Every state-changing request must carry a valid CSRF token.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        die(t('security_error'));
    }
}

$user = $userRepository->getUserDetails($_SESSION['user_id']);

// Handle language update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_language') {
    $language = inputString($_POST, 'language');
    if (!array_key_exists($language, SUPPORTED_LOCALES)) {
        $error = t('invalid_language');
    } else {
        $userRepository->updateUserLanguage((string) $user['id'], $language);
        $_SESSION['locale'] = $language;
        header('Location: settings.php?success=language_updated');
        exit;
    }
}

// Handle display update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_display') {
    $dyslexicMode = inputString($_POST, 'dyslexic_mode') === '1';
    $userRepository->updateUserDyslexicMode((string) $user['id'], $dyslexicMode);
    $_SESSION['dyslexic_mode'] = $dyslexicMode;
    header('Location: settings.php?success=display_updated');
    exit;
}

// Handle time zone update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_time_zone') {
    $timeZone = inputString($_POST, 'time_zone');
    if (!in_array($timeZone, DateTimeZone::listIdentifiers(), true)) {
        $error = t('invalid_time_zone');
    } else {
        $userRepository->updateUserTimeZone((string) $user['id'], $timeZone);
        $_SESSION['time_zone'] = $timeZone;
        header('Location: settings.php?success=time_zone_updated');
        exit;
    }
}

// Handle account deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_account') {
    $current_password = $_POST['current_password'] ?? '';

    if (!is_string($current_password) || !$userRepository->verifyPassword((string) $user['id'], $current_password)) {
        recordFailedReauthentication();
        $error = t('current_password_incorrect');
    } else {
        try {
            if ($userRepository->deleteAccount((string) $user['id'])) {
                (new LogRepository())->log(LogRepository::ACTION_ACCOUNT_DELETED, true, null, html_entity_decode((string) $user['email'], ENT_QUOTES, 'UTF-8'));
                destroySession();
                header('Location: index.php');
                exit;
            }
            $error = t('account_deletion_error');
        } catch (InvalidArgumentException) {
            // The last ambassador of an active promotion: deleteAccount() refuses before deleting anything.
            $error = t('account_last_ambassador');
        }
    }
}

// Handle password change
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change_password') {
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (!is_string($current_password) || !is_string($new_password) || !is_string($confirm_password)) {
        $error = t('generic_error');
    } elseif ($new_password !== $confirm_password) {
        $error = t('password_mismatch');
    } elseif (($passwordViolation = PasswordPolicy::violation($new_password)) !== null) {
        $error = t($passwordViolation);
    } elseif (!$userRepository->updateUserPassword((string) $_SESSION['user_id'], $current_password, $new_password)) {
        recordFailedReauthentication();
        $error = t('current_password_incorrect');
    } else {
        // The new hash invalidates every other session of this user; keep only the current device signed in.
        $state = $userRepository->getSessionState((string) $_SESSION['user_id']);
        startAuthenticatedSession($state);
        (new RememberTokenRepository())->keepOnly($state, rememberToken() ?? '');

        (new LogRepository())->log(LogRepository::ACTION_PASSWORD_CHANGED, true, (string) $_SESSION['user_id']);
        sendUserEmail($user, 'password_changed');

        $success = t('password_change_success');
    }
}

// Sign out every other session of this account
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'revoke_other_sessions') {
    $current_password = $_POST['current_password'] ?? '';

    if (!is_string($current_password) || !$userRepository->rotatePasswordHash((string) $_SESSION['user_id'], $current_password)) {
        recordFailedReauthentication();
        $error = t('current_password_incorrect');
    } else {
        // Other sessions are bound to the previous hash; only this one is reopened with the new hash.
        $state = $userRepository->getSessionState((string) $_SESSION['user_id']);
        startAuthenticatedSession($state);
        (new RememberTokenRepository())->keepOnly($state, rememberToken() ?? '');
        (new LogRepository())->log(LogRepository::ACTION_SESSIONS_REVOKED, true, (string) $_SESSION['user_id']);
        $success = t('sessions_revoked');
    }
}

// Leave a promotion, or only its ambassador role. The last ambassador of a promotion can do neither.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? null, ['leave_promotion', 'step_down'], true)) {
    $promotionId = is_string($_POST['promotion_id'] ?? null) ? $_POST['promotion_id'] : '';
    $memberships = new MembershipRepository();
    try {
        if ($_POST['action'] === 'leave_promotion') {
            $memberships->removeMember($promotionId, (string) $user['id']);
            (new LogRepository())->logMembership(LogRepository::ACTION_MEMBERSHIP_REMOVED, (string) $user['id'], $promotionId, (string) $user['id']);
            // Without any promotion left, the hub is the user's page: join or request one there.
            header('Location: ' . ($memberships->listForUser((string) $user['id']) ? 'settings.php?success=promotion_left' : 'discover.php?success=promotion_left'));
        } else {
            if ($memberships->getRole($promotionId, (string) $user['id']) !== MembershipRepository::ROLE_AMBASSADOR) {
                throw new InvalidArgumentException('membership_missing');
            }
            $memberships->setRole($promotionId, (string) $user['id'], MembershipRepository::ROLE_MEMBER);
            (new LogRepository())->logMembership(LogRepository::ACTION_MEMBERSHIP_ROLE_CHANGED, (string) $user['id'], $promotionId, (string) $user['id'], MembershipRepository::ROLE_MEMBER);
            header('Location: settings.php?success=ambassador_stepped_down');
        }
        exit;
    } catch (InvalidArgumentException $e) {
        $error = t($e->getMessage() === 'last_ambassador' ? 'leave_last_ambassador' : 'generic_error');
    }
}

$myPromotions = (new MembershipRepository())->listForUser((string) $user['id']);
$lastAmbassadorOf = (new MembershipRepository())->promotionsWhereLastAmbassador((string) $user['id']);
?>
<!DOCTYPE html>
<html lang="<?= locale() ?>">
<head>
    <meta charset="UTF-8">
    <title><?= t('settings') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
    <?= displayStylesheet() ?>
</head>
<body class="bg-light">
<?php $headerPage = 'settings'; require 'utils/app_header.php'; ?>

<div class="container">
    <div class="row justify-content-center">
        <div class="col-md-8">
            <?php if($error): ?>
                <div class="alert alert-danger"><?= $error ?></div>
            <?php endif; ?>
            <?php if($success): ?>
                <div class="alert alert-success"><?= $success ?></div>
            <?php endif; ?>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><?= t('account') ?> (<?= htmlspecialchars($user['email']) ?>)</div>
                <div class="card-body">
                    <?php if ($user['role'] === 'admin'): ?>
                        <p><?= t('current_role') ?> : <span class="badge bg-primary text-uppercase"><?= t('admin') ?></span></p>
                    <?php endif; ?>
                    <h2 class="h6 mt-3"><?= t('my_promotions') ?></h2>
                    <?php if (!$myPromotions): ?>
                        <p class="text-muted"><?= t('no_promotion') ?></p>
                    <?php else: ?>
                        <ul class="list-group mb-3" id="my-promotions">
                            <?php foreach ($myPromotions as $promotion): ?>
                                <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <span>
                                        <?= htmlspecialchars(html_entity_decode((string) $promotion['name'], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') ?>
                                        <span class="badge bg-secondary ms-2"><?= t('role_' . $promotion['role']) ?></span>
                                        <?php if ($promotion['status'] !== 'active'): ?>
                                            <span class="badge bg-warning text-dark ms-1"><?= t('pending_approval') ?></span>
                                        <?php endif; ?>
                                    </span>
                                    <span class="d-flex flex-wrap gap-2">
                                        <?php if ($promotion['status'] === 'active'): ?>
                                            <a class="btn btn-outline-primary btn-sm" href="student.php?promotion=<?= htmlspecialchars(urlencode((string) $promotion['id']), ENT_QUOTES, 'UTF-8') ?>"><?= t('open_promotion') ?></a>
                                        <?php endif; ?>
                                        <?php $isLastAmbassador = in_array((string) $promotion['id'], $lastAmbassadorOf, true); ?>
                                        <form method="POST" action="settings.php" class="d-inline-flex gap-2">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="promotion_id" value="<?= htmlspecialchars((string) $promotion['id'], ENT_QUOTES, 'UTF-8') ?>">
                                            <?php if ($promotion['role'] === MembershipRepository::ROLE_AMBASSADOR): ?>
                                                <button type="submit" name="action" value="step_down" class="btn btn-outline-secondary btn-sm" <?= $isLastAmbassador ? 'disabled' : '' ?> onclick="return confirm(<?= htmlspecialchars(json_encode(t('step_down_confirmation')), ENT_QUOTES, 'UTF-8') ?>);"><?= t('step_down') ?></button>
                                            <?php endif; ?>
                                            <button type="submit" name="action" value="leave_promotion" class="btn btn-outline-danger btn-sm" <?= $isLastAmbassador ? 'disabled' : '' ?> onclick="return confirm(<?= htmlspecialchars(json_encode(t('leave_promotion_confirmation')), ENT_QUOTES, 'UTF-8') ?>);"><?= t('leave_promotion') ?></button>
                                        </form>
                                    </span>
                                    <?php if ($isLastAmbassador): ?>
                                        <small class="text-muted w-100"><?= t('last_ambassador_help') ?></small>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <a class="btn btn-outline-secondary btn-sm" href="discover.php"><?= t('hub') ?></a>
                    <a class="btn btn-outline-secondary btn-sm" href="security.php"><?= t('security') ?></a>
                </div>
            </div>

        </div>
    </div>
    <div class="row justify-content-center">
        <div class="col-md-4">
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><?= t('settings') ?></div>
                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                        <input type="hidden" name="action" value="update_language">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <div class="mb-3">
                            <label for="language" class="form-label"><?= t('language') ?></label>
                            <select id="language" name="language" class="form-select">
                                <?php foreach (SUPPORTED_LOCALES as $code => $label): ?>
                                    <option value="<?= $code ?>" <?= locale() === $code ? 'selected' : '' ?>><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text"><?= t('language_help') ?></div>
                        </div>
                        <button type="submit" class="btn btn-primary"><?= t('save') ?></button>
                    </form>
                </div>
            </div>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><?= t('display') ?></div>
                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="action" value="update_display">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <div class="form-check form-switch mb-3">
                            <input type="checkbox" class="form-check-input" role="switch" id="dyslexic_mode" name="dyslexic_mode" value="1" aria-describedby="dyslexic_mode_help" <?= dyslexicMode() ? 'checked' : '' ?>>
                            <label for="dyslexic_mode" class="form-check-label"><?= t('dyslexic_mode') ?></label>
                            <div class="form-text" id="dyslexic_mode_help"><?= t('dyslexic_mode_help') ?></div>
                        </div>
                        <button type="submit" class="btn btn-primary"><?= t('save') ?></button>
                    </form>
                </div>
            </div>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><?= t('time_zone') ?></div>
                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="action" value="update_time_zone">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <div class="mb-3">
                            <label for="time_zone" class="form-label"><?= t('time_zone') ?></label>
                            <select id="time_zone" name="time_zone" class="form-select" aria-describedby="time_zone_help">
                                <?php foreach (DateTimeZone::listIdentifiers() as $timeZone): ?>
                                    <option value="<?= $timeZone ?>" <?= displayTimeZone() === $timeZone ? 'selected' : '' ?>><?= str_replace('_', ' ', $timeZone) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text" id="time_zone_help"><?= t('time_zone_help') ?></div>
                        </div>
                        <button type="submit" class="btn btn-primary"><?= t('save') ?></button>
                    </form>
                </div>
            </div>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><?= t('account_deletion') ?></div>
                <div class="card-body">
                    <p><?= t('account_deletion_warning') ?></p>
                    <form method="POST" action="" onsubmit="return confirm('<?= t('confirm_account_deletion') ?>');">
                        <input type="hidden" name="action" value="delete_account">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <div class="mb-3">
                            <label class="form-label"><?= t('current_password') ?></label>
                            <input type="password" class="form-control" name="current_password" autocomplete="current-password" required>
                        </div>
                        <button type="submit" class="btn btn-danger"><?= t('delete_account') ?></button>
                    </form>
                </div>
            </div>

        </div>
        <div class="col-md-4">
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><?= t('change_password') ?></div>
                <div class="card-body">
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="change_password">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <div class="mb-3">
                            <label class="form-label"><?= t('current_password') ?></label>
                            <input type="password" class="form-control" id="current_password" name="current_password" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label"><?= t('new_password') ?></label>
                            <input type="password" class="form-control" id="new_password" name="new_password" required>
                            <ul>
                                <li id="length" class="text-danger"><?= t('password_length') ?></li>
                                <li id="uppercase" class="text-danger"><?= t('password_uppercase') ?></li>
                                <li id="lowercase" class="text-danger"><?= t('password_lowercase') ?></li>
                                <li id="number" class="text-danger"><?= t('password_number') ?></li>
                                <li id="special" class="text-danger"><?= t('password_special') ?></li>
                            </ul>
                        </div>
                        <div class="mb-3">
                            <label class="form-label"><?= t('confirm_password') ?></label>
                            <input type="password" class="form-control" id="confirm_password" name="confirm_password" required disabled>
                        </div>
                        <button type="submit" class="btn btn-primary" id="change_password_btn" disabled><?= t('change_password') ?></button>
                    </form>
                </div>
            </div>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><?= t('active_sessions') ?></div>
                <div class="card-body">
                    <p><?= t('revoke_sessions_help') ?></p>
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="revoke_other_sessions">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <div class="mb-3">
                            <label class="form-label"><?= t('current_password') ?></label>
                            <input type="password" class="form-control" name="current_password" autocomplete="current-password" required>
                        </div>
                        <button type="submit" class="btn btn-outline-danger"><?= t('revoke_sessions') ?></button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
    <!--    check userpass complexity -->
    document.addEventListener('DOMContentLoaded', function() {
        const currentPasswordInput = document.getElementById('current_password');
        const newPasswordInput = document.getElementById('new_password');
        const confirmPasswordInput = document.getElementById('confirm_password');
        const submitButton = document.getElementById('change_password_btn');

        function toggleRuleState(ruleId, isValid) {
            const ruleElement = document.getElementById(ruleId);
            ruleElement.classList.toggle('text-success', isValid);
            ruleElement.classList.toggle('text-danger', !isValid);
        }

        function isNewPasswordValid(password) {
            const hasValidLength = password.length >= 8 && password.length <= 64;
            const hasUppercase = /[A-Z]/.test(password);
            const hasLowercase = /[a-z]/.test(password);
            const hasNumber = /[0-9]/.test(password);
            const hasSpecial = /[!@#$%^&*()+-]/.test(password);

            toggleRuleState('length', hasValidLength);
            toggleRuleState('uppercase', hasUppercase);
            toggleRuleState('lowercase', hasLowercase);
            toggleRuleState('number', hasNumber);
            toggleRuleState('special', hasSpecial);

            return hasValidLength && hasUppercase && hasLowercase && hasNumber && hasSpecial;
        }

        function updatePasswordFormState() {
            const currentPassword = currentPasswordInput.value;
            const newPassword = newPasswordInput.value;
            const confirmPassword = confirmPasswordInput.value;

            const newPasswordIsValid = isNewPasswordValid(newPassword);
            confirmPasswordInput.disabled = !newPasswordIsValid;

            if (!newPasswordIsValid && confirmPasswordInput.value !== '') {
                confirmPasswordInput.value = '';
            }

            const passwordsMatch = newPasswordIsValid && confirmPassword !== '' && newPassword === confirmPassword;
            const hasCurrentPassword = currentPassword.trim() !== '';

            submitButton.disabled = !(hasCurrentPassword && passwordsMatch);
        }

        currentPasswordInput.addEventListener('input', updatePasswordFormState);
        newPasswordInput.addEventListener('input', updatePasswordFormState);
        confirmPasswordInput.addEventListener('input', updatePasswordFormState);

        updatePasswordFormState();
    });
</script>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
</body>
</html>
