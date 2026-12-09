<?php

declare(strict_types=1);

namespace App\Modules\Warnings\Presentation;

use App\Modules\Warnings\Application\EmployeeWarnings;
use App\Modules\Warnings\Application\WarningTemplates;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** HR's ready-made violation texts for warnings, kept from Settings (owner 2026-12-09). */
final class WarningTemplateController
{
    public function __construct(private readonly WarningTemplates $templates) {}

    public function index(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, ['items' => $this->templates->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var array{title: string, body: string} $data */
        $data = self::trimmed($request->validate(['title' => ['required', 'string', 'max:80'], 'body' => ['required', 'string', 'min:10', 'max:'.EmployeeWarnings::MAX_BODY]]));

        return ApiEnvelope::single($request, $this->templates->add($data), 201);
    }

    public function update(Request $request, string $template): JsonResponse
    {
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:80'], 'body' => ['sometimes', 'string', 'min:10', 'max:'.EmployeeWarnings::MAX_BODY],
            'active' => ['sometimes', 'boolean'], 'version' => ['required', 'integer', 'min:1'],
        ]);
        $version = (int) $data['version'];
        unset($data['version']);
        /** @var array{title?: string, body?: string, active?: bool} $data */
        $data = self::trimmed($data);

        return ApiEnvelope::single($request, $this->templates->change($template, $version, $data));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function trimmed(array $data): array
    {
        foreach (['title', 'body'] as $k) {
            if (isset($data[$k]) && is_string($data[$k])) {
                $data[$k] = trim($data[$k]);
            }
        }

        return $data;
    }
}
