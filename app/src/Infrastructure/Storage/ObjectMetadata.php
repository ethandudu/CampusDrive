<?php

namespace CampusDrive\Infrastructure\Storage;

use DateTimeImmutable;

final readonly class ObjectMetadata
{
    public function __construct(
        public int $size,
        public ?string $contentType = null,
        public ?string $etag = null,
        public ?DateTimeImmutable $lastModified = null,
    ) {
    }
}
