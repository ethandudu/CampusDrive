<?php

namespace CampusDrive\Infrastructure\Security;

use RuntimeException;

/** Encrypts the secrets kept in the database with MFA_KEY, which is only in the environment. */
final class SecretCipher
{
    private readonly string $key;

    /** @param string $hexKey 64 hexadecimal characters (openssl rand -hex 32) */
    public function __construct(#[\SensitiveParameter] string $hexKey)
    {
        if (preg_match('/^[0-9a-f]{64}$/Di', $hexKey) !== 1) {
            throw new RuntimeException('MFA_KEY must be 64 hexadecimal characters, see .env.example.');
        }
        $this->key = (string) hex2bin($hexKey);
    }

    public static function fromConfig(): self
    {
        return new self(defined('MFA_KEY') ? (string) constant('MFA_KEY') : '');
    }

    /** @param string $context what the secret belongs to: the same one is needed to read it */
    public function encrypt(#[\SensitiveParameter] string $secret, string $context): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        return base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($secret, $context, $nonce, $this->key));
    }

    /** @throws RuntimeException if it was encrypted with another key or for another context, or was altered */
    public function decrypt(string $encrypted, string $context): string
    {
        $data = (string) base64_decode($encrypted, true);
        $length = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $secret = strlen($data) <= $length ? false
            : sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($data, $length), $context, substr($data, 0, $length), $this->key);
        return $secret !== false ? $secret : throw new RuntimeException('A secret cannot be decrypted: MFA_KEY has changed.');
    }
}
