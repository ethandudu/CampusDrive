<?php

use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\MfaRepository;
use CampusDrive\Infrastructure\Database\RememberTokenRepository;
use CampusDrive\Infrastructure\Database\UserRepository;

require_once 'utils/db.php';
require_once 'utils/session.php';
require_once 'utils/i18n.php';
require_once 'utils/input.php';
require_once 'utils/mail.php';
require_once 'utils/qr_code.php';
require_once 'utils/emailTemplates/mfa_changed.php';

/*
 * The second factor of the signed-in account: authentication app and recovery codes. Every change takes the
 * password, and a code too once the app is on: a session left open is not enough.
 */

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
header('Cache-Control: no-store');

/** Seconds to scan the QR code and type the first code. */
const APP_SETUP_LIFETIME = 900;

$users = new UserRepository();
$mfa = new MfaRepository();
$userId = (string) $_SESSION['user_id'];
$user = $users->getUserDetails($userId);
$email = html_entity_decode((string) $user['email'], ENT_QUOTES, 'UTF-8');
$success = ($_GET['success'] ?? '') === 'disabled' ? t('mfa_app_disabled') : '';
$error = '';
$recoveryCodes = null;

$notify = static function (string $action, string $event) use ($userId, $email): void {
    (new LogRepository())->log($action, true, $userId);
    $message = mfaChangedEmailTemplate($event);
    (new Mailer())->sendMail($email, $message['subject'], $message['body']);
};
$passwordIsRight = static function () use ($users, $userId): bool {
    if ($users->verifyPassword($userId, inputString($_POST, 'current_password'))) {
        clearFailedReauthentications();
        return true;
    }
    recordFailedReauthentication();
    return false;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        http_response_code(400);
        die(t('security_error'));
    }
    $action = inputString($_POST, 'action');
    $enabled = $mfa->hasApp($userId);

    if ($action === 'cancel_app') {
        unset($_SESSION['app_setup']);
    } elseif ($action === 'start_app' && !$enabled) {
        if ($passwordIsRight()) {
            $_SESSION['app_setup'] = ['secret' => MfaRepository::newSecret(), 'time' => time()];
        } else {
            $error = t('current_password_incorrect');
        }
    } elseif ($action === 'confirm_app' && !$enabled) {
        $setup = $_SESSION['app_setup'] ?? null;
        if ($setup === null || time() - $setup['time'] > APP_SETUP_LIFETIME) {
            $error = t('mfa_setup_expired');
        } else {
            $recoveryCodes = $mfa->enableApp($userId, $setup['secret'], (string) preg_replace('/\s+/', '', inputString($_POST, 'code')));
            if ($recoveryCodes === null) {
                $error = t('mfa_code_invalid');
            } else {
                unset($_SESSION['app_setup']);
                // The other devices were remembered without the app.
                (new RememberTokenRepository())->keepOnly($user, rememberToken() ?? '');
                $notify(LogRepository::ACTION_MFA_ENABLED, 'enabled');
                $success = t('mfa_app_enabled');
            }
        }
    } elseif (in_array($action, ['disable_app', 'renew_codes'], true) && $enabled) {
        if (!$passwordIsRight()) {
            $error = t('current_password_incorrect');
        } elseif ($mfa->consume($userId, inputString($_POST, 'code'), $locked) === null) {
            $error = t($locked ? 'mfa_code_locked' : 'mfa_code_invalid');
        } elseif ($action === 'disable_app') {
            $mfa->disableApp($userId);
            $notify(LogRepository::ACTION_MFA_DISABLED, 'disabled');
            header('Location: security.php?success=disabled');
            exit;
        } else {
            $recoveryCodes = $mfa->renewRecoveryCodes($userId);
            $notify(LogRepository::ACTION_RECOVERY_CODES_RENEWED, 'recovery_renewed');
            $success = t('mfa_codes_renewed');
        }
    }
}

