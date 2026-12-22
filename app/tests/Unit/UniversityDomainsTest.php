<?php

namespace Tests\Unit;

use CampusDrive\Infrastructure\Database\UniversityRepository;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class UniversityDomainsTest extends TestCase
{
    public function testDomainsAreLowercasedTrimmedAndStrippedOfTheAtSign(): void
    {
        $this->assertSame('etu.univ-amu.fr', UniversityRepository::normalizeDomain('  @ETU.Univ-AMU.fr '));
    }

    public function testInvalidDomainsAreRejected(): void
    {
        foreach (['', 'localhost', 'univ,fr', 'a b.fr', '-univ.fr', 'univ-.fr', 'univ..fr', 'user@univ.fr', 'univ.fr/'] as $domain) {
            $this->assertNull(UniversityRepository::normalizeDomain($domain), $domain);
        }
    }

    public function testListsAreSplitDeduplicatedAndSorted(): void
    {
        $this->assertSame(
            ['etu.univ-cotedazur.fr', 'univ-cotedazur.fr'],
            UniversityRepository::normalizeDomains("univ-cotedazur.fr, ETU.univ-cotedazur.fr\nuniv-cotedazur.fr")
        );
        $this->assertSame([], UniversityRepository::normalizeDomains(' , '));
    }

    public function testAListWithAnInvalidDomainIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_university_domain');
        UniversityRepository::normalizeDomains(['univ.fr', 'not a domain']);
    }

    public function testEmailDomain(): void
    {
        $this->assertSame('etu.univ-amu.fr', UniversityRepository::emailDomain('Jane.Doe@Etu.Univ-Amu.fr'));
        $this->assertNull(UniversityRepository::emailDomain('no-at-sign'));
    }
}
