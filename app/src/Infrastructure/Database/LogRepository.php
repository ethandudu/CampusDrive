<?php

namespace CampusDrive\Infrastructure\Database;

use CampusDrive\Infrastructure\Security\ClientIpResolver;
use Throwable;

final class LogRepository extends DatabaseRepository
{
    public const ACTION_LOGIN = 'login';
    /** A remembered device signed in again without a password. */
    public const ACTION_LOGIN_REMEMBERED = 'login_remembered';
    public const ACTION_LOGIN_CODE_SENT = 'login_code_sent';
    public const ACTION_LOGIN_CODE_REFUSED = 'login_code_refused';
    /** Wrong code of the authentication app, wrong recovery code or refused passkey, when signing in. */
    public const ACTION_MFA_REFUSED = 'mfa_refused';
    public const ACTION_MFA_ENABLED = 'mfa_enabled';
    public const ACTION_MFA_REPLACED = 'mfa_replaced';
    public const ACTION_MFA_DISABLED = 'mfa_disabled';
    /** An administrator, or the command on the server, removed the app, passkeys and recovery codes of an account. */
    public const ACTION_MFA_RESET = 'mfa_reset';
    public const ACTION_PASSKEY_ADDED = 'passkey_added';
    public const ACTION_PASSKEY_DELETED = 'passkey_deleted';
    public const ACTION_RECOVERY_CODE_USED = 'recovery_code_used';
    public const ACTION_RECOVERY_CODES_RENEWED = 'recovery_codes_renewed';
    public const ACTION_REGISTER = 'register';
    public const ACTION_LOGS_ACCESS = 'logs_access';
    public const ACTION_MEMBERSHIP_ADDED = 'membership_added';
    public const ACTION_MEMBERSHIP_REMOVED = 'membership_removed';
    public const ACTION_MEMBERSHIP_ROLE_CHANGED = 'membership_role_changed';
    public const ACTION_JOIN_REQUEST_SENT = 'join_request_sent';
    public const ACTION_JOIN_REQUEST_CANCELLED = 'join_request_cancelled';
    public const ACTION_JOIN_REQUEST_DECLINED = 'join_request_declined';
    public const ACTION_ACCOUNT_EMAIL_CHANGED = 'account_email_changed';
    public const ACTION_ACCOUNT_DELETED = 'account_deleted';
    public const ACTION_PASSWORD_CHANGED = 'password_changed';
    public const ACTION_PASSWORD_RESET_SENT = 'password_reset_sent';
    public const ACTION_SESSIONS_REVOKED = 'sessions_revoked';
    public const ACTION_PROMOTION_APPROVED = 'promotion_approved';
    public const ACTION_PROMOTION_REJECTED = 'promotion_rejected';
    public const ACTION_PROMOTION_RENAMED = 'promotion_renamed';
    public const ACTION_PROMOTION_DELETED = 'promotion_deleted';
    /** Deleted by the worker, after too long without members. */
    public const ACTION_PROMOTION_DELETED_EMPTY = 'promotion_deleted_empty';
    public const ACTION_UNIVERSITY_CREATED = 'university_created';
    public const ACTION_UNIVERSITY_UPDATED = 'university_updated';
    public const ACTION_UNIVERSITY_DELETED = 'university_deleted';
    public const ACTION_ANNOUNCEMENT_CHANGED = 'announcement_changed';
    public const ACTION_INVITATION_SENT = 'invitation_sent';

    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILURE = 'failure';

