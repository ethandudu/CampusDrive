<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../utils/storage.php';

final class StorageLimitTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testSizesAreReadable(): void
    {
        $megabyte = 1024 * 1024;
        $this->assertSame('0 Mo', formatStorage(0));
        $this->assertSame('0,1 Mo', formatStorage(1));
        $this->assertSame('340 Mo', formatStorage(340 * $megabyte));
        $this->assertSame('1 Go', formatStorage(1024 * $megabyte));
        $this->assertSame('1,5 Go', formatStorage(1536 * $megabyte));
        $this->assertSame('340 Mo sur 1 Go', storageUsage(340 * $megabyte, 1024 * $megabyte));
        $this->assertSame('340 Mo', storageUsage(340 * $megabyte, null));
        $_SESSION['locale'] = 'en';
        $this->assertSame('1.5 GB', formatStorage(1536 * $megabyte));
    }

    /** config.php defines constants: each value is read in its own process. */
    #[DataProvider('settings')]
    public function testTheLimitIsReadFromTheEnvironment(string $value, string $expected): void
    {
        $code = 'try { require $argv[1]; require $argv[2]; echo json_encode(promotionStorageLimit()); } catch (RuntimeException $e) { echo $e->getMessage(); }';
        $utils = dirname(__DIR__, 2) . '/utils/';
        $process = proc_open([PHP_BINARY, '-r', $code, '--', $utils . 'config.php', $utils . 'storage.php'], [1 => ['pipe', 'w']], $pipes, null, [
            'MYSQL_DATABASE' => 'x', 'MYSQL_USER' => 'x', 'MYSQL_PASSWORD' => 'x', 'MAIL_HOST' => 'x', 'MAIL_USERNAME' => 'x',
            'MAIL_PASSWORD' => 'x', 'MAIL_FROM' => 'x', 'PROMOTION_STORAGE_LIMIT_MB' => $value,
        ]);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        proc_close($process);
        $this->assertStringContainsString($expected, $output);
    }

    /** @return array<string, array{string, string}> */
    public static function settings(): array
    {
        $refused = 'PROMOTION_STORAGE_LIMIT_MB must be';
        return [
            'empty: no limit' => ['', 'null'],
            'one gigabyte' => ['1024', '1073741824'],
            'zero' => ['0', $refused],
            'negative' => ['-5', $refused],
            'with a unit' => ['1GB', $refused],
        ];
    }
}
