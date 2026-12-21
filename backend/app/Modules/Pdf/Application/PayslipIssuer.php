<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Audit\Infrastructure\AuditLog;
use App\Modules\Identity\Application\Rbac\AuthorizeAction;
use App\Modules\Identity\Domain\Rbac\AuthorizationRefused;
use App\Modules\Identity\Domain\Rbac\Scope;
use App\Modules\Payroll\Application\PayslipSource;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Pdf\Application\Types\PayslipPdf;
use App\Modules\Pdf\Domain\PdfType;
use App\Modules\Settings\Application\BusinessRules;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use stdClass;

/** Issues the payslips of one approved payroll period: N rows, N consecutive serials, one transaction (design 2026-11-29). */
final class PayslipIssuer
{
    public function __construct(
        private readonly PayslipSource $source,
        private readonly PdfExports $exports,
        private readonly AuthorizeAction $authorize,
        private readonly BusinessRules $rules,
        private readonly PayslipBundle $bundle,
    ) {}

    /**
     * Every line of the current approved snapshot, or only $employeeId's. A bulk leaves out a line whose net HR overrode (owner,
     * 2026-11-29) and lists it; a single issue for that employee is refused. A replay of the request key returns its rows.
     *
     * @return array{0: list<stdClass>, 1: bool, 2: list<array{employee_id: string, code: 'net_overridden'}>} the rows, whether this call made them, the skipped lines
     */
    public function issue(Period $p, int $version, ?string $employeeId, string $key, Authenticatable $actor, ?string $scope): array
    {
        $this->authorizeIssue($actor, $scope);
        $actorId = (string) $actor->getAuthIdentifier();

        return DB::transaction(function () use ($p, $version, $employeeId, $key, $actorId): array {
            $approved = $this->source->approved($p, $version);
            DB::table('users')->where('id', $actorId)->lockForUpdate()->firstOrFail();
            $lines = $approved['lines'];
            $everyone = array_map(fn (array $line) => (string) $line['employee']['id'], $lines);
            usort($lines, fn (array $a, array $b) => strnatcmp((string) $a['employee']['code'], (string) $b['employee']['code']));
            if ($employeeId !== null) {
                $lines = array_values(array_filter($lines, fn (array $line) => $line['employee']['id'] === $employeeId)) ?: throw new ModelNotFoundException;
            }

            $ids = array_map(fn (array $line) => (string) $line['employee']['id'], $lines);
            $payments = $this->source->payments($approved['period_id'], $ids);
            $company = $this->rules->all()['company_insurance_number'];
            $period = ['id' => $approved['period_id'], 'group' => $p->group->value, 'start' => $p->start, 'end' => $p->end, 'number' => $approved['number'],
                'stamps' => self::stamps(['hr' => $approved['closed_by'], 'ceo' => $approved['decided_by']])];
            $kept = $skipped = [];
            foreach ($lines as $line) {
                $id = (string) $line['employee']['id'];
                try {
                    $kept[$id] = $this->snapshot($id, $line, $period, $payments, $company);
                } catch (PayrollRefused $e) {
                    if ($employeeId !== null || $e->reason !== PayrollRefusal::PayslipNetMismatch) {
                        throw $e;
                    }
                    $skipped[] = ['employee_id' => $id, 'code' => 'net_overridden'];
                }
            }

            $replayed = $this->replay($approved['period_id'], $actorId, $key, $everyone, array_map('strval', array_keys($kept)));
            if ($replayed !== null) {
                return [$replayed, false, $skipped];
            }
            if ($kept === []) {
                return [[], false, $skipped];
            }

            $serial = $this->exports->reserveSerials(PdfType::Payslip, count($kept));
            $rows = [];
            foreach ($kept as $id => $snapshot) {
                $previous = $this->exports->subjectRows(PdfType::Payslip, $id, $approved['period_id'])->where('stage', 'unsigned')->orderByDesc('serial_number')->value('id');
                $row = $this->exports->storeUnsigned(PdfType::Payslip, $id, $actorId, (string) Uuid::uuid5($key, $id), $snapshot,
                    $previous === null ? null : (string) $previous, $approved['period_id'], $serial++);
                // The fields only: the snapshot carries the pay.
                AuditLog::record('CREATED', 'hr_form_exports', (string) $row->id, null, [
                    'form_type' => PdfType::Payslip->value, 'serial_number' => $row->serial_number, 'stage' => 'unsigned',
                    'regenerated_from_id' => $row->regenerated_from_id,
                    'fields' => ['group' => $p->group->value, 'period_start' => $p->start, 'snapshot_number' => $approved['number']],
                ]);
                $rows[] = $row;
            }

            return [$rows, true, $skipped];
        });
    }