    /**
     * Records an action performed by a user. Logging never interrupts the calling flow.
     */
    public function log(string $action, bool $success, ?string $userId = null, ?string $userEmail = null, ?string $details = null): void
    {
        try {
            $email = InputSanitizer::sanitize($userEmail);
            $stmt = $this->connection()->prepare(
                "INSERT INTO logs (user_id, user_email, action, status, ip_address, details) VALUES (?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $userId,
                $email !== null ? mb_substr($email, 0, 255) : null,
                $action,
                $success ? self::STATUS_SUCCESS : self::STATUS_FAILURE,
                $this->clientIp(),
                $details !== null ? mb_substr($details, 0, 500) : null,
            ]);
        } catch (Throwable $e) {
            error_log('CampusDrive: unable to write log entry: ' . $e->getMessage());
        }
    }

    private function clientIp(): string
    {
        return substr(ClientIpResolver::fromRequest(), 0, 45);
    }

    /**
     * @param array{search?: string, action?: string, status?: string} $filters
     */
    public function getLogs(int $start = 0, int $limit = 100, array $filters = []): array
    {
        [$where, $params] = $this->buildFilter($filters);
        $stmt = $this->connection()->prepare(
            "SELECT l.id, l.user_id, COALESCE(u.email, l.user_email) AS user_email, l.action, l.status, l.ip_address, l.details, l.created_at
             FROM logs l LEFT JOIN users u ON u.id = l.user_id $where ORDER BY l.created_at DESC, l.id DESC LIMIT ?, ?"
        );
        $i = 1;
        foreach ($params as $param) {
            $stmt->bindValue($i++, $param);
        }
        $stmt->bindValue($i++, max(0, $start), \PDO::PARAM_INT);
        $stmt->bindValue($i, max(1, $limit), \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @param array{search?: string, action?: string, status?: string} $filters
     */
    public function countLogs(array $filters = []): int
    {
        [$where, $params] = $this->buildFilter($filters);
        $stmt = $this->connection()->prepare("SELECT COUNT(*) FROM logs l LEFT JOIN users u ON u.id = l.user_id $where");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /** @return string[] */
    public function getActions(): array
    {
        return $this->connection()->query("SELECT DISTINCT action FROM logs ORDER BY action")->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function buildFilter(array $filters): array
    {
        $conditions = [];
        $params = [];
        if (($filters['search'] ?? '') !== '') {
            $like = '%' . addcslashes($filters['search'], '\\%_') . '%';
            $conditions[] = '(u.email LIKE ? OR l.user_email LIKE ? OR l.ip_address LIKE ? OR l.user_id LIKE ? OR l.details LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like);
        }
        if (($filters['action'] ?? '') !== '') {
            $conditions[] = 'l.action = ?';
            $params[] = $filters['action'];
        }
        if (in_array($filters['status'] ?? '', [self::STATUS_SUCCESS, self::STATUS_FAILURE], true)) {
            $conditions[] = 'l.status = ?';
            $params[] = $filters['status'];
        }
        return [$conditions ? 'WHERE ' . implode(' AND ', $conditions) : '', $params];
    }

    public function logLogin(bool $success, ?string $userId, ?string $userEmail): void
    {
        $this->log(self::ACTION_LOGIN, $success, $userId, $userEmail);
    }

    public function logRegister(bool $success, ?string $userEmail): void
    {
        $this->log(self::ACTION_REGISTER, $success, null, $userEmail);
    }

    public function logLogout(?string $userId): void
    {
        $this->log('logout', true, $userId);
    }

    public function logPasswordResetRequest(?string $userEmail): void
    {
        $this->log('password_reset_request', true, null, $userEmail);
    }

    public function logPasswordReset(?string $userId): void
    {
        $this->log('password_reset', true, $userId);
    }

    public function logLogsAccess(?string $userId): void
    {
        $this->log(self::ACTION_LOGS_ACCESS, true, $userId);
    }

    public function logFileUpload(bool $success, ?string $userId): void
    {
        $this->log('file_upload', $success, $userId);
    }

    /**
     * Records a membership change, or a request to join: $actorId performed it (the account itself when it joins or leaves), on
     * $targetUserId in $promotionId; $role is the role given, if any. The details keep the promotion's name and
     * the account's address as they were, so the entry stays readable after a rename or a deletion.
     */
    public function logMembership(string $action, ?string $actorId, string $promotionId, string $targetUserId, ?string $role = null): void
    {
        try {
            $stmt = $this->connection()->prepare(
                'SELECT (SELECT name FROM promotions WHERE id = ?) AS promotion_name, (SELECT email FROM users WHERE id = ?) AS target_email'
            );
            $stmt->execute([$promotionId, $targetUserId]);
            $names = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            $names = [];
        }
        $plain = static fn(mixed $value): string => html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
        $details = 'promotion: ' . $plain($names['promotion_name'] ?? '') . ' (' . $promotionId . ')'
            . ' · account: ' . (($names['target_email'] ?? null) !== null ? $plain($names['target_email']) : $targetUserId)
            . ($role !== null ? ' · role: ' . $role : '');
        $this->log($action, true, $actorId, null, $details);
    }

    /** Records a change of a promotion's description, visibility or join policy, with the new values. */
    public function logPromotionPrivacy(?string $actorId, string $promotionId, string $visibility, string $joinPolicy): void
    {
        try {
            $stmt = $this->connection()->prepare('SELECT name FROM promotions WHERE id = ?');
            $stmt->execute([$promotionId]);
            $name = html_entity_decode((string) $stmt->fetchColumn(), ENT_QUOTES, 'UTF-8');
        } catch (Throwable) {
            $name = '';
        }
        $this->log('promotion_privacy_changed', true, $actorId, null,
            'promotion: ' . $name . ' (' . $promotionId . ') · visibility: ' . $visibility . ' · join: ' . $joinPolicy);
    }

    /**
     * Records what $actorId did and to what, as "label: value · label: value". The values are kept as they
     * were (names, addresses), so the entry stays readable after a rename or a deletion.
     *
     * @param array<string, ?string> $details values as stored, by label
     */
    public function logChange(string $action, ?string $actorId, array $details, bool $success = true): void
    {
        $parts = [];
        foreach ($details as $label => $value) {
            $parts[] = $label . ': ' . html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
        }
        $this->log($action, $success, $actorId, null, implode(' · ', $parts));
    }
}

