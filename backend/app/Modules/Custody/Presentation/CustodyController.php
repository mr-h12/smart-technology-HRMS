<?php

declare(strict_types=1);

namespace App\Modules\Custody\Presentation;

use App\Modules\Custody\Application\CustodyRegister;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** An employee's custody items (عهدة): HR hands, corrects, takes back and removes them; the CEO reads them. */
final class CustodyController
{
    public function __construct(private readonly CustodyRegister $register) {}

    public function index(Request $request, string $employee): JsonResponse
    {
        return ApiEnvelope::single($request, ['items' => $this->register->forEmployee($employee)]);
    }

    public function store(Request $request, string $employee): JsonResponse
    {
        /** @var array{kind: string, description: string, identifier?: string|null, amount?: string|null, handed_on: string, note?: string|null} $data */
        $data = $request->validate([...self::rules(true), 'identifier' => ['nullable', 'string', 'max:100', 'required_if:kind,mobile_line']]);

        return ApiEnvelope::single($request, $this->register->hand($employee, $data), 201);
    }

    public function update(Request $request, string $employee, string $item): JsonResponse
    {
        $data = $request->validate([...self::rules(false), 'identifier' => ['sometimes', 'nullable', 'string', 'max:100', 'required_if:kind,mobile_line'],
            'version' => ['required', 'integer', 'min:1']]);
        $version = (int) $data['version'];
        unset($data['version']);

        return ApiEnvelope::single($request, $this->register->correct($employee, $item, $version, $data));
    }

    public function giveBack(Request $request, string $employee, string $item): JsonResponse
    {
        $data = $request->validate([
            'returned_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Cairo')->toDateString()],
            'return_note' => ['nullable', 'string', 'max:500'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        return ApiEnvelope::single($request, $this->register->giveBack($employee, $item, (int) $data['version'], $data['returned_on'], $data['return_note'] ?? null));
    }

    public function undoReturn(Request $request, string $employee, string $item): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);

        return ApiEnvelope::single($request, $this->register->undoReturn($employee, $item, (int) $data['version']));
    }

    public function destroy(Request $request, string $employee, string $item): Response
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->register->remove($employee, $item, (int) $data['version']);

        return response()->noContent();
    }

    /** @return array<string, list<mixed>> */
    private static function rules(bool $create): array
    {
        $need = $create ? 'required' : 'sometimes';

        return [
            'kind' => [$need, 'string', 'max:40'],
            'amount' => ['sometimes', 'nullable', 'decimal:0,2', 'gt:0', 'max:9999999'],
            'description' => [$need, 'string', 'max:255'],
            'handed_on' => [$need, 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Cairo')->toDateString()],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
