<?php
use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\MfaRepository;
use CampusDrive\Infrastructure\Database\RateLimitRepository;
use CampusDrive\Infrastructure\Database\UserRepository;
use CampusDrive\Infrastructure\Security\Passkeys;

require_once 'utils/db.php';

$userRepository = new UserRepository();
$logRepository = new LogRepository();
require_once 'utils/session.php';
require_once 'utils/access.php';
require_once 'utils/i18n.php';
require_once 'utils/input.php';
require_once 'utils/captcha.php';
require_once 'utils/sign_in.php';
require_once 'utils/passkeys.php';

serveCaptchaImage();

$compose = json_decode(file_get_contents(__DIR__ . '/composer.json'), true);
$appVersion = is_array($compose) ? ($compose['version'] ?? '') : '';
$message = '';
$error = '';
$email = '';
$limits = new RateLimitRepository();
$network = RateLimitRepository::network();
$captchaRequired = $limits->count('login_network', $network) >= RateLimitRepository::LOGIN_NETWORK_CAPTCHA;
// Where to go after signing in (the invitation page), kept across the form and the error redirections.
$returnPath = safeReturnPath($_GET['next'] ?? null);
$nextQuery = $returnPath === null ? '' : 'next=' . urlencode($returnPath);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (isset($_GET['registered']) && $_GET['registered'] === '1') {
    $message = t('registration_success');
}

if (isset($_GET['registered']) && $_GET['registered'] === '2') {
    $message = t('registration_waiting_confirmation');
}

if (isset($_GET['locked'])) {
    $error = t('too_many_attempts');
}

if (isset($_GET['error'])) {
    $error = t('account_not_activated');
}

if (isset($_GET['activated'])) {
    if ($_GET['activated'] === '1') {
        $message = t('account_activated');
    } else {
        $error = t('activation_failed');
    }
}

// Already signed in, possibly by "remember me" just now.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_SESSION['user_id']) && $message === '' && $error === '') {
    header('Location: ' . ($returnPath ?? userHomePage((string) $_SESSION['user_id'], (string) $_SESSION['role'])));
    exit;
}

$signInWithPasskey = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        die(t('security_error'));
    }

    if (inputString($_POST, 'action') === 'change_locale') {
        $newLocale = inputString($_POST, 'locale');
        if (array_key_exists($newLocale, SUPPORTED_LOCALES)) {
            $_SESSION['locale'] = $newLocale;
        }
        header('Location: login.php' . ($nextQuery === '' ? '' : '?' . $nextQuery));
        exit;
    }

    $signInWithPasskey = inputString($_POST, 'action') === 'passkey';
}

if ($signInWithPasskey) {
    // Neither the limits on passwords nor the captcha apply: a passkey cannot be guessed, and its owner can still
    // sign in while someone else is trying passwords on the account.
    $userId = (new MfaRepository())->signInWithPasskey(inputString($_POST, 'passkey'), takePasskeyChallenge());
    $user = $userId === null ? null : $userRepository->getUserDetails($userId);
    if ($user !== null) {
        completeSignIn($user, inputString($_POST, 'remember') === '1', $returnPath);
    }
    $logRepository->log(LogRepository::ACTION_MFA_REFUSED, false);
    $error = t('passkey_sign_in_refused');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = inputString($_POST, 'email');
    // The account rather than the address typed: several spellings can lead to the same account. An unknown
    // address is limited in the same way, so that the answer does not reveal whether it is registered.
    $account = $userRepository->findIdByEmail($email) ?? $email;
    $accountAttempts = $limits->hit('login_account', $account, RateLimitRepository::LOGIN_WINDOW);
    $networkAttempts = $limits->hit('login_network', $network, RateLimitRepository::LOGIN_WINDOW);
    $locked = $accountAttempts > RateLimitRepository::LOGIN_ACCOUNT_MAX;
    $captchaExpected = $accountAttempts > RateLimitRepository::LOGIN_ACCOUNT_CAPTCHA
        || $networkAttempts > RateLimitRepository::LOGIN_NETWORK_CAPTCHA;
    $refused = $locked || ($captchaExpected && !(new Captcha())->checkCaptcha(trim(inputString($_POST, 'captcha'))));
    $user = $refused ? null : $userRepository->loginUser($email, inputString($_POST, 'password'));
    if ($refused || $user !== null) {
        // Only wrong passwords count.
        $limits->release('login_account', $account);
        $limits->release('login_network', $network);
    }
    // Shown with the answer to the last attempt that did not need it.
    $captchaRequired = $accountAttempts >= RateLimitRepository::LOGIN_ACCOUNT_CAPTCHA
        || $networkAttempts >= RateLimitRepository::LOGIN_NETWORK_CAPTCHA;

    if ($refused) {
        $logRepository->logLogin(false, null, $email);
        $error = t($locked ? 'login_locked' : (inputString($_POST, 'captcha') === '' ? 'captcha_required' : 'captcha_invalid'));
    } elseif ($user !== null) {
        if (isset($user['error'])) {
            $logRepository->logLogin(false, null, $email);
            header('Location: login.php?error=' . urlencode($user['error']) . ($nextQuery === '' ? '' : '&' . $nextQuery));
            exit;
        }

        startPendingSignIn($user[0], inputString($_POST, 'remember') === '1', $returnPath);
    } else {
        $logRepository->logLogin(false, null, $email);
        $error = t('invalid_credentials');
    }
}
?>
<!DOCTYPE html>
<html lang="<?= locale() ?>">
<head>
    <meta charset="UTF-8">
    <title><?= t('login') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
    <?= displayStylesheet() ?>
