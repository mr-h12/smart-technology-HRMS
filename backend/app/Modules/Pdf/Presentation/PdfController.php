<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Presentation;

use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Identity\Presentation\RequestScope;
use App\Modules\Pdf\Application\PdfExports;
use App\Modules\Pdf\Domain\PdfType;
use App\Support\Http\ApiEnvelope;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The one HR-form API: every PdfType through `hr-form-exports`. */
final class PdfController
{
    public function __construct(private readonly PdfExports $exports, private readonly EmployeeRoster $roster, private readonly ExportRows $presenter) {}

    public function index(Request $request): JsonResponse
    {
        $scope = RequestScope::ownerId($request);
        $own = $scope !== null;
        $filters = $request->validate([
            // An own-scope caller lists one subject of an own-scope type: reach is judged on that subject's request date.
            'type' => [Rule::requiredIf($own), 'nullable', 'required_with:subject_id',
                Rule::enum(PdfType::class)->when($own, fn (Enum $rule) => $rule->only(array_filter(PdfType::cases(), fn (PdfType $type) => $type->ownScope())))],
            'subject_id' => [Rule::requiredIf($own), 'nullable', 'uuid'],
            'period_id' => ['nullable', 'uuid'],
            'employee_id' => ['nullable', 'uuid'],
            'stage' => ['nullable', 'in:unsigned,signed'],
            'status' => ['nullable', 'in:pending,ready,failed'],
            'awaiting_approval' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ], [], ['type' => __('validation.attributes.kind'), 'subject_id' => __('validation.attributes.entity_id')]);
        $actor = self::actor($request);
        $rows = $this->exports->list($filters, $actor, $scope);
        $employees = $this->roster->names(array_values(array_unique(array_filter(array_map(fn (stdClass $row) => (string) $row->employee_id, $rows->items())))));

        return ApiEnvelope::collection($request, array_values(array_map(fn (stdClass $row) => $this->presenter->row($row, $actor, $employees), $rows->items())), [
            'page' => $rows->currentPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total(),
            'total_pages' => $rows->lastPage(), 'has_next_page' => $rows->hasMorePages(),
            'has_previous_page' => $rows->currentPage() > 1,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::enum(PdfType::class)->except([PdfType::Payslip, PdfType::AttendanceSheet])],
            'subject_id' => ['required', 'uuid'],
            'idempotency_key' => ['required', 'uuid'],
            'fields' => ['present', 'array'], // {} for a form whose every value comes from its subject (the mobile-line receipt)
        ], [], ['type' => __('validation.attributes.kind')]);
        $type = PdfType::from($data['type']);
        $fields = $request->validate(Arr::prependKeysWith(PdfExports::document($type)->rules(), 'fields.'), [
            'fields.paper_decision_date.missing' => __('errors.advance_paper_date_pending'),
        ])['fields'] ?? [];
        $actor = self::actor($request);
        [$row, $made] = $this->exports->create($type, $data['subject_id'], $data['idempotency_key'], $fields, $actor, RequestScope::ownerId($request));

        return ApiEnvelope::single($request, $made ? $this->presenter->queued($row, $actor) : $this->presenter->row($row, $actor), 202);
    }

    public function show(Request $request, string $export): JsonResponse
    {
        $actor = self::actor($request);

        return ApiEnvelope::single($request, $this->presenter->row($this->exports->visible($export, $actor, RequestScope::ownerId($request)), $actor));
    }

    public function download(Request $request, string $export): StreamedResponse
    {
        $row = $this->exports->visible($export, self::actor($request), RequestScope::ownerId($request));
        $disk = Storage::disk('local');
        $path = (string) $row->storage_path;
        abort_unless($row->status === 'ready' && $disk->exists($path), 404);

        return $disk->download($path, self::fileName($row), [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Signs the caller's line, `manager`, `hr` or `ceo` (design 2026-12-14-system-signing); the use case checks that line's own permission. */
    public function sign(Request $request, string $export): JsonResponse
    {
        $line = $request->validate(['line' => ['required', 'string', 'in:manager,hr,ceo']])['line'];
        $actor = self::actor($request);

        return ApiEnvelope::single($request, $this->presenter->queued($this->exports->sign($export, (string) $line, $actor), $actor), 202);
    }

    public function retry(Request $request, string $export): JsonResponse
    {
        $actor = self::actor($request);

        return ApiEnvelope::single($request, $this->presenter->queued($this->exports->retry($export, $actor), $actor), 202);
    }

    public static function fileName(stdClass $row): string
    {
        return PdfType::from((string) $row->form_type)->fileName((int) $row->serial_number, (string) $row->stage);
    }

    private static function actor(Request $request): Authenticatable
    {
        return $request->user() ?? throw new AuthenticationException;
    }
}
