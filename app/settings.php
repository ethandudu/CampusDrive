<?php
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;
use CampusDrive\Infrastructure\Security\PasswordPolicy;

require_once 'utils/db.php';

$userRepository = new UserRepository();
$promotionRepository = new PromotionRepository();
require_once 'utils/session.php';
require_once 'utils/i18n.php';
require_once 'utils/mail.php';
require_once 'utils/emailTemplates/password_changed.php';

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
    if ($_GET['success'] === 'promo_created') {
        $success = t('promotion_request_success');
    } elseif ($_GET['success'] === 'language_updated') {
        $success = t('language_updated');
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
    $language = $_POST['language'] ?? '';
    if (!array_key_exists($language, SUPPORTED_LOCALES)) {
        $error = t('invalid_language');
    } else {
        $userRepository->updateUserLanguage((string) $user['id'], $language);
        $_SESSION['locale'] = $language;
        header('Location: settings.php?success=language_updated');
        exit;
    }
}

// Handle account deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_account') {
    $current_password = $_POST['current_password'] ?? '';

    if (!is_string($current_password) || !$userRepository->verifyPassword((string) $user['id'], $current_password)) {
        recordFailedReauthentication();
        $error = t('current_password_incorrect');
    } elseif ($userRepository->deleteUser((string) $user['id'])) {
        destroySession();
        header('Location: index.php');
        exit;
    } else {
        $error = t('account_deletion_error');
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
        startAuthenticatedSession($userRepository->getSessionState((string) $_SESSION['user_id']));

        $passwordChangedEmail = passwordChangedEmailTemplate();
        (new Mailer())->sendMail($user['email'], $passwordChangedEmail['subject'], $passwordChangedEmail['body']);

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
        startAuthenticatedSession($userRepository->getSessionState((string) $_SESSION['user_id']));
        $success = t('sessions_revoked');
    }
}

// Handle promotion request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'request_promo') {
    if ($user['promotion_id']) {
        $error = t('promotion_already_assigned');
    } else {
        $promo_name = trim($_POST['promo_name']);
        try {
            $new_promo_id = $promotionRepository->createPromotion($promo_name);
            $promotionRepository->attachUserToPromotion($user['id'], $new_promo_id);

            $_SESSION['promotion_id'] = $new_promo_id;
            $success = t('promotion_request_success');
            header("Location: settings.php?success=promo_created");
            exit;
        } catch (\InvalidArgumentException $e) {
            $error = $e->getMessage() === 'promotion_university_unknown'
                ? t('promotion_university_unknown')
                : t('promotion_request_error');
        } catch (\Exception $e) {
            $error = t('promotion_request_error');
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?= locale() ?>">
<head>
    <meta charset="UTF-8">
    <title><?= t('settings') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
</head>
<body class="bg-light">
<nav class="navbar navbar-dark bg-secondary mb-4 shadow">
    <div class="container">
        <span class="navbar-brand mb-0 h1"><?= t('settings') ?></span>
        <img src="assets/img/campusdrivewhite.webp" alt="Logo" class="img-fluid" style="max-height: 50px;">
        <div>
            <a href="student.php" class="btn btn-outline-light btn-sm me-2"><?= t('home') ?></a>
            <?php if ($user['role'] === 'ambassador'): ?>
                <a href="ambassador.php" class="btn btn-outline-light btn-sm me-2"><?= t('ambassador_area') ?></a>
            <?php endif; ?>
            <a href="settings.php" class="btn btn-light btn-sm me-2"><?= t('settings') ?></a>
            <form method="POST" action="logout.php" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <button type="submit" class="btn btn-outline-danger btn-sm"><?= t('logout') ?></button>
            </form>
        </div>
    </div>
</nav>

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
                    <p><?= t('current_role') ?> : <span class="badge bg-primary text-uppercase"><?= t($user['role']) ?></span></p>

                    <?php if ($user['promotion_id']): ?>
                        <p><?= t('promotion_area') ?> : <b><?= htmlspecialchars($user['promo_name']) ?></b></p>
                        <p><?= t('area_status') ?> :
                            <?php if ($user['promo_status'] === 'active'): ?>
                                <span class="badge bg-success"><?= t('active') ?></span>
                            <?php else: ?>
                                <span class="badge bg-warning text-dark"><?= t('pending_approval') ?></span>
                            <?php endif; ?>
                        </p>
                    <?php else: ?>
                        <p class="text-muted"><?= t('no_promotion') ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Create promotion -->
            <?php if (!$user['promotion_id']): ?>
                <div class="card shadow-sm border-primary mb-4">
                    <div class="card-header bg-primary text-white fw-bold">
                        <?= t('request_promotion') ?>
                    </div>
                    <div class="card-body">
                        <?php if ($error): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>
                        <p><?= t('request_promotion_help') ?></p>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            <input type="hidden" name="action" value="request_promo">
                            <div class="mb-3">
                                <label class="form-label"><?= t('promotion_name') ?></label>
                                <input type="text" class="form-control" name="promo_name" placeholder="<?= t('promotion_placeholder') ?>" required>
                            </div>
                            <button type="submit" class="btn btn-primary"><?= t('submit_request') ?></button>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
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
</body>
</html>
