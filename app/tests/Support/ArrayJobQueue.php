<?php

namespace Tests\Support;

use CampusDrive\Infrastructure\Queue\Job;
use CampusDrive\Infrastructure\Queue\JobQueue;
use CampusDrive\Infrastructure\Queue\JobType;

/** JobQueue kept in memory, for tests. Delays are recorded but not applied. */
final class ArrayJobQueue implements JobQueue
{
    /** @var array<int, array{job: Job, status: string, delay: int, error: ?string}> */
    public array $jobs = [];
    public bool $failEnqueue = false;
    private int $nextId = 1;

    public function enqueue(JobType $type, ?string $fileId = null, array $payload = [], int $delaySeconds = 0): int
    {
        if ($this->failEnqueue) {
            throw new \PDOException('Simulated enqueue failure.');
        }
        $id = $this->nextId++;
        $this->jobs[$id] = ['job' => new Job($id, $type, $fileId, $payload, 0), 'status' => 'queued', 'delay' => $delaySeconds, 'error' => null];

        return $id;
    }

    public function reserve(int $lockSeconds = 600): ?Job
    {
        foreach ($this->jobs as $id => $entry) {
            if ($entry['status'] === 'queued') {
                $job = $entry['job'];
                $running = new Job($job->id, $job->type, $job->fileId, $job->payload, $job->attempts + 1);
                $this->jobs[$id]['job'] = $running;
                $this->jobs[$id]['status'] = 'running';

                return $running;
            }
        }

        return null;
    }

    public function complete(Job $job): void
    {
        $this->jobs[$job->id]['status'] = 'done';
    }

    public function release(Job $job, int $retryAfterSeconds, string $error): void
    {
        $this->jobs[$job->id]['status'] = 'queued';
        $this->jobs[$job->id]['delay'] = $retryAfterSeconds;
        $this->jobs[$job->id]['error'] = $error;
    }

    public function fail(Job $job, string $error): void
    {
        $this->jobs[$job->id]['status'] = 'failed';
        $this->jobs[$job->id]['error'] = $error;
    }

    public function recoverExpired(): int
    {
        return 0;
    }

    public function status(int $id): string
    {
        return $this->jobs[$id]['status'];
    }

    /** @return list<array<string, mixed>> payloads of the jobs of a type */
    public function payloads(JobType $type): array
    {
        $out = [];
        foreach ($this->jobs as $entry) {
            if ($entry['job']->type === $type) {
                $out[] = $entry['job']->payload;
            }
        }

        return $out;
    }
}
