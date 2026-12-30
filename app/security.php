<?php

use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\MfaRepository;
use CampusDrive\Infrastructure\Database\RememberTokenRepository;
use CampusDrive\Infrastructure\Database\UserRepository;
use CampusDrive\Infrastructure\Security\Passkeys;

require_once 'utils/db.php';
require_once 'utils/session.php';
require_once 'utils/access.php';
require_once 'utils/i18n.php';
require_once 'utils/input.php';
require_once 'utils/emails.php';
require_once 'utils/passkeys.php';
require_once 'utils/qr_code.php';

/*
 * The second factor of the signed-in account: authentication app, passkeys and recovery codes. Every change takes
 * the password, and also a code or a passkey once the account has one: a session left open is not enough.
 *
 * Exception: the session that used the last recovery code can create new ones with the password alone. Without it, someone
 * who lost their app could no longer change anything, nor sign in again.
 *
 * Administrators and ambassadors must have an app or a passkey (requireSecondFactor()), and cannot remove their last one.
 */

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
header('Cache-Control: no-store');

/** Seconds to scan the QR code and type the first code, or to create the passkey. */
const MFA_SETUP_LIFETIME = 900;

$users = new UserRepository();
$mfa = new MfaRepository();
$userId = (string) $_SESSION['user_id'];
$user = $users->getUserDetails($userId);
$email = html_entity_decode((string) $user['email'], ENT_QUOTES, 'UTF-8');
$required = $mfa->isRequired($userId, (string) $_SESSION['role']);
$success = match ($_GET['success'] ?? '') {
    'disabled' => t('mfa_app_disabled'),
    'passkey_deleted' => t('passkey_deleted'),
    default => '',
};
$error = '';
$recoveryCodes = null;

$notify = static function (string $action, string $event) use ($userId, $user): void {
    (new LogRepository())->log($action, true, $userId);
    sendUserEmail($user, 'mfa_changed', ['event' => $event]);
};
/** Whether this session used the last recovery code, and no code was created since. */
$usedLastCode = static fn(): bool => ($_SESSION['last_recovery_code_used'] ?? null) === $userId
    && $mfa->isProtected($userId) && $mfa->countRecoveryCodes($userId) === 0;
