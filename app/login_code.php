<?php

use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\LoginCodeRepository;
use CampusDrive\Infrastructure\Database\MfaRepository;
use CampusDrive\Infrastructure\Security\Passkeys;

require_once 'utils/db.php';
require_once 'utils/session.php';
require_once 'utils/input.php';
require_once 'utils/sign_in.php';
require_once 'utils/passkeys.php';

/*
 * Second step of the sign-in. With an authentication app or a passkey: one of them, or a recovery code; never an
 * email, which would let whoever reads the mailbox in. Otherwise: the code sent by email. A new one can only be asked once
 * the previous one has expired (LoginCodeRepository).
 */

header('Cache-Control: no-store');

$user = pendingSignInUser();
if ($user === null) {
    unset($_SESSION['pending_sign_in']);
    header('Location: login.php');
    exit;
}
$signIn = $_SESSION['pending_sign_in'];
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$mfa = new MfaRepository();
$hasApp = $mfa->hasApp((string) $user['id']);
$passkeys = array_column($mfa->passkeys((string) $user['id']), 'credential');
$protected = $hasApp || $passkeys !== [];
$codes = new LoginCodeRepository();
$error = ($_GET['error'] ?? '') === 'not_sent' ? t('login_code_not_sent') : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        http_response_code(400);
        die(t('security_error'));
    }
    $error = '';
    $action = inputString($_POST, 'action');
    if ($action === 'cancel') {
        unset($_SESSION['pending_sign_in']);
        header('Location: login.php');
        exit;
    }
    if ($protected && $action === 'passkey') {
        if ($mfa->usePasskey((string) $user['id'], inputString($_POST, 'passkey'), takePasskeyChallenge())) {
            completeSignIn($user, $signIn['remember'], $signIn['return_path']);
        }
        (new LogRepository())->log(LogRepository::ACTION_MFA_REFUSED, false, (string) $user['id']);
        $error = t('passkey_refused');
    } elseif ($protected) {
        $method = $mfa->consume((string) $user['id'], inputString($_POST, 'code'), $locked);
        if ($method === 'recovery') {
            (new LogRepository())->log(LogRepository::ACTION_RECOVERY_CODE_USED, true, (string) $user['id']);
            sendUserEmail($user, 'mfa_changed', ['event' => 'recovery_used']);
            if ($mfa->countRecoveryCodes((string) $user['id']) === 0) {
                // Nothing left for the next sign-in: this session can create new codes (security.php).
                $_SESSION['last_recovery_code_used'] = (string) $user['id'];
                completeSignIn($user, $signIn['remember'], 'security.php');
            }
        }
        if ($method !== null) {
            completeSignIn($user, $signIn['remember'], $signIn['return_path']);
        }
        (new LogRepository())->log(LogRepository::ACTION_MFA_REFUSED, false, (string) $user['id']);
        $error = t($locked ? 'mfa_code_locked' : 'mfa_code_invalid');
    } elseif ($action === 'resend') {
        header('Location: login_code.php' . (sendLoginCode($user) === false ? '?error=not_sent' : ''));
        exit;
    } else {
        $hadCode = $codes->pending((string) $user['id']) !== null;
        if ($codes->consume((string) $user['id'], (string) preg_replace('/\s+/', '', inputString($_POST, 'code')))) {
            completeSignIn($user, $signIn['remember'], $signIn['return_path']);
        }
        (new LogRepository())->log(LogRepository::ACTION_LOGIN_CODE_REFUSED, false, (string) $user['id']);
        $error = $hadCode ? t('login_code_invalid') : '';
    }
}

$pending = $protected ? null : $codes->pending((string) $user['id']);
$minutes = $pending === null ? 0 : (int) ceil($pending['seconds'] / 60);
if ($pending !== null && $pending['blocked']) {
    $error = t('login_code_blocked', ['minutes' => $minutes]);
}
$csrf = htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="<?= locale() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('login_code_title') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
    <?= displayStylesheet() ?>
