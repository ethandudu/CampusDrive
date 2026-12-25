<?php

namespace CampusDrive\Infrastructure\Database;

use CampusDrive\Infrastructure\Security\SecretCipher;
use RobThree\Auth\Providers\Qr\IQRCodeProvider;
use RobThree\Auth\TwoFactorAuth;
use RuntimeException;

/**
 * The authentication app of an account (TOTP) and its recovery codes. The app's secret is encrypted
 * (SecretCipher); recovery codes are random enough (80 bits) for a plain hash.
 */
final class MfaRepository extends DatabaseRepository
{
    public const RECOVERY_CODES = 10;
    /** Wrong codes per account, over RateLimitRepository::LOGIN_WINDOW. */
    public const MAX_ATTEMPTS = 5;
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function newSecret(): string
    {
        return self::totp()->createSecret(160);
    }

    /** The address held by the QR code. */
    public static function provisioningUri(string $secret, string $email): string
    {
        return self::totp()->getQRText($email, $secret);
    }

    /** Whether the code is the app's current one (or the one just before or after, for a clock slightly off). */
    public static function isCodeOf(string $secret, string $code, ?int &$step = null): bool
    {
        $step = 0;
        return preg_match('/^\d{6}$/D', $code) === 1 && self::totp()->verifyCode($secret, $code, 1, null, $step);
    }

    private static function totp(): TwoFactorAuth
    {
        // The QR code is drawn by utils/qr_code.php.
        return new TwoFactorAuth(new class implements IQRCodeProvider {
            public function getMimeType(): string
            {
                return '';
            }

            public function getQRCodeImage(string $qrText, int $size): string
            {
                return '';
            }
        }, 'CampusDrive');
    }

    public function hasApp(string $userId): bool
    {
        $stmt = $this->connection()->prepare('SELECT 1 FROM user_totp WHERE user_id = ?');
        $stmt->execute([$userId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Protects the account with the app holding $secret, once $code proves that it does.
     *
     * @return list<string>|null the recovery codes, to show once, or null if the code is wrong
     */
    public function enableApp(string $userId, #[\SensitiveParameter] string $secret, string $code): ?array
    {
        if (!self::isCodeOf($secret, $code, $step)) {
            return null;
        }
        $encrypted = SecretCipher::fromConfig()->encrypt($secret, 'totp:' . $userId);
        return $this->transaction(function () use ($userId, $encrypted, $step): array {
            $this->connection()->prepare('REPLACE INTO user_totp (user_id, secret, last_step) VALUES (?, ?, ?)')->execute([$userId, $encrypted, $step]);
            return $this->replaceRecoveryCodes($userId);
        });
    }

    public function disableApp(string $userId): void
    {
        $this->transaction(function () use ($userId): void {
            foreach (['user_totp', 'recovery_codes'] as $table) {
                $this->connection()->prepare("DELETE FROM $table WHERE user_id = ?")->execute([$userId]);
            }
        });
    }

    /** @return list<string> the new codes, to show once: the previous ones no longer work */
    public function renewRecoveryCodes(string $userId): array
    {
        return $this->transaction(fn(): array => $this->replaceRecoveryCodes($userId));
    }

    public function countRecoveryCodes(string $userId): int
    {
        $stmt = $this->connection()->prepare('SELECT COUNT(*) FROM recovery_codes WHERE user_id = ?');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Checks a code of the app or a recovery code, and uses it up. Too many wrong codes refuse any other for a
     * while ($locked).
     *
     * @return 'app'|'recovery'|null what the code was, or null if it is refused
     */
    public function consume(string $userId, #[\SensitiveParameter] string $code, ?bool &$locked = null): ?string
    {
        $limits = new RateLimitRepository($this->connection());
        // Counted before the check: simultaneous requests cannot exceed the limit.
        $locked = $limits->hit('mfa_code', $userId, RateLimitRepository::LOGIN_WINDOW) > self::MAX_ATTEMPTS;
        if ($locked) {
            return null;
        }
        $code = strtoupper((string) preg_replace('/[\s-]+/', '', $code));
        $method = $this->consumeAppCode($userId, $code) ? 'app' : ($this->consumeRecoveryCode($userId, $code) ? 'recovery' : null);
        if ($method !== null) {
            $limits->clear('mfa_code', $userId);
        }
        return $method;
    }

    private function consumeAppCode(string $userId, string $code): bool
    {
        $stmt = $this->connection()->prepare('SELECT secret FROM user_totp WHERE user_id = ?');
        $stmt->execute([$userId]);
        $encrypted = $stmt->fetchColumn();
        if (!is_string($encrypted)) {
            return false;
        }
        try {
            $secret = SecretCipher::fromConfig()->decrypt($encrypted, 'totp:' . $userId);
        } catch (RuntimeException $e) {
            error_log('Authentication app: ' . $e->getMessage()); // the recovery codes still work
            return false;
        }
        if (!self::isCodeOf($secret, $code, $step)) {
            return false;
        }
        // Each code works once: someone who saw it cannot use it again.
        $used = $this->connection()->prepare('UPDATE user_totp SET last_step = ? WHERE user_id = ? AND last_step < ?');
        $used->execute([$step, $userId, $step]);
        return $used->rowCount() === 1;
    }

    private function consumeRecoveryCode(string $userId, string $code): bool
    {
        $stmt = $this->connection()->prepare('DELETE FROM recovery_codes WHERE user_id = ? AND code_hash = ?');
        $stmt->execute([$userId, hash('sha256', $code)]);
        return $stmt->rowCount() === 1;
    }

    /** @return list<string> */
    private function replaceRecoveryCodes(string $userId): array
    {
        $this->connection()->prepare('DELETE FROM recovery_codes WHERE user_id = ?')->execute([$userId]);
        $insert = $this->connection()->prepare('INSERT INTO recovery_codes (user_id, code_hash) VALUES (?, ?)');
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $code = '';
            for ($j = 0; $j < 16; $j++) {
                $code .= self::ALPHABET[random_int(0, 31)];
            }
            $insert->execute([$userId, hash('sha256', $code)]);
            $codes[] = implode('-', str_split($code, 4));
        }
        return $codes;
    }

    private function transaction(callable $changes): mixed
    {
        $this->connection()->beginTransaction();
        try {
            $result = $changes();
            $this->connection()->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->connection()->rollBack();
            throw $e;
        }
    }
}
