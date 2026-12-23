<?php

use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\RateLimitRepository;
use CampusDrive\Infrastructure\Database\UserRepository;

require_once 'utils/db.php';
require_once 'utils/session.php';
require_once 'utils/i18n.php';
require_once 'utils/input.php';
require_once 'utils/captcha.php';
require_once 'utils/mail.php';
require_once 'utils/emailTemplates/password_reset.php';

serveCaptchaImage();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = isset($_GET['sent']) ? t('password_reset_email_sent') : '';
$error = '';
$email = '';
$limits = new RateLimitRepository();
$network = RateLimitRepository::network();
$captchaRequired = $limits->count('reset_network', $network) >= RateLimitRepository::RESET_NETWORK_CAPTCHA;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (
        !isset($_POST['csrf_token'])
        || !is_string($_POST['csrf_token'])
        || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        http_response_code(400);
        die(t('security_error'));
    }

    $email = inputString($_POST, 'email');
    $valid = filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    if ($valid && $limits->hit('reset_network', $network, RateLimitRepository::EMAIL_WINDOW) > RateLimitRepository::RESET_NETWORK_CAPTCHA
        && !(new Captcha())->checkCaptcha(trim(inputString($_POST, 'captcha')))) {
        $limits->release('reset_network', $network);
        $captchaRequired = true;
        $error = t(inputString($_POST, 'captcha') === '' ? 'captcha_required' : 'captcha_invalid');
    } elseif ($valid) {
        $users = new UserRepository();
        $token = bin2hex(random_bytes(32));
        // Past the limit, the answer is the same but nothing is sent, and the last link received stays valid.
        $account = $users->findIdByEmail($email) ?? $email;
        $accountEmail = $limits->hit('reset_address', $account, RateLimitRepository::EMAIL_WINDOW) > RateLimitRepository::EMAIL_ADDRESS_MAX
            ? null
            : $users->createPasswordResetToken($email, hash('sha256', $token), time() + 3600);

        (new LogRepository())->logPasswordResetRequest($email);
        if ($accountEmail !== null) {
            $resetLink = rtrim(APP_BASE_URL, '/') . '/reset_password.php?token=' . urlencode($token);
            $emailTemplate = passwordResetEmailTemplate($resetLink);
            (new Mailer())->sendMail($accountEmail, $emailTemplate['subject'], $emailTemplate['body']);
        }
    }

    if ($error === '') {
        header('Location: forgot_password.php?sent=1');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="<?= locale() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('forgot_password') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
</head>
<body class="bg-light d-flex align-items-center vh-100">
<div class="container">
    <div class="row justify-content-center">
        <div class="col-md-5">
            <div class="card shadow-sm">
                <div class="card-header bg-primary text-white text-center">
                    <img src="assets/img/campusdrivewhite.webp" alt="CampusDrive" class="img-fluid" style="max-height: 150px;">
                    <hr>
                    <h1 class="h5"><?= t('forgot_password') ?></h1>
                </div>
                <div class="card-body p-4">
                    <?php if ($message): ?>
                        <div class="alert alert-info"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
                    <?php endif; ?>
                    <?php if ($error): ?>
                        <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
                    <?php endif; ?>
                    <form method="post" action="forgot_password.php">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                        <div class="mb-3">
                            <label for="email" class="form-label"><?= t('email') ?></label>
                            <input type="email" class="form-control" id="email" name="email" autocomplete="email" value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <?= $captchaRequired ? captchaField('forgot_password.php') : '' ?>
                        <button type="submit" class="btn btn-primary w-100"><?= t('request_password_reset') ?></button>
                    </form>
                    <div class="mt-3 text-center">
                        <a href="login.php" class="text-decoration-none"><?= t('back_to_login') ?></a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
</body>
</html>
