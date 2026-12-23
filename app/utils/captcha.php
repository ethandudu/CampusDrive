<?php

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/../dCaptcha/captcha.php';

/**
 * Captcha of the pages that only ask for one after too many attempts (login.php, forgot_password.php).
 */

/** Answers a request for the captcha image of the page ("?ShowCaptcha"). */
function serveCaptchaImage(): void
{
    if (isset($_GET['ShowCaptcha'])) {
        header('Content-Type: image/jpeg');
        (new Captcha())->generateCaptcha(6);
        exit;
    }
}

/** The form field: the image served by $page, a button to change it and the answer. */
function captchaField(string $page): string
{
    $source = htmlspecialchars($page . '?ShowCaptcha', ENT_QUOTES, 'UTF-8');
    return '<div class="mb-4">
        <label for="captcha" class="form-label">' . t('verification_code') . '</label>
        <div class="d-flex align-items-center mb-2">
            <img src="' . $source . '" alt="Captcha" id="captcha-img" class="border rounded me-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="document.getElementById(\'captcha-img\').src = \'' . $source . '&amp;\' + Date.now();">' . t('refresh') . '</button>
        </div>
        <input type="text" class="form-control" id="captcha" name="captcha" autocomplete="off" required placeholder="' . t('captcha_placeholder') . '">
    </div>';
}