$enabled = $mfa->hasApp($userId);
$setup = $_SESSION['app_setup'] ?? null;
if ($enabled || ($setup !== null && time() - $setup['time'] > APP_SETUP_LIFETIME)) {
    unset($_SESSION['app_setup']);
    $setup = null;
}
$codesLeft = $enabled ? $mfa->countRecoveryCodes($userId) : 0;
function securityEscape(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="<?= securityEscape(locale()) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('security') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
</head>
<body class="bg-light">
<?php $headerPage = 'settings'; require 'utils/app_header.php'; ?>
<main class="container">
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h3><?= t('security') ?></h3>
                <a class="btn btn-outline-secondary" href="settings.php"><?= t('back') ?></a>
            </div>
            <?php if ($error): ?><div class="alert alert-danger"><?= securityEscape($error) ?></div><?php endif; ?>
            <?php if ($success): ?><div class="alert alert-success"><?= securityEscape($success) ?></div><?php endif; ?>

            <?php if ($recoveryCodes !== null): ?>
                <section class="card border-warning shadow-sm mb-4" id="recovery-codes">
                    <div class="card-header fw-bold"><?= t('mfa_recovery_codes') ?></div>
                    <div class="card-body">
                        <p><?= t('mfa_recovery_codes_help') ?></p>
                        <pre class="bg-light border rounded p-3 fs-6 text-center" id="recovery-codes-list"><?= implode("\n", $recoveryCodes) ?></pre>
                        <button type="button" class="btn btn-outline-secondary" onclick="downloadCodes()"><?= t('mfa_download_codes') ?></button>
                        <a class="btn btn-primary" href="security.php"><?= t('mfa_codes_saved') ?></a>
                    </div>
                </section>
                <script>
                    function downloadCodes() {
                        const link = document.createElement('a');
                        link.href = URL.createObjectURL(new Blob(['CampusDrive\n\n' + document.getElementById('recovery-codes-list').textContent + '\n'], {type: 'text/plain'}));
                        link.download = 'campusdrive-codes.txt';
                        link.click();
                        URL.revokeObjectURL(link.href);
                    }
                </script>
            <?php endif; ?>

            <section class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold">
                    <?= t('mfa_app') ?>
                    <span class="badge <?= $enabled ? 'bg-success' : 'bg-secondary' ?> ms-2"><?= t($enabled ? 'mfa_on' : 'mfa_off') ?></span>
                </div>
                <div class="card-body">
                    <?php if ($setup !== null): ?>
                        <ol>
                            <li><?= t('mfa_step_install') ?></li>
                            <li><?= t('mfa_step_scan') ?></li>
                            <li><?= t('mfa_step_code') ?></li>
                        </ol>
                        <div class="text-center mb-3">
                            <img src="<?= securityEscape(qrCodeDataUri(MfaRepository::provisioningUri($setup['secret'], $email))) ?>" alt="<?= t('mfa_qr_code') ?>" width="240" height="240">
                            <div class="small text-muted"><?= t('mfa_manual_key') ?><br><code id="app-secret"><?= securityEscape(implode(' ', str_split($setup['secret'], 4))) ?></code></div>
                        </div>
                        <form method="POST" action="security.php">
                            <input type="hidden" name="csrf_token" value="<?= securityEscape($_SESSION['csrf_token']) ?>">
                            <label for="code" class="form-label"><?= t('login_code') ?></label>
                            <input type="text" class="form-control mb-3" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required autofocus>
                            <button type="submit" name="action" value="confirm_app" class="btn btn-primary"><?= t('mfa_enable') ?></button>
                            <button type="submit" name="action" value="cancel_app" class="btn btn-outline-secondary" formnovalidate><?= t('cancel') ?></button>
                        </form>
                    <?php elseif (!$enabled): ?>
                        <p><?= t('mfa_app_help') ?></p>
                        <form method="POST" action="security.php">
                            <input type="hidden" name="csrf_token" value="<?= securityEscape($_SESSION['csrf_token']) ?>">
                            <label for="current_password" class="form-label"><?= t('current_password') ?></label>
                            <input type="password" class="form-control mb-3" id="current_password" name="current_password" autocomplete="current-password" required>
                            <button type="submit" name="action" value="start_app" class="btn btn-primary"><?= t('mfa_configure') ?></button>
                        </form>
                    <?php else: ?>
                        <p><?= t('mfa_app_enabled_help') ?></p>
                        <p class="<?= $codesLeft < 3 ? 'text-danger fw-bold' : '' ?>" id="codes-left"><?= t('mfa_codes_left', ['count' => $codesLeft]) ?></p>
                        <form method="POST" action="security.php">
                            <input type="hidden" name="csrf_token" value="<?= securityEscape($_SESSION['csrf_token']) ?>">
                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label for="current_password" class="form-label"><?= t('current_password') ?></label>
                                    <input type="password" class="form-control" id="current_password" name="current_password" autocomplete="current-password" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="code" class="form-label"><?= t('mfa_code_or_recovery') ?></label>
                                    <input type="text" class="form-control" id="code" name="code" autocomplete="one-time-code" maxlength="30" required>
                                </div>
                            </div>
                            <button type="submit" name="action" value="renew_codes" class="btn btn-outline-primary"><?= t('mfa_renew_codes') ?></button>
                            <button type="submit" name="action" value="disable_app" class="btn btn-outline-danger" onclick="return confirm(<?= securityEscape((string) json_encode(t('mfa_disable_confirmation'))) ?>);"><?= t('mfa_disable') ?></button>
                        </form>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    </div>
</main>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
</body>
</html>
