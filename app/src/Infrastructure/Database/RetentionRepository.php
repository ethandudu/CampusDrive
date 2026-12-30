<?php

namespace CampusDrive\Infrastructure\Database;

/**
 * How long personal data is kept: deletes what has outlived its use. Run by the worker's cleanup job.
 * Each purge deletes at most BATCH rows per run, so that a first run on an old database stays short;
 * the next runs finish the work.
 */
final class RetentionRepository extends DatabaseRepository
{
    /** Logs (addresses, IP addresses, actions). */
    public const LOG_MONTHS = 12;
    /** Invitations used, or expired, for this long (they hold the invitee's address). */
    public const INVITATION_DAYS = 30;
    /** Join requests accepted or declined this long ago (longer than the waiting time after a refusal). */
    public const JOIN_REQUEST_DAYS = 90;
    private const BATCH = 10000;
    /** An account without a sign-in for this long is deleted (never an administrator). */
    public const INACTIVE_ACCOUNT_MONTHS = 12;
    /** The account is warned by email this long before; signing in keeps it. */
    public const INACTIVITY_WARNING_DAYS = 30;
    /** An account that never activated its address is deleted this long after its creation, without warning. */
    public const UNACTIVATED_ACCOUNT_DAYS = 30;
    private const ACCOUNT_BATCH = 200;
    /** An active promotion without members for this long is deleted, with its files. */
    public const EMPTY_PROMOTION_DAYS = 30;
    private const PROMOTION_BATCH = 50;

    /** @return array{logs: int, invitations: int, join_requests: int, rate_limits: int, remember_tokens: int, login_codes: int} the rows deleted */
    public function purge(): array
    {
        return [
            'logs' => $this->delete('DELETE FROM logs WHERE created_at < NOW() - INTERVAL ' . self::LOG_MONTHS . ' MONTH'),
            // Without a date of use, a used invitation counts from its sending.
            'invitations' => $this->delete(
                'DELETE FROM invitations WHERE (is_used = 1 AND created_at < NOW() - INTERVAL ' . self::INVITATION_DAYS . ' DAY)
                    OR expires_at < NOW() - INTERVAL ' . self::INVITATION_DAYS . ' DAY'
            ),
            'join_requests' => $this->delete(
                "DELETE FROM join_requests WHERE status IN ('approved', 'rejected')
                    AND decided_at < NOW() - INTERVAL " . self::JOIN_REQUEST_DAYS . ' DAY'
            ),
            'rate_limits' => $this->delete('DELETE FROM rate_limits WHERE expires_at < UNIX_TIMESTAMP()'),
            'remember_tokens' => $this->delete('DELETE FROM remember_tokens WHERE expires_at < UNIX_TIMESTAMP()'),
            'login_codes' => $this->delete('DELETE FROM login_codes WHERE expires_at < UNIX_TIMESTAMP()'),
        ];
    }

