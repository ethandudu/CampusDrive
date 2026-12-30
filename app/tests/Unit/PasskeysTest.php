<?php

namespace Tests\Unit;

use CampusDrive\Infrastructure\Security\Passkeys;
use PHPUnit\Framework\TestCase;
use Tests\Support\SoftwarePasskey;

final class PasskeysTest extends TestCase
{
    private const USER = '3f2b8c1e-0000-4000-8000-000000000001';

    public function testAPasskeyIsCreatedThenSignsIn(): void
    {
        [$passkeys, $device, $passkey] = $this->registered('https://campus.example');
        $challenge = random_bytes(32);
        $options = $passkeys->requestOptions($challenge, [$passkey]);
        $this->assertSame('campus.example', json_decode($options, true)['rpId']);

        $answer = $device->get($options);
        $used = $passkeys->verify($answer, $challenge, self::USER, [$passkey]);
        $this->assertNotNull($used);
        $this->assertSame(Passkeys::identify($passkey), Passkeys::identify($used));

        // Another challenge, another account, a passkey that was deleted.
        $this->assertNull($passkeys->verify($answer, random_bytes(32), self::USER, [$passkey]));
        $this->assertNull($passkeys->verify($answer, '', self::USER, [$passkey]));
        $this->assertNull($passkeys->verify($answer, $challenge, '3f2b8c1e-0000-4000-8000-000000000002', [$passkey]));
        $this->assertNull($passkeys->verify($answer, $challenge, self::USER, []));
        // A copy of the device: its counter is behind.
        $device->counter = 0;
        $this->assertNull($passkeys->verify($device->get($options), $challenge, self::USER, [$used]));
        // An altered signature.
        $altered = json_decode($device->get($options), true);
        $altered['response']['signature'] = json_decode($device->get($options), true)['response']['signature'];
        $this->assertNull($passkeys->verify((string) json_encode($altered), $challenge, self::USER, [$passkey]));
    }

    public function testAnotherSiteCannotUseOrCreateAPasskey(): void
    {
        [$passkeys, $known, $passkey] = $this->registered('https://campus.example');
        $challenge = random_bytes(32);
        foreach (['https://campus.example.evil.test', 'https://sub.campus.example', 'http://campus.example', 'https://campus.example:8443'] as $origin) {
            $device = new SoftwarePasskey($origin);
            $this->assertNull($passkeys->register($device->create($passkeys->creationOptions($challenge, self::USER, 'a@b.c', [])), $challenge, self::USER, 'a@b.c', []), $origin);
            // Even the right passkey, if a copy of the site asked for it.
            $known->origin = $origin;
            $this->assertNull($passkeys->verify($known->get($passkeys->requestOptions($challenge, [$passkey])), $challenge, self::USER, [$passkey]), $origin);
        }
        $known->origin = 'https://campus.example';
        $this->assertNotNull($passkeys->verify($known->get($passkeys->requestOptions($challenge, [$passkey])), $challenge, self::USER, [$passkey]));
    }

    public function testWithoutThePasswordTheDeviceMustCheckWhoUsesIt(): void
    {
        [$passkeys, $device, $passkey] = $this->registered('https://campus.example');
        $challenge = random_bytes(32);
        $options = $passkeys->requestOptions($challenge, []);
        $this->assertSame('required', json_decode($options, true)['userVerification']);
        $answer = $device->get($options);
        $this->assertSame(Passkeys::identify($passkey), Passkeys::identifyAnswer($answer));
        $this->assertNotNull($passkeys->verify($answer, $challenge, self::USER, [$passkey], true));

        $device->verifiesUser = false;
        $answer = $device->get($options);
        $this->assertNull($passkeys->verify($answer, $challenge, self::USER, [$passkey], true));
        $this->assertNotNull($passkeys->verify($answer, $challenge, self::USER, [$passkey]), 'enough after the password');
        foreach (['', '{}', 'null', '"x"', '{"rawId":["a"]}', str_repeat('a', 30000)] as $response) {
            $this->assertSame(hash('sha256', ''), Passkeys::identifyAnswer($response));
        }
    }

    public function testAnythingElseIsRefused(): void
    {
        [$passkeys, $device, $passkey] = $this->registered('http://localhost:8080');
        $challenge = random_bytes(32);
        $creation = $device->create($passkeys->creationOptions($challenge, self::USER, 'a@b.c', []));
        foreach (['', '{}', 'null', '[]', '"x"', '{"id":"a","rawId":"a","type":"public-key","response":{}}', str_repeat('a', 30000), $creation] as $response) {
            $this->assertNull($passkeys->verify($response, $challenge, self::USER, [$passkey]));
        }
        $this->assertNull($passkeys->register($device->get($passkeys->requestOptions($challenge, [])), $challenge, self::USER, 'a@b.c', []));
    }

    /** @return array{Passkeys, SoftwarePasskey, string} */
    private function registered(string $site): array
    {
        $passkeys = new Passkeys($site . '/');
        $device = new SoftwarePasskey($site);
        $challenge = random_bytes(32);
        $passkey = $passkeys->register($device->create($passkeys->creationOptions($challenge, self::USER, 'a@b.c', [])), $challenge, self::USER, 'a@b.c', []);
        $this->assertNotNull($passkey);
        // A device that already holds one is told so.
        $this->assertCount(1, json_decode($passkeys->creationOptions($challenge, self::USER, 'a@b.c', [$passkey]), true)['excludeCredentials']);
        return [$passkeys, $device, $passkey];
    }
}
