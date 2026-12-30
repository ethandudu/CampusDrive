<?php

namespace CampusDrive\Infrastructure\Database;

use InvalidArgumentException;

final class UserRepository extends DatabaseRepository
{
    /**
     * Hash of a random, discarded password, checked when the email is unknown so that a login
     * attempt costs the same time whether or not the account exists. Same cost as PASSWORD_DEFAULT.
     */
    private const DUMMY_PASSWORD_HASH = '$2y$12$gqiByudwfFD6.bVw5.faxehqAJ13seW/6kgJZ/HS0Poj.VqaodITW';

    /**
     * Creates a student account (the global role; roles in promotions live in promotion_members).
     *
     * An address not yet verified gets an activation token: the account cannot sign in until the link sent by
     * email is opened. An address proven by an invitation link is verified. Only a hash of the token is stored:
     * the returned one is for the email.
     *
     * @param string $language the one the person was using the site in
     * @param bool $dyslexicMode likewise
     * @return array{id: string, activation_token: ?string}
     * @throws InvalidArgumentException if the address is invalid or already registered
     */
    public function createUser(string $email, string $password, bool $emailVerified = false, string $language = 'fr', bool $dyslexicMode = false): array
    {
        if (!InputSanitizer::isValidEmail($email)) {
            throw new InvalidArgumentException("Adresse email invalide.");
        }

        if ($this->isEmailRegistered($email)) {
            throw new InvalidArgumentException("Cette adresse email est déjà utilisée.");
        }
        $activationToken = $emailVerified ? null : bin2hex(random_bytes(16));
        $id = $this->connection()->query('SELECT UUID()')->fetchColumn();
        if (!is_string($id)) {
            throw new \RuntimeException('Could not generate a user UUID.');
        }

        $stmt = $this->connection()->prepare("INSERT INTO users (id, email, password, role, activation_token, language, dyslexic_mode) VALUES (?, ?, ?, 'student', ?, ?, ?)");
        $stmt->execute([$id, InputSanitizer::sanitize($email), $password, $activationToken === null ? null : hash('sha256', $activationToken), $language, (int) $dyslexicMode]);
        return ['id' => $id, 'activation_token' => $activationToken];
    }

