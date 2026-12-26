<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** config.php defines constants: each set of variables is read in its own process. No email is sent. */
final class MailSettingsTest extends TestCase
{
    /**
     * @param array<string, string> $settings
     * @param array{0: int, 1: string, 2: bool, 3: bool, 4: string} $expected port, encryption, automatic TLS, authentication, user name
     */
    #[DataProvider('accepted')]
    public function testTheServerIsReachedAsConfigured(array $settings, array $expected): void
    {
        $this->assertSame($expected, json_decode($this->mailer($settings), true));
    }

    /** @return array<string, array{array<string, string>, array{int, string, bool, bool, string}}> */
    public static function accepted(): array
    {
        return [
            'nothing set: as before the variables existed' => [[], [587, 'tls', true, true, 'user']],
            'empty, as sent by docker-compose.yaml' => [['MAIL_PORT' => '', 'MAIL_ENCRYPTION' => '', 'MAIL_AUTH' => ''], [587, 'tls', true, true, 'user']],
            'ssl' => [['MAIL_ENCRYPTION' => 'ssl'], [465, 'ssl', true, true, 'user']],
            'another port' => [['MAIL_PORT' => '2525'], [2525, 'tls', true, true, 'user']],
            'local server without password' => [['MAIL_ENCRYPTION' => 'none', 'MAIL_AUTH' => 'false'], [25, '', false, false, '']],
        ];
    }

    #[DataProvider('refused')]
    public function testAnInvalidValueIsRefused(string $name, string $value): void
    {
        $this->assertStringContainsString($name . ' must be', $this->mailer([$name => $value]));
    }

    /** @return list<array{string, string}> */
    public static function refused(): array
    {
        return [['MAIL_PORT', '0'], ['MAIL_PORT', '65536'], ['MAIL_PORT', 'smtp'], ['MAIL_ENCRYPTION', 'tls'], ['MAIL_AUTH', 'maybe']];
    }

    /** @param array<string, string> $settings */
    private function mailer(array $settings): string
    {
        $code = 'try { require $argv[1]; $m = (fn() => $this->mail)->call(new Mailer());'
            . ' echo json_encode([$m->Port, $m->SMTPSecure, $m->SMTPAutoTLS, $m->SMTPAuth, $m->Username]); } catch (RuntimeException $e) { echo $e->getMessage(); }';
        $process = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 2) . '/utils/mail.php'], [1 => ['pipe', 'w']], $pipes, null, $settings + [
            'MYSQL_DATABASE' => 'x', 'MYSQL_USER' => 'x', 'MYSQL_PASSWORD' => 'x', 'MAIL_HOST' => 'x', 'MAIL_USERNAME' => 'user',
            'MAIL_PASSWORD' => 'x', 'MAIL_FROM' => 'a@example.com',
        ]);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        proc_close($process);
        return $output;
    }
}
