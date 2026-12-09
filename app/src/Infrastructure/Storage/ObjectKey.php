<?php

namespace CampusDrive\Infrastructure\Storage;

use InvalidArgumentException;

/** Builds and validates object keys so a key can never contain path tricks. */
final class ObjectKey
{
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D';
    private const STORED_NAME = '/\Afile_[0-9a-f]{32}\.[a-z0-9]{1,8}\z/D';

    private function __construct()
    {
    }

    /** Key layout: "<promotion_id>/<stored_name>" (a promotion can later be removed by prefix). */
    public static function forFile(string $promotionId, string $storedName): string
    {
        if (preg_match(self::UUID, $promotionId) !== 1) {
            throw new InvalidArgumentException('Invalid promotion id for an object key.');
        }
        if (preg_match(self::STORED_NAME, $storedName) !== 1) {
            throw new InvalidArgumentException('Invalid stored file name for an object key.');
        }

        return $promotionId . '/' . $storedName;
    }

    public static function isValid(string $key): bool
    {
        $parts = explode('/', $key);

        return count($parts) === 2
            && preg_match(self::UUID, $parts[0]) === 1
            && preg_match(self::STORED_NAME, $parts[1]) === 1;
    }
}