    /**
     * Warns the accounts INACTIVITY_WARNING_DAYS away from deletion, then deletes the inactive ones and the
     * never-activated ones. An inactive account is only deleted INACTIVITY_WARNING_DAYS after its warning,
     * even if the worker did not run for a while: the person always has that time to sign in. Inactivity
     * counts from the last sign-in, or from the creation for an account that never signed in.
     *
     * @param callable(array{id: string, email: string, language: string} $account, string $deletionDate): void $warn sends the warning
     * @return array{warned: int, deleted: int}
     */
    public function purgeInactiveAccounts(callable $warn): array
    {
        $connection = $this->connection();
        $lastActivity = 'COALESCE(last_login_at, created_at)';
        $candidates = $connection->query(
            "SELECT id, email, language FROM users
             WHERE role <> 'admin' AND activation_token IS NULL AND inactivity_warned_at IS NULL
               AND $lastActivity < NOW() - INTERVAL " . self::INACTIVE_ACCOUNT_MONTHS . ' MONTH + INTERVAL ' . self::INACTIVITY_WARNING_DAYS . ' DAY
             LIMIT ' . self::ACCOUNT_BATCH
        )->fetchAll();
        // Mark before sending, one account at a time: a second worker never sends the same warning twice.
        $claim = $connection->prepare('UPDATE users SET inactivity_warned_at = CURRENT_TIMESTAMP WHERE id = ? AND inactivity_warned_at IS NULL');
        $warned = 0;
        foreach ($candidates as $account) {
            $claim->execute([$account['id']]);
            if ($claim->rowCount() === 1) {
                $warn($account, date('Y-m-d', time() + self::INACTIVITY_WARNING_DAYS * 86400));
                $warned++;
            }
        }

        $expired = $connection->query(
            "SELECT id FROM users
             WHERE role <> 'admin' AND (
                   (activation_token IS NULL AND $lastActivity < NOW() - INTERVAL " . self::INACTIVE_ACCOUNT_MONTHS . ' MONTH
                    AND inactivity_warned_at <= NOW() - INTERVAL ' . self::INACTIVITY_WARNING_DAYS . ' DAY)
                OR (activation_token IS NOT NULL AND created_at < NOW() - INTERVAL ' . self::UNACTIVATED_ACCOUNT_DAYS . ' DAY))
             LIMIT ' . self::ACCOUNT_BATCH
        )->fetchAll(\PDO::FETCH_COLUMN);
        $users = new UserRepository($connection);
        $logs = new LogRepository($connection);
        $deleted = 0;
        foreach ($expired as $userId) {
            $email = $users->getUserDetails((string) $userId)['email'] ?? null;
            if ($users->deleteInactiveAccount((string) $userId)) {
                $logs->log('account_deleted_inactive', true, null, $email !== null ? html_entity_decode((string) $email, ENT_QUOTES, 'UTF-8') : null);
                $deleted++;
            }
        }
        return ['warned' => $warned, 'deleted' => $deleted];
    }

    /**
     * Notes the active promotions that have no members left, with a warning for each, then deletes those
     * noted EMPTY_PROMOTION_DAYS ago. The time counts from the run that found the promotion empty, so the
     * administrators always have it to add a member, which calls the deletion off.
     *
     * @param callable(array{id: string, name: string} $promotion, string $deletionDate): void $warn sends the warning
     * @return array{warned: int, deleted: int}
     */
    public function purgeEmptyPromotions(callable $warn): array
    {
        $connection = $this->connection();
        $hasMembers = 'EXISTS (SELECT 1 FROM promotion_members m WHERE m.promotion_id = promotions.id)';
        $connection->exec("UPDATE promotions SET empty_since = NULL WHERE empty_since IS NOT NULL AND $hasMembers");

        $candidates = $connection->query(
            "SELECT id, name FROM promotions WHERE status = 'active' AND empty_since IS NULL AND NOT $hasMembers LIMIT " . self::PROMOTION_BATCH
        )->fetchAll();
        // Mark before sending, as for the accounts: a second worker never sends the same warning twice.
        $claim = $connection->prepare("UPDATE promotions SET empty_since = CURRENT_TIMESTAMP WHERE id = ? AND empty_since IS NULL AND NOT $hasMembers");
        $warned = 0;
        foreach ($candidates as $promotion) {
            $claim->execute([$promotion['id']]);
            if ($claim->rowCount() === 1) {
                $warn($promotion, date('Y-m-d', time() + self::EMPTY_PROMOTION_DAYS * 86400));
                $warned++;
            }
        }

        $expired = $connection->query(
            "SELECT id, name FROM promotions
             WHERE status = 'active' AND empty_since <= NOW() - INTERVAL " . self::EMPTY_PROMOTION_DAYS . " DAY AND NOT $hasMembers
             ORDER BY empty_since LIMIT " . self::PROMOTION_BATCH
        )->fetchAll();
        $promotions = new PromotionRepository($connection);
        $logs = new LogRepository($connection);
        $deleted = 0;
        foreach ($expired as $promotion) {
            try {
                if ($promotions->deleteIfStillEmpty((string) $promotion['id'])) {
                    $logs->logChange(LogRepository::ACTION_PROMOTION_DELETED_EMPTY, null,
                        ['promotion' => $promotion['name'] . ' (' . $promotion['id'] . ')']);
                    $deleted++;
                }
            } catch (\Throwable $e) {
                // Tried again at the next run; the others must not wait for it.
                error_log('Empty promotion ' . $promotion['id'] . ' not deleted: ' . $e->getMessage());
            }
        }
        return ['warned' => $warned, 'deleted' => $deleted];
    }

    private function delete(string $sql): int
    {
        return (int) $this->connection()->exec($sql . ' LIMIT ' . self::BATCH);
    }
}