/** Checks the password, and the code or passkey of an account that has one. Returns the error to show, or ''. */
$refusal = static function (bool $passwordOnly = false) use ($users, $mfa, $userId): string {
    if (!$users->verifyPassword($userId, inputString($_POST, 'current_password'))) {
        recordFailedReauthentication();
        return t('current_password_incorrect');
    }
    clearFailedReauthentications();
    if ($passwordOnly || !$mfa->isProtected($userId)) {
        return '';
    }
    if (inputString($_POST, 'passkey') !== '') {
        return $mfa->usePasskey($userId, inputString($_POST, 'passkey'), takePasskeyChallenge()) ? '' : t('passkey_refused');
    }
    $method = $mfa->consume($userId, inputString($_POST, 'code'), $locked);
    if ($method === 'recovery' && $mfa->countRecoveryCodes($userId) === 0) {
        $_SESSION['last_recovery_code_used'] = $userId;
    }
    return $method !== null ? '' : t($locked ? 'mfa_code_locked' : 'mfa_code_invalid');
};
$setupOf = static function (string $type): ?array {
    $setup = $_SESSION['mfa_setup'] ?? null;
    return is_array($setup) && $setup['type'] === $type && time() - $setup['time'] <= MFA_SETUP_LIFETIME ? $setup : null;
};
$passkeysOf = static fn(): array => array_column($mfa->passkeys($userId), 'credential');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        http_response_code(400);
        die(t('security_error'));
    }
    // "delete_passkey:<id>": the button says which one.
    [$action, $passkeyId] = explode(':', inputString($_POST, 'action'), 2) + [1 => ''];
    $hasApp = $mfa->hasApp($userId);
    $wasProtected = $mfa->isProtected($userId);
    $isLastMethod = $required && (int) $hasApp + count($passkeysOf()) === 1;

    if ($action === 'cancel_setup') {
        unset($_SESSION['mfa_setup']);
    } elseif ($action === 'start_app') {
        if (($error = $refusal()) === '') {
            $_SESSION['mfa_setup'] = ['type' => 'app', 'secret' => MfaRepository::newSecret(), 'time' => time()];
        }
    } elseif ($action === 'confirm_app') {
        $setup = $setupOf('app');
        if ($setup === null) {
            $error = t('mfa_setup_expired');
        } else {
            $recoveryCodes = $mfa->enableApp($userId, $setup['secret'], (string) preg_replace('/\s+/', '', inputString($_POST, 'code')));
            if ($recoveryCodes === null) {
                $error = t('mfa_code_invalid');
            } else {
                // With an app already on, the new one takes its place: until this code, the old one kept working.
                $notify($hasApp ? LogRepository::ACTION_MFA_REPLACED : LogRepository::ACTION_MFA_ENABLED, $hasApp ? 'replaced' : 'enabled');
                $success = t($hasApp ? 'mfa_app_replaced' : 'mfa_app_enabled');
            }
        }
    } elseif ($action === 'start_passkey') {
        if (count($passkeysOf()) >= MfaRepository::MAX_PASSKEYS) {
            $error = t('passkey_limit');
        } elseif (($error = $refusal()) === '') {
            $name = mb_substr(trim(inputString($_POST, 'passkey_name')), 0, 50);
            $_SESSION['mfa_setup'] = [
                'type' => 'passkey', 'name' => $name !== '' ? $name : t('passkey'), 'challenge' => random_bytes(32), 'time' => time(),
            ];
        }
    } elseif ($action === 'confirm_passkey') {
        $setup = $setupOf('passkey');
        if ($setup === null) {
            $error = t('mfa_setup_expired');
        } else {
            $passkey = Passkeys::fromConfig()->register(inputString($_POST, 'passkey'), $setup['challenge'], $userId, $email, $passkeysOf());
            if ($passkey === null) {
                $_SESSION['mfa_setup']['challenge'] = random_bytes(32); // each one is used once
                $error = t('passkey_refused');
            } else {
                $recoveryCodes = $mfa->addPasskey($userId, $passkey, $setup['name']);
                $notify(LogRepository::ACTION_PASSKEY_ADDED, 'passkey_added');
                $success = t('passkey_added');
            }
        }
    } elseif ($action === 'disable_app' && $hasApp) {
        if ($isLastMethod) {
            $error = t('mfa_last_method');
        } elseif (($error = $refusal()) === '') {
            $mfa->disableApp($userId);
            $notify(LogRepository::ACTION_MFA_DISABLED, 'disabled');
            header('Location: security.php?success=disabled');
            exit;
        }
    } elseif ($action === 'delete_passkey' && in_array($passkeyId, array_column($mfa->passkeys($userId), 'id'), true)) {
        if ($isLastMethod) {
            $error = t('mfa_last_method');
        } elseif (($error = $refusal()) === '') {
            $mfa->deletePasskey($userId, $passkeyId);
            $notify(LogRepository::ACTION_PASSKEY_DELETED, 'passkey_deleted');
            header('Location: security.php?success=passkey_deleted');
            exit;
        }
    } elseif ($action === 'renew_codes' && $wasProtected) {
        if (($error = $refusal($usedLastCode())) === '') {
            $recoveryCodes = $mfa->renewRecoveryCodes($userId);
            $notify(LogRepository::ACTION_RECOVERY_CODES_RENEWED, 'recovery_renewed');
            $success = t('mfa_codes_renewed');
        }
    }

    if ($recoveryCodes !== null) {
        unset($_SESSION['mfa_setup'], $_SESSION['last_recovery_code_used']);
        if (!$wasProtected) {
            // The other devices were remembered without the app or passkey.
            (new RememberTokenRepository())->keepOnly($user, rememberToken() ?? '');
        }
    }
}

$hasApp = $mfa->hasApp($userId);
$passkeys = $mfa->passkeys($userId);
$protected = $hasApp || $passkeys !== [];
$isLastMethod = $required && (int) $hasApp + count($passkeys) === 1;
$mustSetUp = $required && !$protected;
$appSetup = $setupOf('app');
$passkeySetup = $setupOf('passkey');
if ($appSetup === null && $passkeySetup === null) {
    unset($_SESSION['mfa_setup']);
}
$codesLeft = $protected ? $mfa->countRecoveryCodes($userId) : 0;
$mustRenewCodes = $usedLastCode();
$confirm = static fn(string $key): string => 'onclick="return confirm(' . securityEscape((string) json_encode(t($key))) . ');"';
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
    <?= displayStylesheet() ?>