    /**
     * Creates an administrator (scripts/create-admin.php). The address counts as verified.
     *
     * @return string the account's id
     * @throws InvalidArgumentException if the address is invalid or already registered
     */
    public function createAdmin(string $email, string $passwordHash): string
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $id = $this->createUser($email, $passwordHash, emailVerified: true)['id'];
            $connection->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$id]);
            $connection->commit();
            return $id;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    public function deleteUser(string $user_id): bool
    {
        $stmt = $this->connection()->prepare("DELETE FROM users WHERE id = ?");
        $userId = InputSanitizer::sanitize($user_id);
        return $this->preserveLogEmails($userId, static fn() => $stmt->execute([$userId]));
    }

    /**
     * Deletes an account at an administrator's request, under the same rule as deleteAccount().
     *
     * @throws InvalidArgumentException 'admin_cannot_delete_self' or 'last_ambassador'
     */
    public function deleteUserForAdmin(string $userId, string $adminId): bool
    {
        if ($userId === $adminId) {
            throw new InvalidArgumentException('admin_cannot_delete_self');
        }
        $stmt = $this->connection()->prepare('DELETE FROM users WHERE id = ? AND id <> ?');
        return $this->preserveLogEmails($userId, function () use ($stmt, $userId, $adminId): bool {
            $this->releaseAmbassadorships($userId);
            $stmt->execute([$userId, $adminId]);
            return $stmt->rowCount() === 1;
        });
    }

    /**
     * Deletes the user's own account. The last ambassador of an active promotion must first hand the role
     * over; a promotion request they are the only ambassador of is withdrawn with the account.
     *
     * @throws InvalidArgumentException 'last_ambassador'
     */
    public function deleteAccount(string $userId): bool
    {
        $stmt = $this->connection()->prepare('DELETE FROM users WHERE id = ?');
        return $this->preserveLogEmails($userId, function () use ($stmt, $userId): bool {
            $this->releaseAmbassadorships($userId);
            $stmt->execute([$userId]);
            return $stmt->rowCount() === 1;
        });
    }

    /**
     * Run inside the deletion's transaction: locks the ambassador rows of the user's promotions, refuses
     * if the user is the last ambassador of an active one (unless $evenLast), and deletes the pending ones
     * they alone lead.
     *
     * @throws InvalidArgumentException 'last_ambassador'
     */
    private function releaseAmbassadorships(string $userId, bool $evenLast = false): void
    {
        $connection = $this->connection();
        $stmt = $connection->prepare(
            "SELECT m.promotion_id, m.user_id, p.status
             FROM promotion_members m JOIN promotions p ON p.id = m.promotion_id
             WHERE m.role = 'ambassador'
               AND m.promotion_id IN (SELECT promotion_id FROM promotion_members WHERE user_id = ? AND role = 'ambassador')
             FOR UPDATE"
        );
        $stmt->execute([$userId]);
        $ambassadors = [];
        $status = [];
        foreach ($stmt->fetchAll() as $row) {
            $ambassadors[(string) $row['promotion_id']][] = (string) $row['user_id'];
            $status[(string) $row['promotion_id']] = (string) $row['status'];
        }
        $orphanedRequests = [];
        foreach ($ambassadors as $promotionId => $userIds) {
            if ($userIds !== [$userId]) {
                continue;
            }
            if ($status[$promotionId] !== 'pending') {
                if ($evenLast) {
                    continue;
                }
                throw new InvalidArgumentException('last_ambassador');
            }
            $orphanedRequests[] = $promotionId;
        }
        $delete = $connection->prepare("DELETE FROM promotions WHERE id = ? AND status = 'pending'");
        foreach ($orphanedRequests as $promotionId) {
            $delete->execute([$promotionId]);
        }
    }

    /**
     * Copies the user's email onto their log lines, then runs the deletion; the logs.user_id
     * foreign key is SET NULL so the lines survive and stay attributable.
     */
    private function preserveLogEmails(string $userId, callable $delete): bool
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $connection->prepare(
                'UPDATE logs SET user_email = (SELECT email FROM users WHERE id = ?) WHERE user_id = ?'
            )->execute([$userId, $userId]);
            $deleted = $delete();
            $connection->commit();
            return $deleted;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    public function getUserDetails(string $user_id): ?array
    {
        $stmt = $this->connection()->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([InputSanitizer::sanitize($user_id)]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Minimal, always-fresh view of a user used to revalidate an existing session.
     *
     * @return array{id: string, role: string, password: string}|null
     */
    public function getSessionState(string $user_id): ?array
    {
        $stmt = $this->connection()->prepare("SELECT id, role, password FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        return $stmt->fetch() ?: null;
    }

    /**
     * The administrators' accounts: what it takes to write to them.
     *
     * @return list<array{id: string, email: string, language: string}>
     */
    public function adminAccounts(): array
    {
        return $this->connection()->query(
            "SELECT id, email, language FROM users WHERE role = 'admin' AND activation_token IS NULL ORDER BY email"
        )->fetchAll();
    }

    /** Records a successful sign-in: the account's inactivity counts from now, and any warning is void. */
    public function recordLogin(string $userId): void
    {
        $this->connection()->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP, inactivity_warned_at = NULL WHERE id = ?')
            ->execute([$userId]);
    }

    /**
     * Deletes an account for inactivity (RetentionRepository). Unlike deleteAccount(), the last ambassador
     * of an active promotion is deleted too: the promotion is left without one, for an administrator to
     * appoint another. The pending promotion requests they alone lead are deleted.
     */
    public function deleteInactiveAccount(string $userId): bool
    {
        $stmt = $this->connection()->prepare("DELETE FROM users WHERE id = ? AND role <> 'admin'");
        return $this->preserveLogEmails($userId, function () use ($stmt, $userId): bool {
            $this->releaseAmbassadorships($userId, evenLast: true);
            $stmt->execute([$userId]);
            return $stmt->rowCount() === 1;
        });
    }

    public function updateUserLanguage(string $userId, string $language): bool
    {
        if (!in_array($language, ['fr', 'en'], true)) {
            throw new InvalidArgumentException('Unsupported language.');
        }

        $stmt = $this->connection()->prepare('UPDATE users SET language = ? WHERE id = ?');
        return $stmt->execute([$language, $userId]);
    }

    public function updateUserDyslexicMode(string $userId, bool $enabled): bool
    {
        $stmt = $this->connection()->prepare('UPDATE users SET dyslexic_mode = ? WHERE id = ?');
        return $stmt->execute([(int) $enabled, $userId]);
    }

    public function updateUserTimeZone(string $userId, string $timeZone): bool
    {
        if (!in_array($timeZone, \DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('Unsupported time zone.');
        }

        $stmt = $this->connection()->prepare('UPDATE users SET time_zone = ? WHERE id = ?');
        return $stmt->execute([$timeZone, $userId]);
    }

    /** Whether an account waits for its activation with this token. */
    public function isActivationPending(string $activationToken): bool
    {
        $stmt = $this->connection()->prepare('SELECT 1 FROM users WHERE activation_token = ?');
        $stmt->execute([hash('sha256', $activationToken)]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Activates the account of an activation link. The link proves the address, the password proves that the
     * person opening it is the one who registered: without it, anyone could register someone else's address
     * and wait for the link to be opened.
     *
     * @return bool false if the token is unknown or the password is not the account's
     */
    public function activateUser(string $activationToken, string $password): bool
    {
        $stmt = $this->connection()->prepare('SELECT id FROM users WHERE activation_token = ?');
        $stmt->execute([hash('sha256', $activationToken)]);
        $userId = $stmt->fetchColumn();
        if ($userId === false || !$this->verifyPassword((string) $userId, $password)) {
            return false;
        }
        $stmt = $this->connection()->prepare('UPDATE users SET activation_token = NULL WHERE id = ? AND activation_token = ?');
        $stmt->execute([$userId, hash('sha256', $activationToken)]);
        return $stmt->rowCount() === 1;
    }

    public function loginUser(string $email, string $password): ?array
    {
        $stmt = $this->connection()->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([InputSanitizer::sanitize($email)]);
        $user = $stmt->fetch();

        if (!$user) {
            // Spend the same time as a wrong password for an existing account, so response
            // times do not reveal which email addresses are registered.
            password_verify($password, self::DUMMY_PASSWORD_HASH);
            $this->matchesLegacyEncodedPassword($password, self::DUMMY_PASSWORD_HASH);
            return null;
        }

        if (password_verify($password, $user['password'])) {
            if ($user['activation_token'] !== null) {
                return [
                    'user' => null,
                    'error' => 'account_not_activated'
                ];
            }
            return [$user];
        }

        if ($this->matchesLegacyEncodedPassword($password, $user['password'])) {
            // Move the account to a hash of the real password so the legacy fallback is only needed once.
            $user['password'] = password_hash($password, PASSWORD_DEFAULT);
            $this->storePasswordHash((string) $user['id'], $user['password']);

            if ($user['activation_token'] !== null) {
                return [
                    'error' => 'account_not_activated'
                ];
            }
            return [$user];
        }

        return null;
    }

    public function verifyPassword(string $userId, string $password): bool
    {
        $stmt = $this->connection()->prepare("SELECT password FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        return $user
            && (password_verify($password, $user['password'])
                || $this->matchesLegacyEncodedPassword($password, $user['password']));
    }

    public function updateUserPassword(string $userId, string $currentPassword, string $newPassword): bool
    {
        if (!$this->verifyPassword($userId, $currentPassword)) {
            return false; // Current password is incorrect
        }

        return $this->storePasswordHash($userId, password_hash($newPassword, PASSWORD_DEFAULT));
    }

    public function createPasswordResetToken(string $email, string $tokenHash, int $expiresAt): ?string
    {
        return $this->createResetToken('email', InputSanitizer::sanitize($email), $tokenHash, $expiresAt);
    }

    public function createPasswordResetTokenForUser(string $userId, string $tokenHash, int $expiresAt): ?string
    {
        return $this->createResetToken('id', $userId, $tokenHash, $expiresAt);
    }

    private function createResetToken(string $column, ?string $value, string $tokenHash, int $expiresAt): ?string
    {
        $this->connection()->beginTransaction();
        try {
            $lock = $this->connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
            $stmt = $this->connection()->prepare("SELECT id, email FROM users WHERE {$column} = ?" . $lock);
            $stmt->execute([$value]);
            $user = $stmt->fetch();
            if (!$user) {
                $this->connection()->rollBack();
                return null;
            }
            $delete = $this->connection()->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?');
            $delete->execute([$user['id']]);

            $insert = $this->connection()->prepare(
                'INSERT INTO password_reset_tokens (token_hash, user_id, expires_at) VALUES (?, ?, ?)'
            );
            $insert->execute([$tokenHash, $user['id'], $expiresAt]);
            $this->connection()->commit();
        } catch (\Throwable $e) {
            $this->connection()->rollBack();
            throw $e;
        }

        return (string) $user['email'];
    }

    /**
     * Sets a new password from a reset link. The link proves the address, so an account still waiting for its
     * activation is activated too: whoever registered it with another password loses it.
     */
    public function resetPasswordWithToken(string $tokenHash, string $newPassword, ?string &$resetUserId = null): bool
    {
        $connection = $this->connection();
        $connection->beginTransaction();

        try {
            $stmt = $connection->prepare(
                'SELECT user_id FROM password_reset_tokens WHERE token_hash = ? AND expires_at > ?'
            );
            $stmt->execute([$tokenHash, time()]);
            $userId = $stmt->fetchColumn();

            if ($userId === false) {
                $connection->rollBack();
                return false;
            }

            $claim = $connection->prepare(
                'DELETE FROM password_reset_tokens WHERE token_hash = ? AND expires_at > ?'
            );
            $claim->execute([$tokenHash, time()]);

            if ($claim->rowCount() !== 1) {
                $connection->rollBack();
                return false;
            }

            $this->storePasswordHash((string) $userId, password_hash($newPassword, PASSWORD_DEFAULT));
            $connection->prepare('UPDATE users SET activation_token = NULL WHERE id = ?')->execute([$userId]);
            $deleteOthers = $connection->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?');
            $deleteOthers->execute([$userId]);
            $connection->commit();
            $resetUserId = (string) $userId;

            return true;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Re-hashes the current password with a fresh salt. The stored hash changes, which ends every
     * session opened before (see SessionPolicy::fingerprint) without the user changing their password.
     */
    public function rotatePasswordHash(string $userId, string $password): bool
    {
        return $this->updateUserPassword($userId, $password, $password);
    }

    /**
     * Every account with its promotions: 'memberships' lists promotion_id, name, status, role and the
     * promotion's ambassador_count, ambassadors first.
     */
    public function getAllUsers(): array
    {
        $users = [];
        foreach ($this->connection()->query('SELECT id, email, role, activation_token FROM users ORDER BY email')->fetchAll() as $user) {
            $users[(string) $user['id']] = $user + ['memberships' => []];
        }
        $memberships = $this->connection()->query(
            "SELECT m.user_id, m.promotion_id, m.role, p.name, p.status,
                    (SELECT COUNT(*) FROM promotion_members a WHERE a.promotion_id = m.promotion_id AND a.role = 'ambassador') AS ambassador_count
             FROM promotion_members m JOIN promotions p ON p.id = m.promotion_id
             ORDER BY m.role = 'ambassador' DESC, p.name, p.id"
        )->fetchAll();
        foreach ($memberships as $membership) {
            if (isset($users[(string) $membership['user_id']])) {
                $users[(string) $membership['user_id']]['memberships'][] = [
                    'promotion_id' => (string) $membership['promotion_id'],
                    'name' => $membership['name'],
                    'status' => $membership['status'],
                    'role' => $membership['role'],
                    'ambassador_count' => (int) $membership['ambassador_count'],
                ];
            }
        }
        return array_values($users);
    }

    public function updateEmail(string $userId, string $email): bool
    {
        $email = trim($email);
        if (strlen($email) > 255 || !InputSanitizer::isValidEmail($email)) {
            throw new InvalidArgumentException('invalid_admin_email');
        }

        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $stmt = $connection->prepare('SELECT email FROM users WHERE id = ? FOR UPDATE');
            $stmt->execute([$userId]);
            $oldEmail = $stmt->fetchColumn();
            if ($oldEmail === false) {
                throw new InvalidArgumentException('admin_record_missing');
            }
            $storedEmail = InputSanitizer::sanitize($email);
            if ($storedEmail !== $oldEmail) {
                $stmt = $connection->prepare('UPDATE users SET email = ? WHERE id = ?');
                $stmt->execute([$storedEmail, $userId]);
                $stmt = $connection->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?');
                $stmt->execute([$userId]);
                (new LoginCodeRepository($connection))->delete($userId);
            }
            $connection->commit();
            return true;
        } catch (\PDOException $e) {
            $connection->rollBack();
            if ($e->getCode() === '23000') {
                throw new InvalidArgumentException('admin_email_taken', 0, $e);
            }
            throw $e;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    private function storePasswordHash(string $userId, string $hash): bool
    {
        $stmt = $this->connection()->prepare("UPDATE users SET password = ? WHERE id = ?");
        return $stmt->execute([$hash, $userId]);
    }

    /**
     * Login and password change used to hash the HTML-encoded (and trimmed) password, while
     * registration hashed the raw one. Hashes created by the former still have to be accepted.
     */
    private function matchesLegacyEncodedPassword(string $password, string $hash): bool
    {
        $encoded = InputSanitizer::sanitize($password);

        return $encoded !== null && $encoded !== $password && password_verify($encoded, $hash);
    }

    /**
     * The account of an address, whatever its case, or null.
     */
    public function findIdByEmail(string $email): ?string
    {
        $stmt = $this->connection()->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(?)');
        $stmt->execute([InputSanitizer::sanitize(trim($email))]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (string) $id;
    }

    public function isEmailRegistered(string $email): bool
    {
        $stmt = $this->connection()->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
        $stmt->execute([InputSanitizer::sanitize($email)]);
        return $stmt->fetchColumn() > 0;
    }
}
