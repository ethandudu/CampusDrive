<?php

namespace CampusDrive\Infrastructure\Queue;

use CampusDrive\Infrastructure\Database\UserRepository;

/**
 * Emails a link to choose a new password. The page that asks for it (forgot_password.php) does not know whether the
 * address has an account. The link is created here, so that the queue never holds it.
 */
final class PasswordResetJobHandler implements JobHandler
{
    public const LINK_LIFETIME = 3600;
    /** About a quarter of an hour with DeleteObjectJobHandler::backoff(): later, the person has asked again. */
    public const MAX_ATTEMPTS = 6;

    /** @param \Closure(array<string, mixed>, string): bool $send emails the account the link holding this token */
    public function __construct(private readonly UserRepository $users, private readonly \Closure $send)
    {
    }

    public function type(): JobType
    {
        return JobType::PasswordReset;
    }

    public function handle(Job $job): void
    {
        $userId = $this->users->findIdByEmail((string) ($job->payload['email'] ?? ''));
        if ($userId === null) {
            return;
        }
        $token = bin2hex(random_bytes(32));
        if ($this->users->createPasswordResetTokenForUser($userId, hash('sha256', $token), time() + self::LINK_LIFETIME) === null) {
            return; // deleted in the meantime
        }
        if (($this->send)($this->users->getUserDetails($userId), $token)) {
            return;
        }
        if ($job->attempts >= self::MAX_ATTEMPTS) {
            throw new PermanentJobException('The email could not be sent.');
        }
        throw new RetryableJobException('The email could not be sent.', DeleteObjectJobHandler::backoff($job->attempts));
    }
}
