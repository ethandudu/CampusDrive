<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Queue\DatabaseJobQueue;
use CampusDrive\Infrastructure\Queue\JobType;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Runs against the real MariaDB schema from init.sql (skipped when no database is reachable),
 * because job reservation relies on FOR UPDATE SKIP LOCKED.
 */
final class DatabaseJobQueueTest extends TestCase
{
    private PDO $pdo;
    private DatabaseJobQueue $queue;

    protected function setUp(): void
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = (int) (getenv('DB_PORT') ?: 3306);
        $socket = @fsockopen($host, $port, $errno, $errstr, 1);
        if ($socket === false) {
            $this->markTestSkipped("Database not reachable at {$host}:{$port} ({$errstr})");
        }
        fclose($socket);

        $this->pdo = DatabaseConnection::getConnection();
        $this->pdo->exec('DELETE FROM jobs');
        $this->queue = new DatabaseJobQueue($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec('DELETE FROM jobs');
        }
    }

    public function testJobsAreReservedInOrderWithTheirPayload(): void
    {
        $first = $this->queue->enqueue(JobType::Scan, null, ['key' => 'a']);
        $this->queue->enqueue(JobType::DeleteObject, null, ['area' => 'files', 'key' => 'b']);

        $job = $this->queue->reserve();

        $this->assertSame($first, $job->id);
        $this->assertSame(JobType::Scan, $job->type);
        $this->assertSame(['key' => 'a'], $job->payload);
        $this->assertSame(1, $job->attempts);
        $this->assertSame(JobType::DeleteObject, $this->queue->reserve()->type);
        $this->assertNull($this->queue->reserve());
    }

    public function testAPasswordResetGoesFirstAndItsAddressIsErasedAtTheEnd(): void
    {
        $scan = $this->queue->enqueue(JobType::Scan, null, ['key' => 'a']);
        $payload = fn(int $id): mixed => $this->pdo->query("SELECT payload FROM jobs WHERE id = $id")->fetchColumn();
        foreach (['complete', 'fail'] as $end) {
            $id = $this->queue->enqueue(JobType::PasswordReset, null, ['email' => 'a@example.com']);
            $job = $this->queue->reserve();
            $this->assertSame($id, $job->id);
            $this->queue->release($job, 0, 'mail server down');
            $this->assertSame(['email' => 'a@example.com'], $this->queue->reserve()->payload, 'kept for the next try');
            $end === 'complete' ? $this->queue->complete($job) : $this->queue->fail($job, 'bad');
            $this->assertNull($payload($id));
        }
        $this->queue->fail($this->queue->reserve(), 'bad');
        $this->assertNotNull($payload($scan));
    }

    public function testDelayedJobIsNotDueYet(): void
    {
        $this->queue->enqueue(JobType::Cleanup, null, [], 3600);

        $this->assertNull($this->queue->reserve());
    }

    public function testReleaseRequeuesAndCompleteFinishes(): void
    {
        $id = $this->queue->enqueue(JobType::Scan);
        $job = $this->queue->reserve();

        $this->queue->release($job, 0, 'clamd down');
        $again = $this->queue->reserve();
        $this->assertSame($id, $again->id);
        $this->assertSame(2, $again->attempts);

        $this->queue->complete($again);
        $this->assertSame('done', $this->pdo->query("SELECT status FROM jobs WHERE id = $id")->fetchColumn());
        $this->assertNull($this->queue->reserve());
    }

    public function testFailIsFinal(): void
    {
        $id = $this->queue->enqueue(JobType::Scan);
        $this->queue->fail($this->queue->reserve(), 'bad');

        $this->assertSame('failed', $this->pdo->query("SELECT status FROM jobs WHERE id = $id")->fetchColumn());
        $this->assertNull($this->queue->reserve());
    }

    public function testExpiredLockIsRecovered(): void
    {
        $id = $this->queue->enqueue(JobType::Scan);
        $this->queue->reserve(60);
        $this->assertSame(0, $this->queue->recoverExpired());

        $this->pdo->exec("UPDATE jobs SET locked_until = NOW() - INTERVAL 1 MINUTE WHERE id = $id");
        $this->assertSame(1, $this->queue->recoverExpired());
        $this->assertSame($id, $this->queue->reserve()->id);
    }

    public function testJobWithUnknownTypeIsFailedAndSkipped(): void
    {
        $this->pdo->exec("INSERT INTO jobs (type) VALUES ('nope')");
        $good = $this->queue->enqueue(JobType::Cleanup);

        $this->assertSame($good, $this->queue->reserve()->id);
    }

    public function testEnqueueJoinsTheCallersTransaction(): void
    {
        $this->pdo->beginTransaction();
        $this->queue->enqueue(JobType::Scan);
        $this->pdo->rollBack();

        $this->assertNull($this->queue->reserve());
    }

    public function testIsScheduledAvoidsDuplicateCleanups(): void
    {
        $this->assertFalse($this->queue->isScheduled(JobType::Cleanup, 6));
        $this->queue->enqueue(JobType::Cleanup);
        $this->assertTrue($this->queue->isScheduled(JobType::Cleanup, 6));
    }
}