</head>
<body class="bg-light">
<?php $headerPage = 'settings'; require 'utils/app_header.php'; ?>
<main class="container">
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h3><?= t('security') ?></h3>
                <?php if (!$mustSetUp): ?><a class="btn btn-outline-secondary" href="settings.php"><?= t('back') ?></a><?php endif; ?>
            </div>
            <?php if ($mustSetUp): ?><div class="alert alert-warning" id="mfa-required"><?= t('mfa_required') ?></div><?php endif; ?>
            <?php if ($mustRenewCodes): ?><div class="alert alert-warning" id="last-code-used"><?= t('mfa_last_code_used') ?></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger"><?= securityEscape($error) ?></div><?php endif; ?>
            <?php if ($success): ?><div class="alert alert-success"><?= securityEscape($success) ?></div><?php endif; ?>

            <?php if ($recoveryCodes): ?>
                <section class="card border-warning shadow-sm mb-4" id="recovery-codes">
                    <div class="card-header fw-bold"><?= t('mfa_recovery_codes') ?></div>
                    <div class="card-body">
                        <p><?= t('mfa_recovery_codes_help') ?></p>
                        <pre class="bg-light border rounded p-3 fs-6 text-center" id="recovery-codes-list"><?= implode("\n", $recoveryCodes) ?></pre>
                        <button type="button" class="btn btn-outline-secondary" onclick="downloadCodes()"><?= t('mfa_download_codes') ?></button>
                        <a class="btn btn-primary" href="<?= $required && !$wasProtected ? securityEscape(userHomePage($userId, (string) $_SESSION['role'])) : 'security.php' ?>"><?= t('mfa_codes_saved') ?></a>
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

            <?php if ($appSetup !== null): ?>
                <section class="card shadow-sm mb-4">
                    <div class="card-header bg-white fw-bold"><?= t('mfa_app') ?></div>
                    <div class="card-body">
                        <?php if ($hasApp): ?><p><?= t('mfa_replace_help') ?></p><?php endif; ?>
                        <ol>
                            <li><?= t('mfa_step_install') ?></li>
                            <li><?= t('mfa_step_scan') ?></li>
                            <li><?= t('mfa_step_code') ?></li>
                        </ol>
                        <div class="text-center mb-3">
                            <img src="<?= securityEscape(qrCodeDataUri(MfaRepository::provisioningUri($appSetup['secret'], $email))) ?>" alt="<?= t('mfa_qr_code') ?>" width="240" height="240">
                            <div class="small text-muted"><?= t('mfa_manual_key') ?><br><code id="app-secret"><?= securityEscape(implode(' ', str_split($appSetup['secret'], 4))) ?></code></div>
                        </div>
                        <form method="POST" action="security.php">
                            <input type="hidden" name="csrf_token" value="<?= securityEscape($_SESSION['csrf_token']) ?>">
                            <label for="code" class="form-label"><?= t('login_code') ?></label>
                            <input type="text" class="form-control mb-3" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required autofocus>
                            <button type="submit" name="action" value="confirm_app" class="btn btn-primary"><?= t($hasApp ? 'mfa_replace' : 'mfa_enable') ?></button>
                            <button type="submit" name="action" value="cancel_setup" class="btn btn-outline-secondary" formnovalidate><?= t('cancel') ?></button>
                        </form>
                    </div>
                </section>
            <?php elseif ($passkeySetup !== null): ?>
                <section class="card shadow-sm mb-4">
                    <div class="card-header bg-white fw-bold"><?= t('passkey_add') ?></div>
                    <div class="card-body">
                        <p><?= t('passkey_create_help', ['name' => securityEscape($passkeySetup['name'])]) ?></p>
                        <form method="POST" action="security.php" <?= passkeyFormAttributes('create', Passkeys::fromConfig()->creationOptions($passkeySetup['challenge'], $userId, $email, array_column($passkeys, 'credential'))) ?>>
                            <input type="hidden" name="csrf_token" value="<?= securityEscape($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="passkey">
                            <div class="passkey-error alert alert-warning" role="alert" hidden></div>
                            <button type="submit" name="action" value="confirm_passkey" class="btn btn-primary"><?= t('passkey_create') ?></button>
                            <button type="submit" name="action" value="cancel_setup" class="btn btn-outline-secondary" formnovalidate><?= t('cancel') ?></button>
                        </form>
                    </div>
                </section>
            <?php else: ?>
                <form method="POST" action="security.php" id="mfa-form" <?= $passkeys !== [] ? passkeyFormAttributes('get', Passkeys::fromConfig()->requestOptions(passkeyChallenge(), array_column($passkeys, 'credential'))) : '' ?>>
                    <?php // The Enter key presses the first button: this one does nothing, whereas the next ones change the account. ?>
                    <button type="submit" disabled hidden></button>
                    <input type="hidden" name="csrf_token" value="<?= securityEscape($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="passkey">
                    <section class="card shadow-sm mb-4">
                        <div class="card-header bg-white fw-bold"><?= t('mfa_identity') ?></div>
                        <div class="card-body row g-3">
                            <div class="col-md-6">
                                <label for="current_password" class="form-label"><?= t('current_password') ?></label>
                                <input type="password" class="form-control" id="current_password" name="current_password" autocomplete="current-password" required>
                            </div>
                            <?php if ($protected): ?>
                                <div class="col-md-6">
                                    <label for="code" class="form-label"><?= t($hasApp ? 'mfa_code_or_recovery' : 'mfa_recovery_code') ?></label>
                                    <input type="text" class="form-control" id="code" name="code" autocomplete="one-time-code" maxlength="30" <?= $passkeys === [] && !$mustRenewCodes ? 'required' : '' ?>>
                                    <?php if ($passkeys !== []): ?><div class="form-text"><?= t('mfa_code_or_passkey_help') ?></div><?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <div class="col-12 passkey-error text-danger" role="alert" hidden></div>
                        </div>
                    </section>

                    <section class="card shadow-sm mb-4">
                        <div class="card-header bg-white fw-bold">
                            <?= t('mfa_app') ?>
                            <span class="badge <?= $hasApp ? 'bg-success' : 'bg-secondary' ?> ms-2"><?= t($hasApp ? 'mfa_on' : 'mfa_off') ?></span>
                        </div>
                        <div class="card-body">
                            <p><?= t($hasApp ? 'mfa_app_enabled_help' : 'mfa_app_help') ?></p>
                            <?php if ($hasApp): ?>
                                <button type="submit" name="action" value="start_app" class="btn btn-outline-primary"><?= t('mfa_replace') ?></button>
                                <button type="submit" name="action" value="disable_app" class="btn btn-outline-danger" <?= $isLastMethod ? 'disabled' : $confirm('mfa_disable_confirmation') ?>><?= t('mfa_disable') ?></button>
                                <?php if ($isLastMethod): ?><div class="form-text"><?= t('mfa_last_method') ?></div><?php endif; ?>
                            <?php else: ?>
                                <button type="submit" name="action" value="start_app" class="btn btn-primary"><?= t('mfa_configure') ?></button>
                            <?php endif; ?>
                        </div>
                    </section>

                    <section class="card shadow-sm mb-4">
                        <div class="card-header bg-white fw-bold"><?= t('passkeys') ?></div>
                        <div class="card-body">
                            <p><?= t('passkey_help') ?></p>
                            <?php if ($passkeys !== []): ?>
                                <ul class="list-group mb-3" id="passkeys">
                                    <?php foreach ($passkeys as $passkey): ?>
                                        <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                                            <span>
                                                <?= securityEscape($passkey['name']) ?>
                                                <small class="text-muted d-block"><?= t('passkey_added_on', ['date' => displayDate($passkey['created_at'], 'd/m/Y')]) ?><?= $passkey['last_used_at'] !== null ? ', ' . t('passkey_last_used', ['date' => displayDate($passkey['last_used_at'], 'd/m/Y')]) : '' ?></small>
                                            </span>
                                            <button type="submit" name="action" value="delete_passkey:<?= securityEscape($passkey['id']) ?>" class="btn btn-outline-danger btn-sm" <?= $isLastMethod ? 'disabled' : $confirm('passkey_delete_confirmation') ?>><?= t('passkey_delete') ?></button>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                                <?php if ($isLastMethod): ?><div class="form-text mb-3"><?= t('mfa_last_method') ?></div><?php endif; ?>
                            <?php endif; ?>
                            <?php if (count($passkeys) < MfaRepository::MAX_PASSKEYS): ?>
                                <label for="passkey_name" class="form-label"><?= t('passkey_name') ?></label>
                                <div class="input-group">
                                    <input type="text" class="form-control" id="passkey_name" name="passkey_name" maxlength="50" placeholder="<?= t('passkey_name_example') ?>">
                                    <button type="submit" name="action" value="start_passkey" class="btn btn-primary"><?= t('passkey_add') ?></button>
                                </div>
                            <?php endif; ?>
                        </div>
                    </section>

                    <?php if ($protected): ?>
                        <section class="card shadow-sm mb-4">
                            <div class="card-header bg-white fw-bold"><?= t('mfa_recovery_codes') ?></div>
                            <div class="card-body">
                                <p class="<?= $codesLeft < 3 ? 'text-danger fw-bold' : '' ?>" id="codes-left"><?= t('mfa_codes_left', ['count' => $codesLeft]) ?></p>
                                <button type="submit" name="action" value="renew_codes" class="btn btn-outline-primary"><?= t('mfa_renew_codes') ?></button>
                            </div>
                        </section>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </div>
    </div>
</main>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/passkeys.js"></script>
</body>
</html>
