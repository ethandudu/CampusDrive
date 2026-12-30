<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../utils/display.php';

final class DisplayTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testDyslexicModeIsOffByDefault(): void
    {
        $this->assertSame('', displayStylesheet());
        $_SESSION['dyslexic_mode'] = true;
        $this->assertStringContainsString('/assets/css/dyslexic.css', displayStylesheet());
    }

    public function testDatesAreShownInParisTimeByDefault(): void
    {
        $this->assertSame('15/01/2026 13:00', displayDate('2026-01-15 12:00:00'));
        $this->assertSame('15/07/2026 14:00', displayDate('2026-07-15 12:00:00'));
        $this->assertSame('01/01/2027', displayDate('2026-12-31 23:30:00', 'd/m/Y'));
    }

    public function testDatesAreShownInTheTimeZoneOfTheAccount(): void
    {
        $_SESSION['time_zone'] = 'Indian/Reunion';
        $this->assertSame('15/01/2026 16:00', displayDate('2026-01-15 12:00:00'));
        $_SESSION['time_zone'] = 'Nowhere/Unknown';
        $this->assertSame('15/01/2026 13:00', displayDate('2026-01-15 12:00:00'));
    }

    public function testEveryPageLoadsTheDisplayStylesheetLast(): void
    {
        $pages = array_filter(glob(__DIR__ . '/../../*.php'), static fn (string $file): bool => str_contains(file_get_contents($file), '</head>'));
        $this->assertNotEmpty($pages);
        foreach ($pages as $page) {
            $this->assertMatchesRegularExpression('/<\?= displayStylesheet\(\) \?>\s*<\/head>/', file_get_contents($page), basename($page));
        }
    }

    public function testTheStylesheetPointsToTheFont(): void
    {
        $css = __DIR__ . '/../../assets/css/';
        $this->assertSame(1, preg_match('/url\("([^"]+)"\)/', file_get_contents($css . 'dyslexic.css'), $match));
        $this->assertFileExists($css . $match[1]);
    }
}
