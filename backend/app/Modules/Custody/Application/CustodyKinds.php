<?php

declare(strict_types=1);

namespace App\Modules\Custody\Application;

use App\Modules\Custody\Infrastructure\Eloquent\CustodyKindRow;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * HR's list of custody kinds (owner 2026-12-09, س5): HR adds a kind, renames it, and stops or restarts it. A kind is never deleted, so
 * an old item keeps its kind; a stopped kind is not offered for a new item.
 */
final class CustodyKinds
{
    /** @return list<array<string, mixed>> every kind, active first, then by Arabic name */
    public function all(): array
    {
        return array_values(CustodyKindRow::orderByDesc('active')->orderBy('name_ar')->get()->map(fn (CustodyKindRow $k) => self::row($k))->all());
    }

    /**
     * @param  array{name_ar: string, name_en?: string|null}  $data
     * @return array<string, mixed>
     */
    public function add(array $data): array
    {
        $this->assertFreeName($data['name_ar']);

        return self::row(CustodyKindRow::create(['code' => (string) Str::uuid7(), 'name_ar' => $data['name_ar'], 'name_en' => $data['name_en'] ?? null, 'active' => true, 'version' => 1]));
    }

    /**
     * @param  array{name_ar?: string, name_en?: string|null, active?: bool}  $data
     * @return array<string, mixed>
     */
    public function change(string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($id, $version, $data): array {
            $kind = CustodyKindRow::lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
            if ($kind->version !== $version) {
                throw new ConcurrencyConflict;
            }
            if (isset($data['name_ar'])) {
                $this->assertFreeName($data['name_ar'], $id);
            }
            $kind->fill([...$data, 'version' => $version + 1])->save();

            return self::row($kind);
        });
    }

    /** Whether `code` names a kind a new item (or an item moved to it) may take. */
    public function usable(string $code): bool
    {
        return CustodyKindRow::where(['code' => $code, 'active' => true])->exists();
    }

    private function assertFreeName(string $name, ?string $except = null): void
    {
        if (CustodyKindRow::where('name_ar', $name)->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw ValidationException::withMessages(['name_ar' => __('custody.kind_name_taken')]);
        }
    }

    /** @return array<string, mixed> */
    public static function row(CustodyKindRow $k): array
    {
        return ['id' => $k->id, 'code' => $k->code, 'name_ar' => $k->name_ar, 'name_en' => $k->name_en, 'active' => $k->active, 'version' => $k->version];
    }
}
