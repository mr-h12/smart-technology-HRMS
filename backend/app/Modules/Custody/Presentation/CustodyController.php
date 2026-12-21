<?php

declare(strict_types=1);

namespace App\Modules\Custody\Presentation;

use App\Modules\Custody\Application\CustodyRegister;
use App\Modules\Custody\Domain\CustodyStatus;
use App\Modules\Identity\Domain\Rbac\AuthorizationRefused;
use App\Modules\Identity\Presentation\RequestScope;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Custody items (عهدة): HR hands, corrects, repairs, closes and removes an employee's items; the CEO reads them, and every item on «العهد». */
final class CustodyController
{
    public function __construct(private readonly CustodyRegister $register) {}

    public function index(Request $request, string $employee): JsonResponse
    {
        return ApiEnvelope::single($request, ['items' => $this->register->forEmployee($employee)]);
    }

    public function store(Request $request, string $employee): JsonResponse
    {
        /** @var array{kind: string, description: string, identifier?: string|null, handed_on: string, note?: string|null} $data */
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

    /** Every item across employees («العهد»), with counts by status over the kind and search filters. */
    public function all(Request $request): JsonResponse
    {
        // Every employee's items: a holder below `all` scope (a future `.own` grant) is refused rather than shown everything.
        if (RequestScope::ownerId($request) !== null) {
            throw AuthorizationRefused::of('custody.view');
        }
        /** @var array{kind?: string|null, status?: string|null, q?: string|null, page?: int|null, per_page?: int|null} $filters */
        $filters = $request->validate([
            'kind' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', Rule::enum(CustodyStatus::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $result = $this->register->all($filters);
        $page = $result['page'];

        return ApiEnvelope::collection($request, $result['rows'], [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
            'total_pages' => $page->lastPage(), 'has_next_page' => $page->hasMorePages(), 'has_previous_page' => $page->currentPage() > 1,
        ], ['counts' => $result['counts']]);
    }

    /** Closes an open item: returned (the default), lost or retired; a lost or retired one needs a note. */
    public function giveBack(Request $request, string $employee, string $item): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(CustodyStatus::closing())],
            'returned_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Cairo')->toDateString()],
            'return_note' => ['nullable', 'string', 'max:500'],
            'version' => ['required', 'integer', 'min:1'],
        ]);
        $status = CustodyStatus::from((string) ($data['status'] ?? CustodyStatus::Returned->value));

        return ApiEnvelope::single($request, $this->register->close($employee, $item, (int) $data['version'], $status, $data['returned_on'], $data['return_note'] ?? null));
    }

    /** Sends an open item to repair (`in_repair: true`) or takes it back from repair. */
    public function repair(Request $request, string $employee, string $item): JsonResponse
    {
        $data = $request->validate(['in_repair' => ['required', 'boolean'], 'version' => ['required', 'integer', 'min:1']]);

        return ApiEnvelope::single($request, $this->register->repair($employee, $item, (int) $data['version'], (bool) $data['in_repair']));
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
            'description' => [$need, 'string', 'max:255'],
            'handed_on' => [$need, 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Cairo')->toDateString()],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
