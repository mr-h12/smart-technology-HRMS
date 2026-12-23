<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application;

use App\Modules\Audit\Infrastructure\AuditLog;
use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Identity\Application\Rbac\AuthorizeAction;
use App\Modules\Identity\Domain\Rbac\AuthorizationRefused;
use App\Modules\Identity\Domain\Rbac\Scope;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Pdf\Application\Types\AdvanceRequestPdf;
use App\Modules\Pdf\Application\Types\AttendanceSheetPdf;
use App\Modules\Pdf\Application\Types\ClearancePdf;
use App\Modules\Pdf\Application\Types\EarlyLeaveLetterPdf;
use App\Modules\Pdf\Application\Types\EarlyLeavePermissionPdf;
use App\Modules\Pdf\Application\Types\EndOfServicePdf;
use App\Modules\Pdf\Application\Types\ExperienceCertificatePdf;
use App\Modules\Pdf\Application\Types\JobOfferPdf;
use App\Modules\Pdf\Application\Types\LatePermissionPdf;
use App\Modules\Pdf\Application\Types\LeaveRequestPdf;
use App\Modules\Pdf\Application\Types\MobileLineReceiptPdf;
use App\Modules\Pdf\Application\Types\OvertimeRequestPdf;
use App\Modules\Pdf\Application\Types\PayslipPdf;
use App\Modules\Pdf\Application\Types\PdfDocument;
use App\Modules\Pdf\Application\Types\ResignationPdf;
use App\Modules\Pdf\Application\Types\WarningPdf;
use App\Modules\Pdf\Domain\PdfType;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/** The store of `hr_form_exports` rows, shared by every PdfType, with every read and write gate on them. */
final class PdfExports
{
    public function __construct(private readonly EmployeeService $employees, private readonly AuthorizeAction $authorize) {}

    public static function document(PdfType $type): PdfDocument
    {
        return app(match ($type) {
            PdfType::ExperienceCertificate => ExperienceCertificatePdf::class,
            PdfType::LeaveRequest => LeaveRequestPdf::class,
            PdfType::AdvanceRequest => AdvanceRequestPdf::class,
            PdfType::OvertimeRequest => OvertimeRequestPdf::class,
            PdfType::Payslip => PayslipPdf::class,
            PdfType::LatePermission => LatePermissionPdf::class,
            PdfType::EarlyLeavePermission => EarlyLeavePermissionPdf::class,
            PdfType::EarlyLeaveLetter => EarlyLeaveLetterPdf::class,
            PdfType::MobileLineReceipt => MobileLineReceiptPdf::class,
            PdfType::Warning => WarningPdf::class,
            PdfType::Resignation => ResignationPdf::class,
            PdfType::Clearance => ClearancePdf::class,
            PdfType::EndOfService => EndOfServicePdf::class,
            PdfType::JobOffer => JobOfferPdf::class,
            PdfType::AttendanceSheet => AttendanceSheetPdf::class,
        });
    }

