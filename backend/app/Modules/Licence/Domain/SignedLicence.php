<?php

declare(strict_types=1);

namespace App\Modules\Licence\Domain;

/**
 * A licence the vendor signed for one server: `<claims>.<signature>`, both base64url without padding. The claims are the JSON object
 * {client, server, issued}; the signature is Ed25519 over the encoded claims, so only the holder of the private key can write one.
 */
final readonly class SignedLicence
{
    private function __construct(public string $client, public string $server, public string $issued) {}

    /** Null when the text is not a licence signed for this public key (base64). */
    public static function read(string $text, string $publicKey): ?self
    {
        $parts = explode('.', $text);
        $key = base64_decode($publicKey, true);
        if (count($parts) !== 2 || $key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }
        [$claims, $signature] = [self::decode($parts[0]), self::decode($parts[1])];
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || ! sodium_crypto_sign_verify_detached($signature, $parts[0], $key)) {
            return null;
        }
        $data = json_decode($claims, true);

        return is_array($data) && is_string($data['client'] ?? null) && is_string($data['server'] ?? null) && is_string($data['issued'] ?? null)
            ? new self($data['client'], $data['server'], $data['issued'])
            : null;
    }

    private static function decode(string $base64url): string
    {
        return (string) base64_decode(strtr($base64url, '-_', '+/'), true);
    }
}
