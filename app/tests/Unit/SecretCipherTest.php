<?php

namespace Tests\Unit;

use CampusDrive\Infrastructure\Security\SecretCipher;
use PHPUnit\Framework\TestCase;

final class SecretCipherTest extends TestCase
{
    public function testOnlyTheSameKeyAndContextReadASecret(): void
    {
        $cipher = new SecretCipher(str_repeat('ab', 32));
        $encrypted = $cipher->encrypt('SECRET', 'totp:1');

        $this->assertStringNotContainsString('SECRET', (string) base64_decode($encrypted));
        $this->assertNotSame($encrypted, $cipher->encrypt('SECRET', 'totp:1'));
        $this->assertSame('SECRET', $cipher->decrypt($encrypted, 'totp:1'));
        foreach ([[new SecretCipher(str_repeat('cd', 32)), $encrypted, 'totp:1'], [$cipher, $encrypted, 'totp:2'], [$cipher, 'x' . $encrypted, 'totp:1'], [$cipher, '', 'totp:1']] as [$other, $value, $context]) {
            try {
                $other->decrypt($value, $context);
                $this->fail('Decrypted');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('cannot be decrypted', $e->getMessage());
            }
        }
    }

    public function testAMissingOrShortKeyIsRefused(): void
    {
        foreach (['', 'abcd', str_repeat('zz', 32)] as $key) {
            try {
                new SecretCipher($key);
                $this->fail('Accepted');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('MFA_KEY', $e->getMessage());
            }
        }
    }
}
