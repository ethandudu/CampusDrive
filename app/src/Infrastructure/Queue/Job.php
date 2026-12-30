<?php

namespace CampusDrive\Infrastructure\Queue;

final readonly class Job
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public int $id,
        public JobType $type,
        public ?string $fileId,
        public array $payload,
        public int $attempts,
    ) {
    }
}