<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'use_strict_mode' => true,
    ]);
}

class Captcha
{
    private const TTL = 300;
    private const MIN_LENGTH = 4;
    private const MAX_LENGTH = 10;
    // sans D, O, Q ni U, trop ambigus avec la police Destroy
    private const ALPHABET = 'ABCEFGHIJKLMNPRSTVWXYZ';
    private const LETTER_WIDTH = 22;
    private const MAX_ANGLE = 18;  // rotation maximale, en degrés
    private const MAX_SHIFT_X = 2; // décalages maximaux, en pixels
    private const MAX_SHIFT_Y = 4;

    /**
     * @param int $length nombre de lettres du captcha (de 4 à 10)
     */
    public function generateCaptcha(int $length = 4): bool
    {
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            throw new InvalidArgumentException(
                sprintf('Captcha length must be between %d and %d.', self::MIN_LENGTH, self::MAX_LENGTH)
            );
        }

        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        $_SESSION['captcha'] = ['code' => $code, 'expires' => time() + self::TTL];

        $img = imagecreate(self::LETTER_WIDTH * $length + 20, 50);
        $font = __DIR__ . '/assets/Destroy.ttf';

        imagecolorallocate($img, 255, 255, 255);
        $textColor = imagecolorallocate($img, 0, 0, 0);
        for ($i = 0; $i < $length; $i++) {
            $angle = random_int(-self::MAX_ANGLE, self::MAX_ANGLE);
            // GD tourne autour du bas gauche de la lettre : on recentre
            $tilt = (int) round(sin(deg2rad($angle)) * 9);
            $x = 12 + $i * self::LETTER_WIDTH + $tilt + random_int(-self::MAX_SHIFT_X, self::MAX_SHIFT_X);
            $y = 36 + $tilt + random_int(-self::MAX_SHIFT_Y, self::MAX_SHIFT_Y);
            imagettftext($img, 23, $angle, $x, $y, $textColor, $font, $code[$i]);
        }

        return imagejpeg($img);
    }

    public function checkCaptcha(mixed $captcha): bool
    {
        $expected = $_SESSION['captcha'] ?? null;
        unset($_SESSION['captcha']); // usage unique, même en cas d'échec

        return is_array($expected)
            && is_string($captcha)
            && time() <= $expected['expires']
            && hash_equals($expected['code'], strtoupper($captcha));
    }
}