</head>
<body class="bg-light d-flex align-items-center vh-100">
<div class="container">
    <div class="row justify-content-center">
        <div class="col-md-5">
            <div class="card shadow-sm">
                <div class="card-header bg-primary text-white text-center">
                    <img src="assets/img/campusdrivewhite.webp" alt="Logo" class="img-fluid" style="max-height: 150px;">
                    <hr>
                    <h5><?= t('login') ?></h5>
                </div>
                <div class="card-body p-4">
                    <?php if ($message): ?>
                        <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
                    <?php endif; ?>
                    <?php if ($error): ?>
                        <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
                    <?php endif; ?>
                    <form method="post" action="login.php<?= $nextQuery === '' ? '' : '?' . htmlspecialchars($nextQuery, ENT_QUOTES, 'UTF-8') ?>">
                        <div class="mb-3">
                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            <input type="hidden" name="action" value="change_locale">
                            <label for="locale" class="form-label"><?= t('language') ?></label>
                            <select class="form-select" id="locale" name="locale" onchange="this.form.submit()">
                                <?php foreach (SUPPORTED_LOCALES as $code => $name): ?>
                                    <option value="<?= htmlspecialchars($code) ?>" <?= locale() === $code ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($name) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </form>
                    <form method="POST" action="login.php<?= $nextQuery === '' ? '' : '?' . htmlspecialchars($nextQuery, ENT_QUOTES, 'UTF-8') ?>">
                        <div class="mb-3">
                            <label for="email" class="form-label"><?= t('email') ?></label>
                            <input type="email" class="form-control" id="email" name="email" value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="mb-4">
                            <label for="password" class="form-label"><?= t('password') ?></label>
                            <input type="password" class="form-control" id="password" name="password" required>
                        </div>
                        <div class="form-check mb-4">
                            <input type="checkbox" class="form-check-input" id="remember" name="remember" value="1" aria-describedby="remember-help">
                            <label for="remember" class="form-check-label"><?= t('remember_me') ?></label>
                            <div class="form-text mt-0" id="remember-help"><?= t('remember_me_help') ?></div>
                        </div>
                        <?= $captchaRequired ? captchaField('login.php') : '' ?>
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="login">
                        <button type="submit" class="btn btn-primary w-100"><?= t('sign_in') ?></button>
                        <button type="submit" class="btn btn-outline-secondary w-100 mt-2"
                                formaction="forgot_password.php" formmethod="post" formnovalidate>
                            <?= t('request_password_reset') ?>
                        </button>
                    </form>
                    <hr>
                    <form method="POST" action="login.php<?= $nextQuery === '' ? '' : '?' . htmlspecialchars($nextQuery, ENT_QUOTES, 'UTF-8') ?>" id="passkey-form"
                          <?= passkeyFormAttributes('get', Passkeys::fromConfig()->requestOptions(passkeyChallenge(), [])) ?>>
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="passkey">
                        <input type="hidden" name="passkey">
                        <input type="hidden" name="remember">
                        <div class="passkey-error alert alert-warning" role="alert" hidden></div>
                        <button type="submit" class="btn btn-outline-primary w-100"><?= t('passkey_sign_in') ?></button>
                    </form>
                    <div class="mt-3 text-center">
                        <a href="register.php" class="text-decoration-none"><?= t('create_account') ?></a>
                    </div>
                    <div class="mt-3 text-center text-muted">
                        <?php if ($appVersion !== ''): ?>
                            Version <?= htmlspecialchars((string) $appVersion, ENT_QUOTES, 'UTF-8') ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
    // The "stay signed in" box of the password form is worth for the passkey too.
    document.getElementById('passkey-form').addEventListener('submit', event => {
        event.target.elements.remember.value = document.getElementById('remember').checked ? '1' : '';
    });
</script>
<script src="assets/js/passkeys.js"></script>
</body>
</html>
