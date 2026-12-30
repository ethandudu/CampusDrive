<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\UserRepository;
use CampusDrive\Infrastructure\Queue\Job;
use CampusDrive\Infrastructure\Queue\JobType;
use CampusDrive\Infrastructure\Queue\PasswordResetJobHandler;
use CampusDrive\Infrastructure\Queue\PermanentJobException;
use CampusDrive\Infrastructure\Queue\RetryableJobException;
use PHPUnit\Framework\TestCase;

final class PasswordResetJobHandlerTest extends TestCase
{
    private UserRepository $users;
    private string $email;
    private string $userId;
    /** @var list<array{string, string}> address and token of each email */
    private array $sent = [];
    private bool $mailWorks = true;
    private PasswordResetJobHandler $handler;

    protected function setUp(): void
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $socket = @fsockopen($host, (int) (getenv('DB_PORT') ?: 3306), $errno, $errstr, 1);
        if ($socket === false) {
            $this->markTestSkipped("Database not reachable at {$host} ({$errstr})");
        }
        fclose($socket);
        $this->users = new UserRepository(DatabaseConnection::getConnection());
        $this->email = 'reset_' . bin2hex(random_bytes(6)) . '@example.com';
        $this->userId = $this->users->createUser($this->email, password_hash('Secret123!', PASSWORD_DEFAULT), emailVerified: true)['id'];
        $this->handler = new PasswordResetJobHandler($this->users, function (array $user, string $token): bool {
            $this->sent[] = [$user['email'], $token];
            return $this->mailWorks;
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->userId)) {
            $this->users->deleteUser($this->userId);
        }
    }

    private function job(array $payload, int $attempts = 1): Job
    {
        return new Job(1, JobType::PasswordReset, null, $payload, $attempts);
    }

    public function testTheLinkSentSetsANewPassword(): void
    {
        $this->handler->handle($this->job(['email' => strtoupper($this->email)]));
        $this->assertCount(1, $this->sent);
        $this->assertSame($this->email, $this->sent[0][0]);
        $this->assertTrue($this->users->resetPasswordWithToken(hash('sha256', $this->sent[0][1]), 'Another123!'));
        $this->assertNotNull($this->users->loginUser($this->email, 'Another123!'));
    }

    public function testNothingIsSentWithoutAnAccount(): void
    {
        $this->handler->handle($this->job(['email' => 'nobody@example.com']));
        $this->handler->handle($this->job([]));
        $this->assertSame([], $this->sent);
    }

    public function testAMailFailureIsRetriedForAWhileWithANewLink(): void
    {
        $this->mailWorks = false;
        for ($attempt = 1; $attempt <= PasswordResetJobHandler::MAX_ATTEMPTS; $attempt++) {
            try {
                $this->handler->handle($this->job(['email' => $this->email], $attempt));
                $this->fail('The failure went unnoticed.');
            } catch (RetryableJobException|PermanentJobException $e) {
                $this->assertSame($attempt === PasswordResetJobHandler::MAX_ATTEMPTS, $e instanceof PermanentJobException);
                $this->assertStringNotContainsString($this->email, $e->getMessage(), 'kept in the jobs table');
            }
        }
        $this->mailWorks = true;
        $this->handler->handle($this->job(['email' => $this->email], 2));
        $this->assertFalse($this->users->resetPasswordWithToken(hash('sha256', $this->sent[0][1]), 'Another123!'));
        $this->assertTrue($this->users->resetPasswordWithToken(hash('sha256', end($this->sent)[1]), 'Another123!'));
    }
}
