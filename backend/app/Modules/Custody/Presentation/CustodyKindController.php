<?php

declare(strict_types=1);

namespace App\Modules\Custody\Presentation;

use App\Modules\Custody\Application\CustodyKinds;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** HR's list of custody kinds, kept from Settings (owner 2026-12-09). */
final class CustodyKindController
{
    public function __construct(private readonly CustodyKinds $kinds) {}

    public function index(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, ['items' => $this->kinds->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var array{name_ar: string, name_en?: string|null} $data */
        $data = self::trimmed($request->validate(['name_ar' => ['required', 'string', 'max:60'], 'name_en' => ['nullable', 'string', 'max:60']]));

        return ApiEnvelope::single($request, $this->kinds->add($data), 201);
    }

    public function update(Request $request, string $kind): JsonResponse
    {
        $data = $request->validate([
            'name_ar' => ['sometimes', 'string', 'max:60'], 'name_en' => ['sometimes', 'nullable', 'string', 'max:60'],
            'active' => ['sometimes', 'boolean'], 'version' => ['required', 'integer', 'min:1'],
        ]);
        $version = (int) $data['version'];
        unset($data['version']);
        /** @var array{name_ar?: string, name_en?: string|null, active?: bool} $data */
        $data = self::trimmed($data);

        return ApiEnvelope::single($request, $this->kinds->change($kind, $version, $data));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function trimmed(array $data): array
    {
        foreach (['name_ar', 'name_en'] as $k) {
            if (isset($data[$k]) && is_string($data[$k])) {
                $data[$k] = trim($data[$k]);
            }
        }

        return $data;
    }
}
