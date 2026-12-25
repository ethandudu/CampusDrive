<?php

namespace Tests\Support;

/** A passkey held by the tests, which answers like a browser would. */
final class SoftwarePasskey
{
    public int $counter = 0;
    /** Whether it checks who uses it (fingerprint, face or PIN). */
    public bool $verifiesUser = true;
    private readonly \OpenSSLAsymmetricKey $key;
    private readonly string $id;

    public function __construct(public string $origin)
    {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->id = random_bytes(32);
    }

    /** @param string $options the JSON given to navigator.credentials.create() */
    public function create(string $options): string
    {
        $options = json_decode($options, true, flags: JSON_THROW_ON_ERROR);
        $point = openssl_pkey_get_details($this->key)['ec'];
        $publicKey = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . str_pad($point['x'], 32, "\0", STR_PAD_LEFT)
            . "\x22\x58\x20" . str_pad($point['y'], 32, "\0", STR_PAD_LEFT);
        $data = $this->authenticatorData($options['rp']['id'], 0x45) . str_repeat("\0", 16) . pack('n', 32) . $this->id . $publicKey;
        return $this->answer([
            'clientDataJSON' => self::encode($this->clientData('webauthn.create', $options['challenge'])),
            'attestationObject' => self::encode("\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58" . chr(strlen($data)) . $data),
            'transports' => ['internal'],
        ]);
    }

    /** @param string $options the JSON given to navigator.credentials.get() */
    public function get(string $options): string
    {
        $options = json_decode($options, true, flags: JSON_THROW_ON_ERROR);
        $clientData = $this->clientData('webauthn.get', $options['challenge']);
        $data = $this->authenticatorData($options['rpId'], $this->verifiesUser ? 0x05 : 0x01);
        openssl_sign($data . hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);
        return $this->answer([
            'clientDataJSON' => self::encode($clientData),
            'authenticatorData' => self::encode($data),
            'signature' => self::encode($signature),
            'userHandle' => null,
        ]);
    }

    private function authenticatorData(string $host, int $flags): string
    {
        return hash('sha256', $host, true) . chr($flags) . pack('N', ++$this->counter);
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $response */
    private function answer(array $response): string
    {
        return json_encode(['id' => self::encode($this->id), 'rawId' => self::encode($this->id), 'type' => 'public-key', 'response' => $response], JSON_THROW_ON_ERROR);
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
