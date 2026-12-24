<?php

namespace Tests;

/** Makes licences with a throwaway key, as the vendor's tool does with the real one. */
trait SignsLicences
{
    protected function licence(string $server, string $client = 'Smart Technology', string $key = 'k'): string
    {
        return self::signed((string) json_encode(['client' => $client, 'server' => $server, 'issued' => '2026-12-24']), $key);
    }

    protected function publicKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey(self::pair('k')));
    }

    protected static function signed(string $claims, string $key = 'k'): string
    {
        $body = self::encode($claims);

        return $body.'.'.self::encode(sodium_crypto_sign_detached($body, sodium_crypto_sign_secretkey(self::pair($key))));
    }

    protected static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function pair(string $key): string
    {
        return sodium_crypto_sign_seed_keypair(str_pad($key, SODIUM_CRYPTO_SIGN_SEEDBYTES, '.'));
    }
}
