<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../utils/emailTemplates/welcome.php';
require_once __DIR__ . '/../../utils/emailTemplates/join_request_received.php';
require_once __DIR__ . '/../../utils/emailTemplates/join_request_accepted.php';
require_once __DIR__ . '/../../utils/emailTemplates/join_request_declined.php';
require_once __DIR__ . '/../../utils/emailTemplates/inactive_account_warning.php';

final class XssProtectionTest extends TestCase
{
    public function testWelcomeEmailEscapesTheEmailAddress(): void
    {
        $email = '"<img src=x onerror=alert(1)>"@example.com';

        $body = welcomeEmailTemplate($email)['body'];

        $this->assertStringNotContainsString('<img src=x', $body);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $body);
    }

    public function testJoinRequestEmailsEscapeNamesAddressesAndMessages(): void
    {
        $bodies = [
            joinRequestReceivedEmailTemplate('<b>Promo</b>', '<i>x</i>@example.com', 'https://campus.test/ambassador.php?promotion=1&a="b"')['body'],
            joinRequestAcceptedEmailTemplate('<b>Promo</b>', 'https://campus.test/student.php?promotion=1')['body'],
            joinRequestDeclinedEmailTemplate('<b>Promo</b>', "<script>alert(1)</script>\nSecond line", 7)['body'],
        ];
        foreach ($bodies as $body) {
            $this->assertStringContainsString('&lt;b&gt;Promo&lt;/b&gt;', $body);
            $this->assertStringNotContainsString('<b>Promo</b>', $body);
        }
        $this->assertStringContainsString('&lt;i&gt;x&lt;/i&gt;@example.com', $bodies[0]);
        $this->assertStringContainsString('promotion=1&amp;a=&quot;b&quot;', $bodies[0]);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;<br />', $bodies[2]);
        $this->assertStringContainsString('dans 7 jours', $bodies[2]);
        $this->assertStringNotContainsString('Message de l’ambassadeur', joinRequestDeclinedEmailTemplate('Promo', '  ', 7)['body']);
    }

    public function testInactivityWarningShowsTheDateAndEscapesTheLink(): void
    {
        $body = inactiveAccountWarningEmailTemplate('2027-02-01', 'https://campus.test/login.php?a="b"')['body'];
        $this->assertStringContainsString('01/02/2027', $body);
        $this->assertStringContainsString('2027-02-01', $body);
        $this->assertStringContainsString('login.php?a=&quot;b&quot;', $body);
    }

    public function testEmailLayoutIncludesTheEmbeddedCampusDriveLogoAtTheTop(): void
    {
        $body = welcomeEmailTemplate('student@example.com')['body'];

        $this->assertStringContainsString('<img src="cid:campusdrive-logo" alt="CampusDrive"', $body);
    }

    public function testEmbeddedCampusDriveLogoUsesAnEmailCompatiblePng(): void
    {
        $logoPath = __DIR__ . '/../../assets/img/campusdrivewhite.png';
        $mailer = file_get_contents(__DIR__ . '/../../utils/mail.php');

        $this->assertFileExists($logoPath);
        $this->assertSame('image/png', (new \finfo(FILEINFO_MIME_TYPE))->file($logoPath));
        $this->assertNotFalse($mailer);
        $this->assertStringContainsString('campusdrivewhite.png', $mailer);
        $this->assertStringContainsString("'image/png'", $mailer);
    }

    public function testAmbassadorPageOnlyTranslatesWhitelistedQueryParameters(): void
    {
        $contents = file_get_contents(__DIR__ . '/../../ambassador.php');
        $this->assertNotFalse($contents);

        $this->assertStringContainsString('in_array($_GET[\'error\'], $allowedErrorKeys, true)', $contents);
        $this->assertStringContainsString('in_array($_GET[\'success\'], $allowedSuccessKeys, true)', $contents);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function folderBrowserPageProvider(): array
    {
        return [
            'student.php' => [__DIR__ . '/../../student.php'],
            'ambassador.php' => [__DIR__ . '/../../ambassador.php'],
        ];
    }

    /**
     * @dataProvider folderBrowserPageProvider
     */
    public function testFileNamesAreEscapedBeforeBeingInjectedIntoInnerHtml(string $file): void
    {
        $contents = file_get_contents($file);
        $this->assertNotFalse($contents);

        $this->assertStringNotContainsString('${file.original_name}', $contents);
        $this->assertStringContainsString('${escapeHtml(file.original_name)}', $contents);
        $this->assertDoesNotMatchRegularExpression('/onclick="(openFolder|deleteFolder|deleteFile)\(\'\$\{/', $contents);
    }
}
