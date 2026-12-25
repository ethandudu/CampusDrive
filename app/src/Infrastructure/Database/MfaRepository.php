<?php

namespace CampusDrive\Infrastructure\Database;

use CampusDrive\Infrastructure\Security\Passkeys;
use CampusDrive\Infrastructure\Security\SecretCipher;
use RobThree\Auth\Providers\Qr\IQRCodeProvider;
use RobThree\Auth\TwoFactorAuth;
use RuntimeException;

/**
 * The authentication app of an account (TOTP), its passkeys and its recovery codes. The app's secret is encrypted
 * (SecretCipher); recovery codes are random enough (80 bits) for a plain hash. They come with the first method
 * turned on, and go with the last one.
 */
final class MfaRepository extends DatabaseRepository
{
    public const RECOVERY_CODES = 10;
    public const MAX_PASSKEYS = 10;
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

    /** Whether signing in takes the app or a passkey, instead of a code sent by email. */
    public function isProtected(string $userId): bool
    {
        return $this->hasApp($userId) || $this->passkeys($userId) !== [];
    }

    /**
     * Whether the account must have an app or a passkey: administrators, and the ambassadors of an active promotion.
     * The others can keep the code sent by email.
     */
    public function isRequired(string $userId, string $role): bool
    {
        if ($role === 'admin') {
            return true;
        }
        $stmt = $this->connection()->prepare(
            "SELECT 1 FROM promotion_members m JOIN promotions p ON p.id = m.promotion_id
             WHERE m.user_id = ? AND m.role = 'ambassador' AND p.status = 'active' LIMIT 1"
        );
        $stmt->execute([$userId]);
        return $stmt->fetchColumn() !== false;
    }

    /** @return list<string> the accounts that have an app or a passkey */
    public function protectedUserIds(): array
    {
        return array_map('strval', $this->connection()->query('SELECT user_id FROM user_totp UNION SELECT user_id FROM passkeys')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * For someone who lost their devices and recovery codes: the account goes back to the code sent by email, and
     * the devices that stayed signed in are forgotten.
     *
     * @return bool false if the account had neither an app nor a passkey: nothing changes
     */
    public function reset(string $userId): bool
    {
        if (!$this->isProtected($userId)) {
            return false;
        }
        $this->transaction(function () use ($userId): void {
            foreach (['user_totp', 'passkeys', 'recovery_codes', 'remember_tokens'] as $table) {
                $this->connection()->prepare("DELETE FROM {$table} WHERE user_id = ?")->execute([$userId]);
            }
        });
        (new RateLimitRepository($this->connection()))->clear('mfa_code', $userId);
        return true;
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
     * @return list<string>|null the recovery codes, to show once (none if the account already had some), or null
     *                           if the code is wrong
     */
    public function enableApp(string $userId, #[\SensitiveParameter] string $secret, string $code): ?array
    {
        if (!self::isCodeOf($secret, $code, $step)) {
            return null;
        }
        $encrypted = SecretCipher::fromConfig()->encrypt($secret, 'totp:' . $userId);
        return $this->transaction(function () use ($userId, $encrypted, $step): array {
            $this->connection()->prepare('REPLACE INTO user_totp (user_id, secret, last_step) VALUES (?, ?, ?)')->execute([$userId, $encrypted, $step]);
            return $this->countRecoveryCodes($userId) > 0 ? [] : $this->replaceRecoveryCodes($userId);
        });
    }

    public function disableApp(string $userId): void
    {
        $this->transaction(function () use ($userId): void {
            $this->connection()->prepare('DELETE FROM user_totp WHERE user_id = ?')->execute([$userId]);
            $this->forgetRecoveryCodesIfUnprotected($userId);
        });
    }

    /** @return list<array{id: string, name: string, credential: string, created_at: string, last_used_at: string|null}> */
    public function passkeys(string $userId): array
    {
        $stmt = $this->connection()->prepare('SELECT id, name, credential, created_at, last_used_at FROM passkeys WHERE user_id = ? ORDER BY created_at, id');
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    /**
     * @param string $passkey returned by Passkeys::register()
     * @return list<string> the recovery codes, to show once: none if the account already had some
     */
    public function addPasskey(string $userId, string $passkey, string $name): array
    {
        return $this->transaction(function () use ($userId, $passkey, $name): array {
            $this->connection()->prepare('INSERT INTO passkeys (user_id, credential_hash, credential, name) VALUES (?, ?, ?, ?)')
                ->execute([$userId, Passkeys::identify($passkey), $passkey, $name]);
            return $this->countRecoveryCodes($userId) > 0 ? [] : $this->replaceRecoveryCodes($userId);
        });
    }

    public function deletePasskey(string $userId, string $passkeyId): void
    {
        $this->transaction(function () use ($userId, $passkeyId): void {
            $this->connection()->prepare('DELETE FROM passkeys WHERE user_id = ? AND id = ?')->execute([$userId, $passkeyId]);
            $this->forgetRecoveryCodesIfUnprotected($userId);
        });
    }

    /** @return string|null the account whose passkey answered $challenge, when it is used instead of the password */
    public function signInWithPasskey(string $response, string $challenge): ?string
    {
        $stmt = $this->connection()->prepare(
            'SELECT p.user_id FROM passkeys p JOIN users u ON u.id = p.user_id WHERE p.credential_hash = ? AND u.activation_token IS NULL'
        );
        $stmt->execute([Passkeys::identifyAnswer($response)]);
        $userId = $stmt->fetchColumn();
        return is_string($userId) && $this->usePasskey($userId, $response, $challenge, true) ? $userId : null;
    }

    /**
     * Whether the browser's answer to $challenge comes from a passkey of the account.
     *
     * @param bool $alone whether the passkey replaces the password too
     */
    public function usePasskey(string $userId, string $response, string $challenge, bool $alone = false): bool
    {
        $used = Passkeys::fromConfig()->verify($response, $challenge, $userId, array_column($this->passkeys($userId), 'credential'), $alone);
        if ($used === null) {
            return false;
        }
        $this->connection()->prepare('UPDATE passkeys SET credential = ?, last_used_at = NOW() WHERE user_id = ? AND credential_hash = ?')
            ->execute([$used, $userId, Passkeys::identify($used)]);
        return true;
    }

    private function forgetRecoveryCodesIfUnprotected(string $userId): void
    {
        if (!$this->isProtected($userId)) {
            $this->connection()->prepare('DELETE FROM recovery_codes WHERE user_id = ?')->execute([$userId]);
        }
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