    /**
     * The payslips the payroll page lists: the current row of each employee, the snapshot's own and not superseded, in serial order.
     *
     * @return list<stdClass>
     */
    public function current(Period $p, Authenticatable $actor, ?string $scope): array
    {
        if ($scope !== null) {
            throw AuthorizationRefused::of('hr_forms.view');
        }
        if (! $this->exports->canViewPay($actor)) {
            throw AuthorizationRefused::of('employee.view');
        }
        $current = $this->source->current($p);
        if ($current === null) {
            return [];
        }

        return $this->bundle->rowsOf($current['id'], $current['number']);
    }

    private function authorizeIssue(Authenticatable $actor, ?string $scope): void
    {
        if ($scope !== null || ! $this->authorize->decide($actor, 'hr_forms.generate')->allows(Scope::All)) {
            throw AuthorizationRefused::of('hr_forms.generate');
        }
        if (! $this->exports->canViewPay($actor)) {
            throw AuthorizationRefused::of('employee.view');
        }
    }

    /**
     * The payslip's two stamps (owner, 2026-12-18): the HR who closed the period and the CEO who approved it, each with their current
     * signature image. Approving the period is the signature; a signer with no image leaves the line blank, to sign by pen.
     *
     * @param  array{hr: ?string, ceo: ?string}  $signers
     * @return array<string, array{signer_id: string, signature_image_id: string, signature_version: int, signed_at: string}>
     */
    private static function stamps(array $signers): array
    {
        $stamps = [];
        foreach ($signers as $line => $userId) {
            $image = $userId === null ? null : DB::table('hr_signature_images')->where('owner_id', $userId)->whereNull('deleted_at')
                ->orderByDesc('version')->first(['id', 'version']);
            if ($image !== null) {
                $stamps[$line] = ['signer_id' => $userId, 'signature_image_id' => (string) $image->id, 'signature_version' => (int) $image->version, 'signed_at' => now()->toIso8601String()];
            }
        }

        return $stamps;
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $period
     * @param  array<string, list<array{method: string, paid_on: string}>>  $payments
     * @return array<string, mixed>
     */
    private function snapshot(string $employeeId, array $line, array $period, array $payments, string $company): array
    {
        return app(PayslipPdf::class)->snapshot($employeeId, [
            'line' => $line, 'period' => $period, 'payments' => $payments, 'company_insurance_number' => $company,
        ], null, true)[1];
    }

    /**
     * The earlier rows of this request key (deleted ones too: they still hold the key), or null when it is new. The same key for another
     * period, or for another set of employees than the rows it made, is a conflict.
     *
     * @param  list<string>  $everyone  every employee of the snapshot: a key's rows are found whichever of them they were made for
     * @param  list<string>  $expected  the employees this request issues
     * @return list<stdClass>|null
     */
    private function replay(string $periodId, string $actorId, string $key, array $everyone, array $expected): ?array
    {
        $keys = array_map(fn (string $id) => (string) Uuid::uuid5($key, $id), $everyone);
        $found = DB::table('hr_form_exports')->where('requested_by', $actorId)->whereIn('idempotency_key', $keys)->orderBy('serial_number')->get();
        if ($found->isEmpty()) {
            return null;
        }
        $same = $found->every(fn (stdClass $row) => $row->deleted_at === null && $row->payroll_period_id === $periodId)
            && $found->pluck('employee_id')->map(fn ($id) => (string) $id)->sort()->values()->all() === collect($expected)->sort()->values()->all();

        return $same ? array_values($found->all()) : throw new ConcurrencyConflict;
    }
}
