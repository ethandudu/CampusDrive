<?php

namespace Tests\Support;

use CampusDrive\Infrastructure\Database\UniversityRepository;
use PDO;

/**
 * A promotion belongs to a university, found from its creator's email domain. Test accounts use
 * example.com: this makes sure a university lists it. The university is shared by the tests and kept.
 */
final class TestUniversity
{
    public static function forDomain(PDO $pdo, string $domain = 'example.com'): string
    {
        $universities = new UniversityRepository($pdo);
        return $universities->findByDomain($domain)['id']
            ?? $universities->createUniversity('Test university ' . $domain, [$domain]);
    }
}
