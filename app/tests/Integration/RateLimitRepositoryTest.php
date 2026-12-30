<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\RateLimitRepository;
use CampusDrive\Infrastructure\Security\ClientIpResolver;
use PHPUnit\Framework\TestCase;

final class RateLimitRepositoryTest extends TestCase
{
    private RateLimitRepository $limits;
    private string $subject;

    protected function setUp(): void
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = (int) (getenv('DB_PORT') ?: 3306);
        $socket = @fsockopen($host, $port, $errno, $errstr, 1);
        if ($socket === false) {
            $this->markTestSkipped("Database not reachable at {$host}:{$port} ({$errstr})");
        }
        fclose($socket);
        $this->limits = new RateLimitRepository(DatabaseConnection::getConnection());
        $this->subject = 'limit_' . bin2hex(random_bytes(6)) . '@example.com';
    }

    protected function tearDown(): void
    {
        if (isset($this->limits)) {
            $this->limits->clear('test', $this->subject);
            $this->limits->clear('other', $this->subject);
        }
    }

    public function testAttemptsAreCountedPerNameAndSubject(): void
    {
        $this->assertSame(0, $this->limits->count('test', $this->subject));
        $this->assertSame(1, $this->limits->hit('test', $this->subject, 60));
        $this->assertSame(2, $this->limits->hit('test', ' ' . strtoupper($this->subject), 60));
        $this->assertSame(1, $this->limits->hit('other', $this->subject, 60));

        $this->limits->release('test', $this->subject);
        $this->assertSame(1, $this->limits->count('test', $this->subject));
        $this->limits->clear('test', $this->subject);
        $this->limits->release('test', $this->subject);
        $this->assertSame(0, $this->limits->count('test', $this->subject));
    }

    public function testAPeriodThatEndedStartsAgainFromOne(): void
    {
        $this->limits->hit('test', $this->subject, -1);
        $this->assertSame(0, $this->limits->count('test', $this->subject));
        $this->assertSame(1, $this->limits->hit('test', $this->subject, 60));
        $this->assertSame(2, $this->limits->hit('test', $this->subject, 60));
    }

    public function testAnIpv6NetworkIsItsPrefix(): void
    {
        $this->assertSame('192.0.2.7', ClientIpResolver::network('192.0.2.7'));
        $this->assertSame('2001:db8:1:2::/64', ClientIpResolver::network('2001:db8:1:2:aaaa:bbbb:cccc:dddd'));
        $this->assertSame(ClientIpResolver::network('2001:db8:1:2::1'), ClientIpResolver::network('2001:db8:1:2:ffff::9'));
    }
}
