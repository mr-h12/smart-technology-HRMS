<?php

namespace Tests\Unit;

use App\Modules\Licence\Domain\SignedLicence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\SignsLicences;

class SignedLicenceTest extends TestCase
{
    use SignsLicences;

    public function test_a_signed_licence_gives_back_what_was_signed(): void
    {
        $licence = SignedLicence::read($this->licence('0123-4567-89AB-CDEF', 'سمارت تكنولوجي'), $this->publicKey());

        $this->assertSame(['سمارت تكنولوجي', '0123-4567-89AB-CDEF', '2026-12-24'], [$licence?->client, $licence?->server, $licence?->issued]);
    }

    public function test_a_licence_changed_by_one_letter_is_refused(): void
    {
        $text = $this->licence('0123-4567-89AB-CDEF');
        [$claims, $signature] = explode('.', $text);
        $other = $this->encode((string) json_encode(['client' => 'Smart Technology', 'server' => 'FFFF-4567-89AB-CDEF', 'issued' => '2026-12-24']));

        $this->assertNull(SignedLicence::read("{$other}.{$signature}", $this->publicKey()));
        $this->assertNull(SignedLicence::read($claims.'.'.strrev($signature), $this->publicKey()));
    }

    public function test_a_licence_signed_with_another_key_is_refused(): void
    {
        $this->assertNull(SignedLicence::read($this->licence('0123-4567-89AB-CDEF', key: 'x'), $this->publicKey()));
    }

    #[DataProvider('notLicences')]
    public function test_anything_else_is_refused_without_an_error(string $text): void
    {
        $this->assertNull(SignedLicence::read($text, $this->publicKey()));
    }

    /** @return array<string, array{string}> */
    public static function notLicences(): array
    {
        return [
            'nothing' => [''], 'a dot' => ['.'], 'one part' => ['abc'], 'three parts' => ['a.b.c'], 'not base64' => ['***.***'], 'a short signature' => ['e30.e30'],
            'signed, but not an object' => [self::signed('"text"')], 'signed, without a server' => [self::signed('{"client":"a","issued":"b"}')],
            'signed, with a number for a name' => [self::signed('{"client":1,"server":"a","issued":"b"}')],
        ];
    }

    public function test_a_broken_public_key_accepts_nothing(): void
    {
        foreach (['', 'abc', '***', base64_encode('short')] as $key) {
            $this->assertNull(SignedLicence::read($this->licence('0123-4567-89AB-CDEF'), $key));
        }
    }

    /** A key with a letter missing would lock every server out: whatever stands in the code must be a whole one. */
    public function test_the_public_key_in_the_code_is_a_whole_key_or_none(): void
    {
        preg_match("/'public_key' => (?:null|'([^']*)'),/", (string) file_get_contents(__DIR__.'/../../config/licence.php'), $m);

        $this->assertNotEmpty($m);
        if (isset($m[1])) {
            $this->assertSame(SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, strlen((string) base64_decode($m[1], true)));
        }
    }
}
