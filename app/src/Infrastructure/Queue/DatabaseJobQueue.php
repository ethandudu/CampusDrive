<?php

namespace CampusDrive\Infrastructure\Queue;

use CampusDrive\Infrastructure\Database\DatabaseRepository;
use JsonException;

/**
 * JobQueue stored in the "jobs" table. A job is reserved with SELECT ... FOR UPDATE SKIP LOCKED,
 * so several workers can run at the same time without taking the same job. Someone is waiting for a password
 * reset email: it goes before the other jobs.
 *
 * A password reset holds an address that may not have an account: it is erased when the job ends.
 */
final class DatabaseJobQueue extends DatabaseRepository implements JobQueue
{
    private const FORGET_ADDRESS = "payload = IF(type = 'password_reset', NULL, payload)";

    public function enqueue(JobType $type, ?string $fileId = null, array $payload = [], int $delaySeconds = 0): int
    {
        $stmt = $this->connection()->prepare(
            'INSERT INTO jobs (type, file_id, payload, run_after)
             VALUES (?, ?, ?, NOW() + INTERVAL ? SECOND)'
        );
        $stmt->execute([
            $type->value,
            $fileId,
            $payload === [] ? null : json_encode($payload, JSON_THROW_ON_ERROR),
            max(0, $delaySeconds),
        ]);

        return (int) $this->connection()->lastInsertId();
    }

    public function reserve(int $lockSeconds = 600): ?Job
    {
        $db = $this->connection();

        while (true) {
            $db->beginTransaction();
            try {
                $stmt = $db->query(
                    "SELECT id, type, file_id, payload, attempts FROM jobs
                      WHERE status = 'queued' AND run_after <= NOW()
                      ORDER BY type = 'password_reset' DESC, id LIMIT 1 FOR UPDATE SKIP LOCKED"
                );
                $row = $stmt->fetch();
                if ($row === false) {
                    $db->commit();

                    return null;
                }

                $type = JobType::tryFrom((string) $row['type']);
                $payload = $this->decodePayload($row['payload']);
                if ($type === null || $payload === null) {
                    $db->prepare("UPDATE jobs SET status = 'failed', last_error = ? WHERE id = ?")
                        ->execute([$type === null ? 'Unknown job type.' : 'Invalid job payload.', $row['id']]);
                    $db->commit();
                    continue; // look at the next job
                }

                $db->prepare(
                    "UPDATE jobs
                        SET status = 'running', attempts = attempts + 1,
                            locked_until = NOW() + INTERVAL ? SECOND
                      WHERE id = ?"
                )->execute([max(1, $lockSeconds), $row['id']]);
                $db->commit();

                return new Job(
                    (int) $row['id'],
                    $type,
                    $row['file_id'] !== null ? (string) $row['file_id'] : null,
                    $payload,
                    (int) $row['attempts'] + 1,
                );
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        }
    }

    public function complete(Job $job): void
    {
        $this->connection()
            ->prepare("UPDATE jobs SET status = 'done', locked_until = NULL, last_error = NULL, " . self::FORGET_ADDRESS . ' WHERE id = ?')
            ->execute([$job->id]);
    }

    public function release(Job $job, int $retryAfterSeconds, string $error): void
    {
        $this->connection()
            ->prepare(
                "UPDATE jobs
                    SET status = 'queued', locked_until = NULL, last_error = ?,
                        run_after = NOW() + INTERVAL ? SECOND
                  WHERE id = ?"
            )
            ->execute([mb_substr($error, 0, 500), max(0, $retryAfterSeconds), $job->id]);
    }

    public function fail(Job $job, string $error): void
    {
        $this->connection()
            ->prepare("UPDATE jobs SET status = 'failed', locked_until = NULL, last_error = ?, " . self::FORGET_ADDRESS . ' WHERE id = ?')
            ->execute([mb_substr($error, 0, 500), $job->id]);
    }

    public function recoverExpired(): int
    {
        $stmt = $this->connection()->prepare(
            "UPDATE jobs SET status = 'queued', locked_until = NULL, run_after = NOW()
              WHERE status = 'running' AND locked_until < NOW()"
        );
        $stmt->execute();

        return $stmt->rowCount();
    }

    /** True when a job of this type is waiting or running, or was created within the last $withinHours hours. */
    public function isScheduled(JobType $type, int $withinHours = 6): bool
    {
        $stmt = $this->connection()->prepare(
            "SELECT 1 FROM jobs
              WHERE type = ? AND (status IN ('queued', 'running') OR created_at > NOW() - INTERVAL ? HOUR)
              LIMIT 1"
        );
        $stmt->execute([$type->value, max(1, $withinHours)]);

        return $stmt->fetchColumn() !== false;
    }

    /** Deletes finished jobs older than the given number of days. Returns the number of rows removed. */
    public function purgeDone(int $olderThanDays): int
    {
        $stmt = $this->connection()->prepare(
            "DELETE FROM jobs WHERE status = 'done' AND updated_at < NOW() - INTERVAL ? DAY"
        );
        $stmt->execute([max(1, $olderThanDays)]);

        return $stmt->rowCount();
    }

    /** @return array<string, mixed>|null null when the stored JSON is invalid */
    private function decodePayload(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return [];
        }
        try {
            $decoded = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
