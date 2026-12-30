<?php

namespace CampusDrive\Infrastructure\Queue;

use CampusDrive\Infrastructure\Storage\StorageException;
use Closure;

/** Runs jobs from a JobQueue with the handler registered for their type. */
final class Worker
{
    /** Safety net: a job that keeps asking to be retried is failed after this many attempts. */
    public const MAX_ATTEMPTS = 100;

    /** @var array<string, JobHandler> */
    private array $handlers = [];

    private int $nextRecoveryAt = 0;

    /**
     * @param list<JobHandler> $handlers
     * @param null|Closure(string): void $log
     * @param null|Closure(): int $clock returns the current Unix time (injectable for tests)
     */
    public function __construct(
        private readonly JobQueue $queue,
        array $handlers,
        private readonly ?Closure $log = null,
        private readonly ?Closure $clock = null,
        private readonly int $lockSeconds = 600,
    ) {
        foreach ($handlers as $handler) {
            $this->handlers[$handler->type()->value] = $handler;
        }
    }

    /**
     * Handles at most one job. Returns false when nothing was due.
     */
    public function runOnce(): bool
    {
        $now = $this->now();
        if ($now >= $this->nextRecoveryAt) {
            $recovered = $this->queue->recoverExpired();
            if ($recovered > 0) {
                $this->say("Requeued {$recovered} expired job(s).");
            }
            $this->nextRecoveryAt = $now + 60;
        }

        $job = $this->queue->reserve($this->lockSeconds);
        if ($job === null) {
            return false;
        }

        $handler = $this->handlers[$job->type->value] ?? null;
        if ($handler === null) {
            $this->queue->fail($job, 'No handler for this job type.');
            $this->say("Job {$job->id} ({$job->type->value}) has no handler.");

            return true;
        }

        try {
            $handler->handle($job);
            $this->queue->complete($job);
        } catch (RetryableJobException $e) {
            if ($job->attempts >= self::MAX_ATTEMPTS) {
                $this->queue->fail($job, 'Too many attempts: ' . $e->getMessage());
            } else {
                $this->queue->release($job, $e->retryAfterSeconds, $e->getMessage());
            }
            $this->say("Job {$job->id} ({$job->type->value}) will retry in {$e->retryAfterSeconds}s: " . $e->getMessage());
        } catch (\PDOException | StorageException $e) {
            // Unexpected but usually temporary (deadlock, storage hiccup): retry with a growing delay.
            $delay = DeleteObjectJobHandler::backoff($job->attempts);
            if ($job->attempts >= self::MAX_ATTEMPTS) {
                $this->queue->fail($job, 'Too many attempts: ' . $e::class);
            } else {
                $this->queue->release($job, $delay, $e::class . ': ' . $e->getMessage());
            }
            $this->say("Job {$job->id} ({$job->type->value}) will retry in {$delay}s: " . $e::class);
        } catch (\Throwable $e) {
            $this->queue->fail($job, $e::class . ': ' . $e->getMessage());
            $this->say("Job {$job->id} ({$job->type->value}) failed: " . $e::class);
        }

        return true;
    }

    /**
     * Polls until $maxJobs jobs were handled or $maxSeconds elapsed, sleeping when the queue is empty.
     * The caller (Docker restart policy) starts a fresh process afterwards, which also frees memory.
     */
    public function run(int $maxJobs = 500, int $maxSeconds = 3600, int $idleSleepSeconds = 2, ?Closure $sleep = null): int
    {
        $sleep ??= static fn (int $seconds) => sleep($seconds);
        $deadline = $this->now() + $maxSeconds;
        $handled = 0;

        while ($handled < $maxJobs && $this->now() < $deadline) {
            if ($this->runOnce()) {
                $handled++;
            } else {
                $sleep($idleSleepSeconds);
            }
        }

        return $handled;
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    private function say(string $message): void
    {
        if ($this->log !== null) {
            ($this->log)($message);
        }
    }
}
