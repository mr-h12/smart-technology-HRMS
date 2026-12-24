<?php

declare(strict_types=1);

namespace App\Modules\Settings\Application;

use App\Modules\Settings\Infrastructure\Eloquent\Setting;
use App\Support\Cache\VersionedCache;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Support\Facades\DB;

/** The business-rule settings, read and written as strings (never floats). */
final class BusinessRules
{
    private const CACHE_KEY = 'settings';

    /** @return array<string, string> */
    public function all(): array
    {
        /** @var array<string, string> */
        return VersionedCache::remember(self::CACHE_KEY, fn () => Setting::orderBy('key')->pluck('value', 'key')->all());
    }

    /**
     * Names the settings as they stand, for the form that saves them all together.
     *
     * @param  array<string, string>  $values  all() of them
     */
    public static function version(array $values): string
    {
        ksort($values, SORT_STRING);

        return hash('sha256', (string) json_encode($values));
    }

    /**
     * @param  array<string, string>  $values
     * @param  string|null  $version  the version() the form was loaded with: a stale one is refused, never saved over newer values
     * @return array<string, string>
     */
    public function update(array $values, ?string $version = null): array
    {
        DB::transaction(function () use ($values, $version): void {
            $settings = Setting::orderBy('key')->lockForUpdate()->get();
            if ($version !== null && ! hash_equals(self::version($settings->pluck('value', 'key')->all()), $version)) {
                throw new ConcurrencyConflict;
            }
            foreach ($settings->whereIn('key', array_keys($values)) as $setting) {
                $setting->value = $values[$setting->key];
                $setting->save();
            }
        });
        self::forgetCache();

        return $this->all();
    }

    public static function forgetCache(): void
    {
        VersionedCache::invalidate(self::CACHE_KEY);
    }
}
