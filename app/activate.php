<?php

use CampusDrive\Infrastructure\Database\RateLimitRepository;
use CampusDrive\Infrastructure\Database\UserRepository;

require_once 'utils/db.php';
require_once 'utils/session.php';
require_once 'utils/i18n.php';

/*
 * Activation page: the link of the activation email leads here. Opening it changes nothing (mail filters
 * visit links on their own). The account is activated with the password chosen at registration, so that the
 * owner of an address cannot activate by mistake an account someone else created with it.
 */

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$users = new UserRepository();
$token = $_POST['token'] ?? $_GET['token'] ?? '';
if (!is_string($token) || preg_match('/^[0-9a-f]{32}$/D', $token) !== 1 || !$users->isActivationPending($token)) {
    header('Location: login.php?activated=0');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        http_response_code(400);
        die(t('security_error'));
    }
    $password = $_POST['password'] ?? '';
    if ((new RateLimitRepository())->hit('activation', $token, RateLimitRepository::LOGIN_WINDOW) > RateLimitRepository::ACTIVATION_MAX) {
        $error = t('activation_locked');
    } elseif (is_string($password) && $users->activateUser($token, $password)) {
        header('Location: login.php?activated=1');
        exit;
    } else {
        $error = t('activation_wrong_password');
    }
}
function activationEscape(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="<?= activationEscape(locale()) ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('activate_account') ?> - CampusDrive</title>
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
                    <h1 class="h5"><?= t('activate_account') ?></h1>
                </div>
                <div class="card-body p-4">
                    <?php if ($error): ?><div class="alert alert-danger"><?= activationEscape($error) ?></div><?php endif; ?>
                    <p><?= t('activation_help') ?></p>
                    <form method="POST" action="activate.php">
                        <input type="hidden" name="csrf_token" value="<?= activationEscape($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="token" value="<?= activationEscape($token) ?>">
                        <div class="mb-3">
                            <label for="password" class="form-label"><?= t('password') ?></label>
                            <input type="password" class="form-control" id="password" name="password" autocomplete="current-password" required>
                        </div>
                        <button type="submit" class="btn btn-primary w-100"><?= t('activate_account') ?></button>
                    </form>
                    <p class="small text-muted mt-3 mb-0"><?= t('activation_not_you') ?></p>
                    <div class="mt-3 text-center">
                        <a href="forgot_password.php"><?= t('forgot_password') ?></a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>
</body>
</html>
