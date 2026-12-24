<?php

declare(strict_types=1);

namespace App\Modules\Licence\Application;

use App\Modules\Licence\Domain\SignedLicence;
use App\Modules\Licence\Infrastructure\Eloquent\LicenceGap;
use App\Modules\Licence\Infrastructure\ServerIdentity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * May the system run on this server? (owner, 2026-12-24) Without a licence for this very server it works for GRACE_DAYS under a notice on every
 * page, then refuses every call until a licence is entered. It only refuses: no data is changed, hidden or deleted, and backups go on.
 */
final class ServerLicence
{
    /** The vendor's rule, not a business setting: the client's screens must not change it. */
    public const GRACE_DAYS = 14;

    private const CACHE_SECONDS = 300;

    public function __construct(private readonly ServerIdentity $server) {}

    /** @return array{state: 'not_required'|'valid'|'grace'|'locked', server_code: ?string, locks_at: ?string, client: ?string} */
    public function status(): array
    {
        $key = $this->publicKey();
        if ($key === null) {
            return ['state' => 'not_required', 'server_code' => null, 'locks_at' => null, 'client' => null];
        }
        $text = config()->string('licence.text');
        $found = Cache::remember('licence:'.hash('sha256', $key.$text), self::CACHE_SECONDS, fn () => $this->look($text, $key));
        $state = match (true) {
            $found['locks_at'] === null => 'valid',
            now()->lt(Carbon::parse($found['locks_at'])) => 'grace',
            default => 'locked',
        };

        return ['state' => $state, ...$found];
    }

    /** Why this text cannot be this server's licence; null when it can. */
    public function refusal(string $text): ?string
    {
        $key = $this->publicKey();
        $licence = SignedLicence::read($text, (string) $key);

        return match (true) {
            $key === null => 'this copy asks for no licence',
            $licence === null => 'this is not a licence from the vendor, or part of it is missing',
            $licence->server !== $this->server->code() => "this licence is for the server {$licence->server}, and this server is {$this->server->code()}",
            default => null,
        };
    }

    /** Null where no licence is asked for. */
    private function publicKey(): ?string
    {
        $key = config('licence.public_key');

        return config()->boolean('licence.required') && is_string($key) ? $key : null;
    }

    /** @return array{server_code: string, locks_at: ?string, client: ?string} */
    private function look(string $text, string $key): array
    {
        $code = $this->server->code();
        $licence = SignedLicence::read($text, $key);
        if ($licence?->server === $code) {
            // A licence lost later must get its own notice, not the days left over from the installation.
            LicenceGap::where('server_code', $code)->get()->each->delete();

            return ['server_code' => $code, 'locks_at' => null, 'client' => $licence->client];
        }
        $since = LicenceGap::firstOrCreate(['server_code' => $code])->created_at ?? now();

        return ['server_code' => $code, 'locks_at' => $since->addDays(self::GRACE_DAYS)->toIso8601String(), 'client' => null];
    }
}
