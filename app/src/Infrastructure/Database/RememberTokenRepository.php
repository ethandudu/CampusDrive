<?php

namespace CampusDrive\Infrastructure\Database;

use CampusDrive\Infrastructure\Session\SessionPolicy;

/**
 * Devices that stay signed in ("remember me"). The cookie holds a random token, the table only its hash.
 *
 * A token is bound to the password like a session is (SessionPolicy::fingerprint): changing or resetting the
 * password forgets the devices. Administrators cannot be remembered.
 */
final class RememberTokenRepository extends DatabaseRepository
{
    /**
     * @param array{id: string, role: string, password: string} $user
     * @return string|null the token for the cookie, or null for an administrator
     */
    public function create(array $user): ?string
    {
        if ($user['role'] === 'admin') {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        $this->connection()->prepare(
            'INSERT INTO remember_tokens (token_hash, user_id, auth_fingerprint, expires_at) VALUES (?, ?, ?, ?)'
        )->execute([hash('sha256', $token), $user['id'], SessionPolicy::fingerprint((string) $user['password']), time() + SessionPolicy::REMEMBER_LIFETIME]);
        return $token;
    }

    /** @return array{id: string, role: string, password: string, language: string, dyslexic_mode: int, time_zone: string}|null the account to sign in */
    public function findUser(string $token): ?array
    {
        $stmt = $this->connection()->prepare(
            "SELECT u.id, u.role, u.password, u.language, u.dyslexic_mode, u.time_zone, r.auth_fingerprint
             FROM remember_tokens r JOIN users u ON u.id = r.user_id
             WHERE r.token_hash = ? AND r.expires_at > ? AND u.role <> 'admin' AND u.activation_token IS NULL"
        );
        $stmt->execute([hash('sha256', $token), time()]);
        $user = $stmt->fetch();
        return $user && SessionPolicy::matchesUser($user, $user) ? $user : null;
    }

    public function delete(string $token): void
    {
        $this->connection()->prepare('DELETE FROM remember_tokens WHERE token_hash = ?')->execute([hash('sha256', $token)]);
    }

    /**
     * After a password change: this device, if it was remembered, follows the new password; the others are forgotten.
     *
     * @param array{id: string, password: string} $user
     */
    public function keepOnly(array $user, string $token): void
    {
        $hash = hash('sha256', $token);
        $this->connection()->prepare('DELETE FROM remember_tokens WHERE user_id = ? AND token_hash <> ?')->execute([$user['id'], $hash]);
        $this->connection()->prepare('UPDATE remember_tokens SET auth_fingerprint = ? WHERE user_id = ? AND token_hash = ?')
            ->execute([SessionPolicy::fingerprint((string) $user['password']), $user['id'], $hash]);
    }
}
