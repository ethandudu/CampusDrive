<?php

namespace CampusDrive\Infrastructure\Database;

/**
 * Codes sent by email to confirm a sign-in, after the password. An account has one code at a time: no other is
 * created before it is used or expires, even after too many wrong attempts, so that nobody can have a mailbox
 * flooded or get more attempts by asking again. Only a hash of the code is stored.
 */
final class LoginCodeRepository extends DatabaseRepository
{
    public const LIFETIME = 600;
    public const MAX_ATTEMPTS = 5;

    /** @return string|null the code to send, or null if the previous one has not expired */
    public function create(string $userId): ?string
    {
        $this->connection()->prepare('DELETE FROM login_codes WHERE user_id = ? AND expires_at <= ?')->execute([$userId, time()]);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        // Two simultaneous sign-ins: only one inserts the row, and sends its code.
        $stmt = $this->connection()->prepare('INSERT IGNORE INTO login_codes (user_id, code_hash, expires_at) VALUES (?, ?, ?)');
        $stmt->execute([$userId, password_hash($code, PASSWORD_DEFAULT), time() + self::LIFETIME]);
        return $stmt->rowCount() === 1 ? $code : null;
    }

    /** Forgets the code of an account: it could not be sent, or was sent to an address that is no longer the account's. */
    public function delete(string $userId): void
    {
        $this->connection()->prepare('DELETE FROM login_codes WHERE user_id = ?')->execute([$userId]);
    }

    /** Whether this is the code of the account. A right code is used up; a wrong one counts as an attempt. */
    public function consume(string $userId, string $code): bool
    {
        // Counted before the check: simultaneous requests cannot exceed the limit.
        $attempt = $this->connection()->prepare(
            'UPDATE login_codes SET attempts = attempts + 1 WHERE user_id = ? AND attempts < ? AND expires_at > ?'
        );
        $attempt->execute([$userId, self::MAX_ATTEMPTS, time()]);
        if ($attempt->rowCount() !== 1) {
            return false;
        }
        $stmt = $this->connection()->prepare('SELECT code_hash FROM login_codes WHERE user_id = ?');
        $stmt->execute([$userId]);
        $hash = $stmt->fetchColumn();
        if (!is_string($hash) || !password_verify($code, $hash)) {
            return false;
        }
        $used = $this->connection()->prepare('DELETE FROM login_codes WHERE user_id = ? AND code_hash = ?');
        $used->execute([$userId, $hash]);
        return $used->rowCount() === 1;
    }

    /** @return array{seconds: int, blocked: bool}|null the code waiting: time left, and whether its attempts are used up */
    public function pending(string $userId): ?array
    {
        $stmt = $this->connection()->prepare('SELECT expires_at, attempts FROM login_codes WHERE user_id = ? AND expires_at > ?');
        $stmt->execute([$userId, time()]);
        $row = $stmt->fetch();
        return $row ? ['seconds' => max(1, (int) $row['expires_at'] - time()), 'blocked' => (int) $row['attempts'] >= self::MAX_ATTEMPTS] : null;
    }
}
