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

    /** @return array{logs: int, invitations: int, join_requests: int} the rows deleted */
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
        ];
    }

    private function delete(string $sql): int
    {
        return (int) $this->connection()->exec($sql . ' LIMIT ' . self::BATCH);
    }
}