</head>
<body class="bg-light d-flex align-items-center vh-100">
<main class="container">
    <div class="row justify-content-center">
        <div class="col-md-5">
            <div class="card shadow-sm">
                <div class="card-header bg-primary text-white text-center">
                    <img src="assets/img/campusdrivewhite.webp" alt="CampusDrive" class="img-fluid" style="max-height: 150px;">
                    <hr>
                    <h1 class="h5"><?= t('login_code_title') ?></h1>
                </div>
                <div class="card-body p-4">
                    <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
                    <?php if ($passkeys !== []): ?>
                        <form method="POST" action="login_code.php" id="passkey-form" <?= passkeyFormAttributes('get', Passkeys::fromConfig()->requestOptions(passkeyChallenge(), $passkeys)) ?>>
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                            <input type="hidden" name="action" value="passkey">
                            <input type="hidden" name="passkey">
                            <div class="passkey-error alert alert-warning" role="alert" hidden></div>
                            <button type="submit" class="btn btn-primary w-100"><?= t('passkey_use') ?></button>
                        </form>
                        <hr>
                    <?php endif; ?>
                    <?php if ($protected): ?>
                        <?php if ($hasApp): ?><p><?= t('mfa_sign_in_help') ?></p><?php endif; ?>
                        <form method="POST" action="login_code.php" id="code-form">
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                            <input type="hidden" name="action" value="verify">
                            <div class="mb-3">
                                <label for="code" class="form-label"><?= t($hasApp ? 'mfa_code_or_recovery' : 'mfa_recovery_code') ?></label>
                                <input type="text" class="form-control form-control-lg text-center" id="code" name="code" autocomplete="one-time-code" maxlength="30" required <?= $passkeys === [] ? 'autofocus' : '' ?>>
                            </div>
                            <button type="submit" class="btn <?= $passkeys === [] ? 'btn-primary' : 'btn-outline-primary' ?> w-100"><?= t('sign_in') ?></button>
                        </form>
                        <?php if ($hasApp): ?><p class="small text-muted mt-3 mb-0"><?= t('mfa_lost_help') ?></p><?php endif; ?>
                    <?php elseif ($pending !== null && !$pending['blocked']): ?>
                        <p><?= t('login_code_help', ['email' => htmlspecialchars(maskedEmail((string) $user['email']), ENT_QUOTES, 'UTF-8'), 'minutes' => $minutes]) ?></p>
                        <form method="POST" action="login_code.php" id="code-form">
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                            <input type="hidden" name="action" value="verify">
                            <div class="mb-3">
                                <label for="code" class="form-label"><?= t('login_code') ?></label>
                                <input type="text" class="form-control form-control-lg text-center" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required autofocus>
                            </div>
                            <button type="submit" class="btn btn-primary w-100"><?= t('sign_in') ?></button>
                        </form>
                        <p class="small text-muted mt-3 mb-0"><?= t('login_code_resend_later') ?></p>
                    <?php elseif ($pending === null): ?>
                        <?php if (!$error): ?><p><?= t('login_code_expired') ?></p><?php endif; ?>
                        <form method="POST" action="login_code.php">
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                            <button type="submit" name="action" value="resend" class="btn btn-primary w-100"><?= t('login_code_resend') ?></button>
                        </form>
                    <?php endif; ?>
                    <form method="POST" action="login_code.php" class="mt-3 text-center">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <button type="submit" name="action" value="cancel" class="btn btn-link"><?= t('login_code_cancel') ?></button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>
<?php if ($pending !== null): ?>
<script>
    // Once the code has expired, the page offers another one.
    setTimeout(() => location.replace('login_code.php'), <?= ($pending['seconds'] + 1) * 1000 ?>);
</script>
<?php endif; ?>
<?php if ($passkeys !== []): ?><script src="assets/js/passkeys.js"></script><?php endif; ?>
</body>
</html>
