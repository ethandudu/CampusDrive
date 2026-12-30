<?php

namespace CampusDrive\Infrastructure\Queue;

use RuntimeException;

/** Temporary failure (ClamAV or S3 unavailable...): try again later. */
final class RetryableJobException extends RuntimeException
{
    /** @param int $retryAfterSeconds how long to wait before retrying */
    public function __construct(string $message, public readonly int $retryAfterSeconds = 60, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
