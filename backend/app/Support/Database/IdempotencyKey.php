<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/** The client's key on a create that must not happen twice (coding standards §8). Call under the lock that serialises the creates. */
final class IdempotencyKey
{
    /**
     * Whether $key already made a row, deleted since or not: the caller then writes nothing and answers the current state.
     *
     * @param  class-string<Model>  $model
     * @param  array<string, string|null>  $same  what the first request must have carried too (column => value)
     *
     * @throws ConcurrencyConflict the key belongs to a different request
     */
    public static function replays(string $model, ?string $key, array $same): bool
    {
        $row = $key === null ? null : $model::query()->withoutGlobalScope(SoftDeletingScope::class)->where('idempotency_key', $key)->first();
        if ($row === null) {
            return false;
        }
        foreach ($same as $column => $value) {
            $was = $row->getRawOriginal($column);
            $was = $was === null ? null : (string) $was;
            if (is_numeric($was) && is_numeric($value) ? bccomp($was, $value, 6) !== 0 : $was !== $value) {
                throw new ConcurrencyConflict;
            }
        }

        return true;
    }
}
