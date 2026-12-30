<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../utils/emails.php';

/** Each email exists in every language, with the same variables, and only speaks that language. */
final class EmailTemplatesTest extends TestCase
{
    private const DIRECTORY = __DIR__ . '/../../utils/emailTemplates/';
    private const DATA = [
        'email' => 'a@example.com', 'link' => 'https://campus.test/?a=1&b=2', 'promotion' => 'Droit & Éco', 'name' => 'Ana',
        'subject' => 'L\'accès & "le reste"', 'message' => 'Bonjour', 'fileName' => 'cours.pdf', 'date' => '2027-02-01', 'days' => 7,
        'requester' => 'b@example.com', 'code' => '123456', 'minutes' => 10, 'byAdministrator' => true, 'event' => 'enabled',
    ];

    /** @return list<string> */
    private static function names(string $language): array
    {
        return array_map(static fn(string $file): string => basename($file, '.php'), glob(self::DIRECTORY . $language . '/*.php'));
    }

    public function testEveryLanguageHasEveryTemplate(): void
    {
        $this->assertNotSame([], self::names(DEFAULT_LOCALE));
        foreach (array_keys(SUPPORTED_LOCALES) as $language) {
            $this->assertSame(self::names(DEFAULT_LOCALE), self::names($language), $language);
            $this->assertArrayHasKey($language, EMAIL_FOOTERS);
        }
        $this->assertCount(count(SUPPORTED_LOCALES), glob(self::DIRECTORY . '*', GLOB_ONLYDIR));
    }

    public function testEveryTemplateRendersInItsLanguageOnly(): void
    {
        set_error_handler(static function (int $level, string $message, string $file): never {
            throw new \ErrorException(basename($file) . ': ' . $message);
        });
        try {
            foreach (self::names(DEFAULT_LOCALE) as $name) {
                foreach (array_keys(SUPPORTED_LOCALES) as $language) {
                    $email = renderEmail($name, $language, self::DATA);
                    $this->assertStringContainsString('<html lang="' . $language . '">', $email['body']);
                    $this->assertStringContainsString(EMAIL_FOOTERS[$language], $email['body']);
                    $this->assertSame(1, substr_count($email['body'], '<h2'), $name);
                    $this->assertStringNotContainsString(' / ', $email['subject'], $name);
                    $this->assertStringNotContainsString($language === 'fr' ? 'Hello,' : 'Bonjour,', $email['body'], $name);
                    $this->assertStringNotContainsString('?a=1&b=2', $email['body'], $name);
                }
                if ($name !== 'contact_notification') {
                    $this->assertNotSame(renderEmail($name, 'fr', self::DATA)['subject'], renderEmail($name, 'en', self::DATA)['subject'], $name);
                }
                // The variables listed at the top are the same in each language.
                $variables = array_map(static function (string $language) use ($name): array {
                    preg_match_all('/@var .*?(\$\w+)/', (string) file_get_contents(self::DIRECTORY . $language . '/' . $name . '.php'), $match);
                    return $match[1];
                }, array_keys(SUPPORTED_LOCALES));
                $this->assertCount(1, array_unique($variables, SORT_REGULAR), $name);
            }
        } finally {
            restore_error_handler();
        }
    }

    public function testEverySecurityEventHasAText(): void
    {
        foreach (['enabled', 'replaced', 'disabled', 'passkey_added', 'passkey_deleted', 'recovery_used', 'recovery_renewed', 'reset'] as $event) {
            $this->assertNotSame(renderEmail('mfa_changed', 'fr', ['event' => $event]), renderEmail('mfa_changed', 'en', ['event' => $event]));
        }
    }

    public function testTheSubjectIsPlainTextAndAnUnknownLanguageFallsBack(): void
    {
        $this->assertSame('[CampusDrive] L\'accès & "le reste"', renderEmail('contact_notification', 'fr', self::DATA)['subject']);
        $this->assertSame(renderEmail('password_changed', DEFAULT_LOCALE), renderEmail('password_changed', '../x'));
    }

    public function testNothingIsSentToADeletedAccount(): void
    {
        $this->assertFalse(sendUserEmail(null, 'password_changed'));
    }
}
