<?php

class Captcha
{
    public function generateCaptcha(): bool
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $_SESSION['captcha'] = (string) mt_rand(1000, 9999);
        $img = imagecreate(85, 40);
        $font = __DIR__ . '/assets/Destroy.ttf';

        if (!is_file($font) || !is_readable($font)) {
            error_log('Captcha font not found: ' . $font);
            return false;
        }

        $bg = imagecolorallocate($img, 255, 255, 255);
        $textColor = imagecolorallocate($img, 0, 0, 0);

        imagettftext($img, 23, 0, 20, 30, $textColor, $font, $_SESSION['captcha']);

        $result = imagejpeg($img);
        imagedestroy($img);

        return $result;
    }

    public function checkCaptcha($captcha): bool
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        return isset($_SESSION['captcha']) && strtolower((string) $captcha) === strtolower((string) $_SESSION['captcha']);
    }
}
