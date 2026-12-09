<?php

declare(strict_types=1);

namespace App\Modules\Warnings\Presentation;

use App\Modules\Warnings\Application\EmployeeWarnings;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** An employee's warnings (إنذار): HR gives, corrects and removes them; the CEO reads them. */
final class WarningController
{
    public function __construct(private readonly EmployeeWarnings $warnings) {}

    public function index(Request $request, string $employee): JsonResponse
    {
        return ApiEnvelope::single($request, ['items' => $this->warnings->forEmployee($employee)]);
    }

    public function store(Request $request, string $employee): JsonResponse
    {
        $data = $request->validate(self::rules('required'));

        return ApiEnvelope::single($request, $this->warnings->give($employee, $data['issued_on'], $data['body']), 201);
    }

    public function update(Request $request, string $employee, string $warning): JsonResponse
    {
        /** @var array{issued_on?: string, body?: string, version: int} $data */
        $data = $request->validate([...self::rules('sometimes'), 'version' => ['required', 'integer', 'min:1']]);
        $version = (int) $data['version'];
        unset($data['version']);

        return ApiEnvelope::single($request, $this->warnings->correct($employee, $warning, $version, $data));
    }

    public function destroy(Request $request, string $employee, string $warning): Response
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->warnings->remove($employee, $warning, (int) $data['version']);

        return response()->noContent();
    }

    /** @return array<string, list<string>> */
    private static function rules(string $need): array
    {
        return [
            'issued_on' => [$need, 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Cairo')->toDateString()],
            'body' => [$need, 'string', 'min:10', 'max:'.EmployeeWarnings::MAX_BODY],
        ];
    }
}