    /**
     * A replay of the caller's idempotency key returns its row behind the read gates (checked before the subject is read again);
     * the same key with another type, subject or normalised fields, or on a deleted row, is a conflict. The new row supersedes the
     * subject's latest unsigned row of the same pay kind, so no answer names a row the caller cannot read.
     *
     * @param  array<string, mixed>  $fields  validated with document($type)->rules()
     * @return array{0: stdClass, 1: bool} [the row, whether this call made it]: only a new row is queued, a replay's row already was
     */
    public function create(PdfType $type, string $subjectId, string $key, array $fields, Authenticatable $actor, ?string $scope): array
    {
        if ($type === PdfType::Payslip) {
            throw new LogicException('Payslips are issued by PayslipIssuer, never through create().');
        }
        if ($scope !== null && ! $type->ownScope()) {
            throw AuthorizationRefused::of('hr_forms.generate');
        }
        $actorId = (string) $actor->getAuthIdentifier();
        $showsPay = $this->canViewPay($actor);
        if ($type === PdfType::AdvanceRequest && ! $showsPay) {
            // The finance section is not answered by a caller without pay: what they send is ignored (owner, 2026-11-14).
            unset($fields['previous_advance'], $fields['finance_remarks']);
        }
        $fields = self::document($type)->normalise($fields);

        return DB::transaction(function () use ($type, $subjectId, $key, $fields, $actor, $actorId, $scope, $showsPay): array {
            DB::table('users')->where('id', $actorId)->lockForUpdate()->firstOrFail();
            $unsigned = fn (): Builder => $this->subjectRows($type, $subjectId)->where('stage', 'unsigned');
            // Deleted rows too: a soft-deleted row still holds its key in the unique (requested_by, idempotency_key) index.
            $existing = DB::table('hr_form_exports')->where('requested_by', $actorId)->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                if ($existing->deleted_at !== null || ! $unsigned()->where('id', $existing->id)->exists()) {
                    throw new ConcurrencyConflict;
                }
                // Before the fields: what a caller without pay sends is normalised differently, and a row they cannot read answers nothing.
                if (! $this->shows($existing, $actor, $scope)) {
                    throw new ModelNotFoundException;
                }
                if (! self::sameFields(json_decode((string) $existing->snapshot, true, flags: JSON_THROW_ON_ERROR), $fields)) {
                    throw new ConcurrencyConflict;
                }

                return [$existing, false];
            }

            [$employeeId, $snapshot] = self::document($type)->snapshot($subjectId, $fields, $scope, $showsPay);
            $previous = $unsigned()->whereRaw("coalesce(snapshot->>'shows_pay', 'true') = ?", [($snapshot['shows_pay'] ?? true) === false ? 'false' : 'true'])
                ->orderByDesc('serial_number')->value('id');
            // An attendance print stands alone: it is never the successor of another period's sheet.
            $row = $this->storeUnsigned($type, $employeeId, $actorId, $key, $snapshot, $previous === null || $type === PdfType::AttendanceSheet ? null : (string) $previous);
            // The fields only: the snapshot carries the salary.
            AuditLog::record('CREATED', 'hr_form_exports', (string) $row->id, null, [
                'form_type' => $type->value, 'serial_number' => $row->serial_number, 'stage' => 'unsigned',
                'regenerated_from_id' => $row->regenerated_from_id, 'fields' => $fields,
            ]);

            return [$row, true];
        });
    }

    /**
     * Signs the caller's line (`manager`, `hr` or `ceo`) of a paper with their stored signature (design 2026-12-14-system-signing). $id is the
     * unsigned copy or its signed row. The first signature makes the signed row; a later one merges into it and queues it to render
     * again. Signing a line the caller already signed answers the signed row.
     */
    public function sign(string $id, string $line, Authenticatable $actor): stdClass
    {
        return DB::transaction(function () use ($id, $line, $actor): stdClass {
            $actorId = (string) $actor->getAuthIdentifier();
            [$source, $signed] = $this->pair($this->find($id, lock: true), lock: true);
            $stamps = $signed === null ? [] : self::stamps($signed);
            $this->signGate($source, $line, $actor, lock: true);
            if (isset($stamps[$line])) {
                if ($stamps[$line]['signer_id'] === $actorId) {
                    return $signed;
                }

                throw new ConcurrencyConflict;
            }
            $signature = DB::table('hr_signature_images')->where('owner_id', $actorId)->whereNull('deleted_at')
                ->orderByDesc('version')->first(['id', 'version']);
            if ($signature === null) {
                throw ValidationException::withMessages(['signature' => __('errors.certificate_signature_required')]);
            }
            $now = now();
            $stamps[$line] = [
                'signer_id' => $actorId, 'signature_image_id' => (string) $signature->id,
                'signature_version' => (int) $signature->version, 'signed_at' => $now->toIso8601String(),
            ];
            $impersonator = self::impersonator();
            $by = $impersonator ?? $actorId;
            if ($signed === null) {
                $signedId = (string) Str::uuid7();
                DB::table('hr_form_exports')->insert([
                    'id' => $signedId, 'form_type' => $source->form_type, 'serial_number' => $source->serial_number,
                    'stage' => 'signed', 'status' => 'pending', 'employee_id' => $source->employee_id,
                    'requested_by' => $actorId, 'idempotency_key' => (string) Str::uuid7(),
                    'template_version' => $source->template_version, 'snapshot' => self::withStamps($source->snapshot, $stamps),
                    'storage_path' => "hr-forms/{$signedId}.pdf", 'unsigned_export_id' => $source->id,
                    'approved_by' => $actorId, 'approved_at' => $now, 'signature_image_id' => $signature->id,
                    'payroll_period_id' => $source->payroll_period_id ?? null,
                    'impersonator_id' => $impersonator, 'created_by' => $by, 'updated_by' => $by, 'created_at' => $now, 'updated_at' => $now,
                ]);
            } else {
                // The same signed copy, drawn again with every line signed so far (owner 2026-12-14); its older file stays on disk.
                $signedId = (string) $signed->id;
                DB::table('hr_form_exports')->where('id', $signedId)->update([
                    'snapshot' => self::withStamps($signed->snapshot, $stamps), 'status' => 'pending', 'failure_code' => null,
                    'sha256' => null, 'size_bytes' => null, 'storage_path' => "hr-forms/{$signedId}-".count($stamps).'.pdf',
                    'updated_by' => $by, 'updated_at' => $now,
                ]);
            }
            AuditLog::record('SIGNED', 'hr_form_exports', $signedId, null, [
                'unsigned_export_id' => $source->id, 'serial_number' => $source->serial_number, 'line' => $line,
                'signature_version' => (int) $signature->version,
            ]);

            return $this->find($signedId);
        });
    }

    /**
     * The unsigned copy and its signed row (or null), from either of them.
     *
     * @return array{0: stdClass, 1: stdClass|null}
     */
    private function pair(stdClass $row, bool $lock): array
    {
        if ($row->stage === 'signed') {
            return [$this->find((string) $row->unsigned_export_id, $lock), $row];
        }

        return [$row, DB::table('hr_form_exports')->where('unsigned_export_id', $row->id)->whereNull('deleted_at')
            ->when($lock, fn ($query) => $query->lockForUpdate())->first()];
    }

    /**
     * The signed lines of a signed row. A row signed by the old «اعتماد» has no `stamps`: its one image stood on the certificate's
     * CEO line, or on the leave's stamp line (`company_manager` is the CEO's).
     *
     * @return array<string, array{signer_id: string, signature_image_id: string, signature_version: int, signed_at: string}>
     */
    public static function stamps(stdClass $signed): array
    {
        $snapshot = json_decode((string) $signed->snapshot, true, flags: JSON_THROW_ON_ERROR);
        if (isset($snapshot['stamps'])) {
            return $snapshot['stamps'];
        }
        if ($signed->stage !== 'signed' || $signed->signature_image_id === null) {
            return [];
        }
        $line = $signed->form_type === PdfType::LeaveRequest->value && ($snapshot['stamp_line'] ?? null) === 'hr' ? 'hr' : 'ceo';
        $version = $snapshot['signature_version'] ?? DB::table('hr_signature_images')->where('id', $signed->signature_image_id)->value('version');

        return [$line => [
            'signer_id' => (string) $signed->approved_by, 'signature_image_id' => (string) $signed->signature_image_id,
            'signature_version' => (int) $version, 'signed_at' => (string) $signed->approved_at,
        ]];
    }

    /** @param  array<string, mixed>  $stamps */
    private static function withStamps(string $snapshot, array $stamps): string
    {
        return json_encode([...json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR), 'stamps' => $stamps], JSON_THROW_ON_ERROR);
    }

    /** Failed rows only, rendered again on the same row. A RETRIED audit row records who asked; GENERATED follows the render. */
    public function retry(string $id, Authenticatable $actor): stdClass
    {
        return DB::transaction(function () use ($id, $actor): stdClass {
            $this->retryable($this->find($id, lock: true), $actor);
            DB::table('hr_form_exports')->where('id', $id)->update([
                'status' => 'pending', 'failure_code' => null,
                'updated_by' => self::impersonator() ?? (string) $actor->getAuthIdentifier(), 'updated_at' => now(),
            ]);
            AuditLog::record('RETRIED', 'hr_form_exports', $id, ['status' => 'failed'], ['status' => 'pending']);

            return $this->find($id);
        });
    }

    /**
     * @param  array<string, mixed>  $filters  type, subject_id (with type), period_id (with type), employee_id, stage, status, awaiting_approval, q, page, per_page
     * @return LengthAwarePaginator<int, stdClass>
     */
    public function list(array $filters, Authenticatable $actor, ?string $scope): LengthAwarePaginator
    {
        $query = DB::table('hr_form_exports')->whereNull('deleted_at')->whereIn('form_type', self::served());
        if (! $this->canViewPay($actor)) {
            $query->whereRaw("not (form_type = ? and coalesce(snapshot->>'shows_pay', 'true') <> 'false')", [PdfType::AdvanceRequest->value])
                ->where('form_type', '<>', PdfType::Payslip->value);
        }
        $type = PdfType::tryFrom((string) ($filters['type'] ?? ''));
        if ($type !== null) {
            $query->where('form_type', $type->value)
                ->when($filters['period_id'] ?? null, fn (Builder $q, string $period) => $q->where('payroll_period_id', $period))
                ->when($filters['subject_id'] ?? null, fn (Builder $q, string $subject) => $q->where(self::document($type)->subjectColumn(), $subject));
        }
        if ($scope !== null) {
            // An own-scope list names its subject (PdfController requires it). Its rows share one employee and request date, so the
            // read gate of one row decides them all.
            $query->whereIn('form_type', self::served(fn (PdfType $type) => $type->ownScope()));
            $sample = empty($filters['subject_id']) ? null : (clone $query)->first();
            if ($sample === null || ! $this->shows($sample, $actor, $scope)) {
                $query->whereRaw('false');
            }
        }
        foreach (['employee_id', 'stage', 'status'] as $column) {
            $query->when($filters[$column] ?? null, fn (Builder $q, string $value) => $q->where($column, $value));
        }
        if (! empty($filters['awaiting_approval'])) {
            // The rows whose actions() include a sign action: a line of the paper the caller may sign that nobody signed, on the unsigned
            // copy while it has no signed row, else on the signed row; signGate()'s state gates, and each paper's own rule, as SQL.
            $query->where(function (Builder $q) use ($actor): void {
                $q->whereRaw('false');
                foreach (PdfType::cases() as $type) {
                    if (! in_array($type->value, self::served(), true)) {
                        continue;
                    }
                    foreach ($type->signLines() as $line) {
                        if (! $this->holdsAll($actor, PdfType::signPermission($line))) {
                            continue;
                        }
                        $q->orWhere(fn (Builder $q) => $q->where('form_type', $type->value)->where(fn (Builder $q) => $q
                            ->where(fn (Builder $q) => self::document($type)->signable(self::openCopy($q->where('stage', 'unsigned'), 'hr_form_exports'))
                                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('hr_form_exports as twin')->whereColumn('twin.unsigned_export_id', 'hr_form_exports.id')))
                            ->orWhere(fn (Builder $q) => $q->where('stage', 'signed')->whereRaw(self::UNSTAMPED, [$line, $line])
                                ->whereExists(fn (Builder $q) => self::document($type)->signable(self::openCopy($q->selectRaw('1')->from('hr_form_exports as source'), 'source')
                                    ->whereColumn('source.id', 'hr_form_exports.unsigned_export_id'))))));
                    }
                }
            });
        }
        $search = (string) ($filters['q'] ?? '');
        if ($search !== '') {
            $query->where(fn (Builder $q) => $q->whereIn('employee_id', Employee::query()->matching($search)->select('id'))
                ->when(preg_match('/^(0|[1-9]\d{0,8})$/D', $search) === 1, fn (Builder $q) => $q->orWhere('serial_number', (int) $search)));
        }

        // Issue time first: serials count per type, so across types only the time says which is newer.
        return $query->orderByDesc('created_at')->orderByDesc('serial_number')->orderBy('stage')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 25), page: (int) ($filters['page'] ?? 1));
    }

    /** The row behind every read gate, else 404: missing, deleted, of a type not served, pay-bearing for a caller without pay, or out of an own scope. */
    public function visible(string $id, Authenticatable $actor, ?string $scope): stdClass
    {
        $row = $this->find($id);
        if (! $this->shows($row, $actor, $scope)) {
            throw new ModelNotFoundException;
        }

        return $row;
    }

    /**
     * What the caller may do with the row now; approve and retry run the routes' own checks.
     *
     * @return list<string>
     */
    public function actions(stdClass $row, Authenticatable $actor): array
    {
        $actions = $row->status === 'ready' ? ['download'] : [];
        $lines = PdfType::from((string) $row->form_type)->signLines();
        // ponytail: a few queries per signable row (its pair, the leave request); a page holds at most 100 rows
        if ($lines !== [] && ! $row->deleted_at && ($row->stage === 'signed' || ! DB::table('hr_form_exports')->where('unsigned_export_id', $row->id)->exists())) {
            [$source, $signed] = $row->stage === 'signed' ? [DB::table('hr_form_exports')->where('id', $row->unsigned_export_id)->first(), $row] : [$row, null];
            $stamps = $signed === null ? [] : self::stamps($signed);
            foreach ($lines as $line) {
                if ($source !== null && ! isset($stamps[$line]) && self::passes(fn () => $this->signGate($source, $line, $actor, lock: false))) {
                    $actions[] = "sign_{$line}";
                }
            }
        }
        if ($row->status === 'failed' && self::passes(fn () => $this->retryable($row, $actor))) {
            $actions[] = 'retry';
        }

        return $actions;
    }

    /** A row whose render job never reached the queue fails as a failed render does, so Retry appears; a row the worker already settled is kept. */
    public function dispatchFailed(string $id): stdClass
    {
        DB::table('hr_form_exports')->where('id', $id)->where('status', 'pending')->update([
            'status' => 'failed', 'failure_code' => 'render_failed', 'updated_at' => now(),
        ]);

        return $this->find($id);
    }

    public function find(string $id, bool $lock = false): stdClass
    {
        return DB::table('hr_form_exports')->where('id', $id)->whereNull('deleted_at')->whereIn('form_type', self::served())
            ->when($lock, fn ($query) => $query->lockForUpdate())->first() ?? throw new ModelNotFoundException;
    }

    /** Pay-bearing exports (the advance carries the salary) need employee.view at scope All. */
    public function canViewPay(Authenticatable $actor): bool
    {
        return $this->holdsAll($actor, 'employee.view');
    }

    /** A signed row's line is not signed yet: not in `stamps`, nor the one image of a row the old «اعتماد» signed (see stamps()). Bindings: the line ×2. */
    private const UNSTAMPED = "(hr_form_exports.snapshot->'stamps'->?) is null and not (hr_form_exports.snapshot->'stamps' is null and hr_form_exports.signature_image_id is not null and (case when hr_form_exports.form_type = 'leave_request' and hr_form_exports.snapshot->>'stamp_line' = 'hr' then 'hr' else 'ceo' end) = ?)";

    /** signGate()'s state gates on the unsigned copy $alias as SQL: ready, of the current layout, with no newer copy. */
    private static function openCopy(Builder $q, string $alias): Builder
    {
        $q->where("{$alias}.status", 'ready')->where("{$alias}.stage", 'unsigned')->whereNull("{$alias}.deleted_at")
            ->whereNotExists(fn (Builder $r) => $r->selectRaw('1')->from('hr_form_exports as newer')->whereColumn('newer.regenerated_from_id', "{$alias}.id"));
        $q->where(function (Builder $q) use ($alias): void {
            foreach (PdfType::cases() as $type) {
                $q->orWhere(fn (Builder $q) => $q->where("{$alias}.form_type", $type->value)->where("{$alias}.template_version", $type->templateVersion()));
            }
        });

        return $q;
    }

    /** Sign's refusals in order: 422 a line the paper lacks, 404 not visible, 403 the line's permission, 409 the copy's state, old layout or a newer copy, then the paper's own rule. */
    private function signGate(stdClass $source, string $line, Authenticatable $actor, bool $lock): void
    {
        $type = PdfType::from((string) $source->form_type);
        if (! in_array($line, $type->signLines(), true)) {
            throw ValidationException::withMessages(['line' => __('errors.pdf_line_missing')]);
        }
        $permission = PdfType::signPermission($line);
        // a site manager reaches only their own employees' papers, whatever line they name
        if (! $this->shows($source, $actor, $this->ownerOf($actor, 'hr_forms.view') ?? $this->ownerOf($actor, $permission))) {
            throw new ModelNotFoundException;
        }
        if (! $this->maySign($actor, $line)) {
            throw AuthorizationRefused::of($permission);
        }
        if ($source->stage !== 'unsigned' || $source->status !== 'ready' || ! self::currentLayout($source)
            || DB::table('hr_form_exports')->where('regenerated_from_id', $source->id)->exists()) {
            throw new ConcurrencyConflict;
        }
        // the letters print the manager's name on the line: only that manager's signature stands beside it
        $named = $line === 'manager' ? json_decode((string) $source->snapshot, true, flags: JSON_THROW_ON_ERROR)['manager'] ?? null : null;
        if ($named !== null && $named !== DB::table('users')->where('id', $actor->getAuthIdentifier())->value('name')) {
            throw new ConcurrencyConflict;
        }
        self::document($type)->signRule($source, $lock);
    }

    /** Retry's refusals in order: 403 no permission (generate for an unsigned row, a sign permission of its lines for a signed one), 404 not visible, 409 state or old layout. */
    private function retryable(stdClass $row, Authenticatable $actor): void
    {
        if ($row->stage === 'signed') {
            // any signer of the paper's lines may render its signed copy again
            $held = array_values(array_filter(PdfType::from((string) $row->form_type)->signLines(), fn (string $line) => $this->maySign($actor, $line)));
            $permission = isset($held[0]) ? PdfType::signPermission($held[0]) : throw AuthorizationRefused::of(PdfType::signPermission(PdfType::from((string) $row->form_type)->signLines()[0] ?? 'hr'));
        } else {
            $permission = 'hr_forms.generate';
        }
        if (! $this->authorize->decide($actor, $permission)->granted()) {
            throw AuthorizationRefused::of($permission);
        }
        if (! $this->shows($row, $actor, $this->ownerOf($actor, $permission))) {
            throw new ModelNotFoundException;
        }
        if ($row->status !== 'failed' || ! self::currentLayout($row)) {
            throw new ConcurrencyConflict;
        }
    }

    private static function currentLayout(stdClass $row): bool
    {
        return (int) $row->template_version === PdfType::from((string) $row->form_type)->templateVersion();
    }

    /** True or false for an advance (the copy with or without the salary; a snapshot older than the flag has the salary), true for a payslip, null for the types that never carry pay. */
    public static function showsPay(stdClass $row): ?bool
    {
        // papers that print a wage: the payslip, the end-of-service bonus (the last wage and the bonus), the offer letter (the salary)
        if (in_array($row->form_type, [PdfType::Payslip->value, PdfType::EndOfService->value, PdfType::JobOffer->value], true)) {
            return true;
        }

        return $row->form_type === PdfType::AdvanceRequest->value
            ? (json_decode((string) $row->snapshot, true, flags: JSON_THROW_ON_ERROR)['shows_pay'] ?? true) !== false
            : null;
    }

    /** The read gates on one row: pay, and for an own-scope caller the type's ownScope() and the employee in reach on the request's date. */
    private function shows(stdClass $row, Authenticatable $actor, ?string $scope): bool
    {
        if (self::showsPay($row) === true && ! $this->canViewPay($actor)) {
            return false;
        }
        if ($scope === null) {
            return true;
        }
        $requestDate = json_decode((string) $row->snapshot, true, flags: JSON_THROW_ON_ERROR)['request_date'] ?? null;

        return PdfType::from((string) $row->form_type)->ownScope() && $row->employee_id !== null
            && $this->employees->isManagedBy((string) $row->employee_id, $scope, $requestDate);
    }

    /** The site manager signs at own scope (reach is checked apart); HR and the CEO only at scope all. */
    private function maySign(Authenticatable $actor, string $line): bool
    {
        $permission = PdfType::signPermission($line);

        return $line === 'manager' ? $this->authorize->decide($actor, $permission)->granted() : $this->holdsAll($actor, $permission);
    }

    private function holdsAll(Authenticatable $actor, string $permission): bool
    {
        return $this->authorize->decide($actor, $permission)->allows(Scope::All);
    }

    /** RequestScope semantics for one permission: the caller's id when it is held below All only, else null (not held is refused separately). */
    private function ownerOf(Authenticatable $actor, string $permission): ?string
    {
        $decision = $this->authorize->decide($actor, $permission);

        return $decision->granted() && ! $decision->allows(Scope::All) ? (string) $actor->getAuthIdentifier() : null;
    }

    /** The developer behind a view-as session, else null. */
    private static function impersonator(): ?string
    {
        $viewer = Auth::user();

        return $viewer instanceof User ? $viewer->viewAs?->byId : null;
    }

    /**
     * Type-strict and in any key order: the snapshot holds every normalised field with the identical value.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $fields
     */
    private static function sameFields(array $snapshot, array $fields): bool
    {
        $stored = array_intersect_key($snapshot, $fields);
        ksort($stored);
        ksort($fields);

        return $stored === $fields;
    }

    private static function passes(callable $check): bool
    {
        try {
            $check();

            return true;
        } catch (AuthorizationRefused|ConcurrencyConflict|ModelNotFoundException) {
            return false;
        }
    }

    /**
     * Reserves $count consecutive serials of the type in the caller's transaction and returns the first; a rollback frees them.
     * The counter row is locked, so concurrent callers queue behind it.
     */
    public function reserveSerials(PdfType $type, int $count): int
    {
        DB::table('hr_form_serial_counters')->insertOrIgnore(['form_type' => $type->value, 'last_serial' => 0]);
        $counter = DB::table('hr_form_serial_counters')->where('form_type', $type->value);
        $first = (int) $counter->lockForUpdate()->firstOrFail()->last_serial + 1;
        $counter->update(['last_serial' => $first + $count - 1]);

        return $first;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  int|null  $serial  one already reserved with reserveSerials(); null reserves the next one
     */
    public function storeUnsigned(PdfType $type, ?string $employee, string $actor, string $key, array $snapshot, ?string $previousId, ?string $periodId = null, ?int $serial = null): stdClass
    {
        $id = (string) Str::uuid7();
        $now = now();
        $serial ??= $this->reserveSerials($type, 1);
        DB::table('hr_form_exports')->insert([
            'id' => $id, 'form_type' => $type->value, 'serial_number' => $serial,
            'stage' => 'unsigned', 'status' => 'pending', 'employee_id' => $employee,
            'requested_by' => $actor, 'idempotency_key' => $key, 'template_version' => $type->templateVersion(),
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'storage_path' => "hr-forms/{$id}.pdf", 'regenerated_from_id' => $previousId, 'payroll_period_id' => $periodId,
            'created_by' => $actor, 'updated_by' => $actor, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $this->find($id);
    }

    /** @param  string|null  $periodId  a payslip's subject is the employee within one payroll period */
    public function subjectRows(PdfType $type, string $subjectId, ?string $periodId = null): Builder
    {
        return DB::table('hr_form_exports')->where('form_type', $type->value)->where(self::document($type)->subjectColumn(), $subjectId)
            ->when($periodId, fn (Builder $q, string $period) => $q->where('payroll_period_id', $period));
    }

    /**
     * The served types (all four by default). Rows of the nine postponed form types stay in the table but are never served (owner, 2026-11-13).
     *
     * @param  (callable(PdfType): bool)|null  $which
     * @return list<string>
     */
    private static function served(?callable $which = null): array
    {
        return array_column(array_filter(PdfType::cases(), $which), 'value');
    }
}
