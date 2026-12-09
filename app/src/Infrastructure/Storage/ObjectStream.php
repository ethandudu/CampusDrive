<?php

namespace CampusDrive\Infrastructure\Storage;

/**
 * A readable object body. $contentLength is the number of bytes the stream will yield
 * (the range length for a partial read), $totalSize the size of the whole object.
 */
final readonly class ObjectStream
{
    /** @param resource $stream */
    public function __construct(
        public mixed $stream,
        public int $contentLength,
        public int $totalSize,
        public ?string $contentType = null,
        public ?ByteRange $range = null,
    ) {
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }
}
