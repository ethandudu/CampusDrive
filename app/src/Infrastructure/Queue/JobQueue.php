<?php

namespace CampusDrive\Infrastructure\Queue;

/**
 * Database-backed job queue (table "jobs", reservation with FOR UPDATE SKIP LOCKED).
 *
 * enqueue() uses the shared PDO connection and does not open its own transaction, so a caller that
 * already started one (e.g. insert the files row and its scan job, or delete rows and their
 * delete_object jobs) gets both or neither.
 */
interface JobQueue
{
    /**
     * @param array<string, mixed> $payload JSON-encodable; must not contain file contents or user file names
     * @return int the new job id
     */
    public function enqueue(JobType $type, ?string $fileId = null, array $payload = [], int $delaySeconds = 0): int;

    /**
     * Atomically reserves the next due job and locks it for $lockSeconds (increments its attempts).
     * Returns null when nothing is due.
     */
    public function reserve(int $lockSeconds = 600): ?Job;

    /** Marks a reserved job as done. */
    public function complete(Job $job): void;

    /** Puts a reserved job back in the queue to run again after $retryAfterSeconds. */
    public function release(Job $job, int $retryAfterSeconds, string $error): void;

    /** Marks a reserved job as permanently failed (never retried). */
    public function fail(Job $job, string $error): void;

    /**
     * Requeues jobs left "running" past their lock (worker crashed). Returns how many were requeued.
     */
    public function recoverExpired(): int;
}
