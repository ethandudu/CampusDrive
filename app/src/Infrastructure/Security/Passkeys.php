<?php

namespace CampusDrive\Infrastructure\Security;

use Cose\Algorithm\Manager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\RSA\RS256;
use RuntimeException;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AttestationStatement\PackedAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * The WebAuthn exchanges with the browser. Passkeys only work on the site they were created on: the host of
 * APP_BASE_URL. After the password, a security key without a PIN is accepted. Without the password, the device must
 * check who uses it (fingerprint, face or PIN), so that holding it is not enough.
 *
 * A passkey is kept as the JSON returned by register() and verify(); it holds no secret.
 */
final class Passkeys
{
    private const MAX_RESPONSE_LENGTH = 20000;

    private readonly string $origin;
    private readonly string $host;
    private readonly SerializerInterface $serializer;
    private readonly CeremonyStepManagerFactory $ceremonies;

    public function __construct(string $siteUrl)
    {
        $url = parse_url($siteUrl);
        if (!isset($url['scheme'], $url['host'])) {
            throw new RuntimeException('APP_BASE_URL is not a valid address.');
        }
        $this->host = strtolower($url['host']);
        $this->origin = strtolower($url['scheme']) . '://' . $this->host . (isset($url['port']) ? ':' . $url['port'] : '');

        $algorithms = Manager::create()->add(ES256::create(), RS256::create());
        // No proof of the device's model is asked, but some devices sign their answer all the same ("packed").
        $statements = new AttestationStatementSupportManager([
            new NoneAttestationStatementSupport(), new PackedAttestationStatementSupport($algorithms),
        ]);
        $this->serializer = (new WebauthnSerializerFactory($statements))->create();
        $this->ceremonies = new CeremonyStepManagerFactory();
        $this->ceremonies->setAlgorithmManager($algorithms);
        $this->ceremonies->setAttestationStatementSupportManager($statements);
        $this->ceremonies->setAllowedOrigins([$this->origin]);
    }

    public static function fromConfig(): self
    {
        return new self(APP_BASE_URL);
    }

    /** What identifies a passkey in the database. */
    public static function identify(string $passkey): string
    {
        return hash('sha256', (string) (json_decode($passkey, true)['publicKeyCredentialId'] ?? ''));
    }

    /** The same, for the passkey a browser's answer says it comes from. */
    public static function identifyAnswer(string $response): string
    {
        $id = strlen($response) <= self::MAX_RESPONSE_LENGTH ? json_decode($response, true)['rawId'] ?? null : null;
        return hash('sha256', is_string($id) ? $id : '');
    }

    /**
     * @param list<string> $existing the passkeys of the account: a device that holds one of them refuses
     * @return string JSON for navigator.credentials.create()
     */
    public function creationOptions(string $challenge, string $userId, string $email, array $existing): string
    {
        return $this->toJson($this->creation($challenge, $userId, $email, $existing));
    }

    /**
     * @param list<string> $existing
     * @return string|null the new passkey, or null if the browser's answer is refused
     */
    public function register(string $response, string $challenge, string $userId, string $email, array $existing): ?string
    {
        return $this->attempt($response, $challenge, function ($answer) use ($challenge, $userId, $email, $existing): string {
            if (!$answer instanceof AuthenticatorAttestationResponse) {
                throw new RuntimeException('not a creation');
            }
            return $this->toJson(AuthenticatorAttestationResponseValidator::create($this->ceremonies->creationCeremony())
                ->check($answer, $this->creation($challenge, $userId, $email, $existing), $this->host));
        });
    }

    /**
     * @param list<string> $passkeys the passkeys of the account, or none if it is not known yet: the device then
     *                               offers the ones it holds for this site
     * @return string JSON for navigator.credentials.get()
     */
    public function requestOptions(string $challenge, array $passkeys): string
    {
        return $this->toJson($this->request($challenge, $passkeys, $passkeys === []));
    }

    /**
     * @param list<string> $passkeys the passkeys of the account
     * @param bool $alone whether the passkey replaces the password too
     * @return string|null the passkey used, updated, or null if the browser's answer is refused
     */
    public function verify(string $response, string $challenge, string $userId, array $passkeys, bool $alone = false): ?string
    {
        return $this->attempt($response, $challenge, function ($answer, string $credentialId) use ($challenge, $userId, $passkeys, $alone): string {
            if (!$answer instanceof AuthenticatorAssertionResponse) {
                throw new RuntimeException('not a sign-in');
            }
            foreach ($passkeys as $passkey) {
                $record = $this->record($passkey);
                if (hash_equals($record->publicKeyCredentialId, $credentialId)) {
                    return $this->toJson(AuthenticatorAssertionResponseValidator::create($this->ceremonies->requestCeremony())
                        ->check($record, $answer, $this->request($challenge, $passkeys, $alone), $this->host, $userId));
                }
            }
            throw new RuntimeException('not a passkey of the account');
        });
    }

    private function attempt(string $response, string $challenge, callable $check): ?string
    {
        if ($challenge === '' || $response === '' || strlen($response) > self::MAX_RESPONSE_LENGTH) {
            return null;
        }
        try {
            $credential = $this->serializer->deserialize($response, PublicKeyCredential::class, 'json');
            return $check($credential->response, $credential->rawId);
        } catch (\Throwable $e) {
            // The browser's answer is free text: whatever is wrong with it, it is refused.
            error_log('Passkey refused: ' . preg_replace('/[^\x20-\x7e]+/', ' ', substr($e->getMessage(), 0, 200)));
            return null;
        }
    }

    /** @param list<string> $existing */
    private function creation(string $challenge, string $userId, string $email, array $existing): PublicKeyCredentialCreationOptions
    {
        return PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create('CampusDrive', $this->host),
            PublicKeyCredentialUserEntity::create($email, $userId, $email),
            $challenge,
            [PublicKeyCredentialParameters::createPk(ES256::ID), PublicKeyCredentialParameters::createPk(RS256::ID)],
            AuthenticatorSelectionCriteria::create(residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            array_map(fn(string $passkey) => $this->record($passkey)->getPublicKeyCredentialDescriptor(), $existing),
        );
    }

    /** @param list<string> $passkeys */
    private function request(string $challenge, array $passkeys, bool $alone): PublicKeyCredentialRequestOptions
    {
        return PublicKeyCredentialRequestOptions::create(
            $challenge,
            $this->host,
            array_map(fn(string $passkey) => $this->record($passkey)->getPublicKeyCredentialDescriptor(), $passkeys),
            $alone ? PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED
                : PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_PREFERRED,
        );
    }

    private function record(string $passkey): CredentialRecord
    {
        return $this->serializer->deserialize($passkey, CredentialRecord::class, 'json');
    }

    private function toJson(object $value): string
    {
        return $this->serializer->serialize($value, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true, JsonEncode::OPTIONS => JSON_THROW_ON_ERROR,
        ]);
    }
}
