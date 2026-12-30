<?php

namespace CampusDrive\Infrastructure\Storage;

use InvalidArgumentException;

/** A resolved, inclusive byte range (both bounds are concrete offsets inside the object). */
final readonly class ByteRange
{
    public function __construct(public int $start, public int $end)
    {
        if ($start < 0 || $end < $start) {
            throw new InvalidArgumentException('Invalid byte range.');
        }
    }

    /**
     * Parses a single-range HTTP "Range" header against the object size.
     * Returns null when the header is absent, malformed, multi-range or unsatisfiable;
     * the caller then answers 200 (malformed) or 416 (unsatisfiable) as it sees fit.
     */
    public static function parse(string $header, int $size): ?self
    {
        if ($size <= 0 || preg_match('/\Abytes=(\d*)-(\d*)\z/D', trim($header), $m) !== 1) {
            return null;
        }
        [$first, $last] = [$m[1], $m[2]];
        if ($first === '' && $last === '') {
            return null;
        }
        if ($first === '') { // suffix range: the last N bytes
            $length = (int) $last;
            if ($length <= 0) {
                return null;
            }

            return new self(max(0, $size - $length), $size - 1);
        }
        $start = (int) $first;
        $end = $last === '' ? $size - 1 : min((int) $last, $size - 1);
        if ($start >= $size || $start > $end) {
            return null;
        }

        return new self($start, $end);
    }

    public function length(): int
    {
        return $this->end - $this->start + 1;
    }

    /** Value of the "Range" header to send to the backend. */
    public function toRangeHeader(): string
    {
        return 'bytes=' . $this->start . '-' . $this->end;
    }

    /** Value of the "Content-Range" response header. */
    public function toContentRange(int $totalSize): string
    {
        return 'bytes ' . $this->start . '-' . $this->end . '/' . $totalSize;
    }
}
