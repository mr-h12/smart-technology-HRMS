<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Presentation;

use App\Modules\Attendance\Application\AttendanceGrid;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollPayouts;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Payroll\Application\PayrollSummary;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * One group's payroll for one period (design 2026-11-09, "API and screen"). The employee must be on the group's sheet for the period,
 * else 404 (PayrollSheet). There is no `.own` scope, so a route needs only its permission.
 */
final class PayrollController
{
    public function __construct(private readonly PayrollSheet $sheet, private readonly AttendanceGrid $grid, private readonly PayrollClose $closing, private readonly PayrollPayouts $payouts, private readonly PayrollSummary $summary) {}

    /** All four groups' sheets for the month (their periods ending in it), `site_id` as on the sheet. */
    public function summary(Request $request): JsonResponse
    {
        $q = $request->validate(['month' => ['required', 'date_format:Y-m'], 'site_id' => ['sometimes', 'uuid', 'exists:sites,id,deleted_at,NULL']]);

        return ApiEnvelope::single($request, $this->summary->month($q['month'], $q['site_id'] ?? null));
    }

    public function sheet(Request $request, string $group, string $periodStart): JsonResponse
    {
        $q = $request->validate(['site_id' => ['sometimes', 'uuid', 'exists:sites,id,deleted_at,NULL']]);
        $p = $this->period($group, $periodStart);
        $ids = isset($q['site_id']) ? $this->grid->idsAtSite($p, $q['site_id'], false) : null;

        return ApiEnvelope::single($request, $this->sheet->sheet($p, $ids));
    }

    public function employee(Request $request, string $group, string $periodStart, string $employee): JsonResponse
    {
        return ApiEnvelope::single($request, $this->sheet->employee($this->period($group, $periodStart), $employee));
    }

    /** PUT semantics: a field left out is cleared. `version` is the entry's as read, null while it has none. */
    public function entry(Request $request, string $group, string $periodStart, string $employee): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $data = $request->validate(PayrollRules::entry($p->group, $request->all()));

        return ApiEnvelope::single($request, $this->sheet->saveEntry($p, $employee, $data, isset($data['version']) ? (int) $data['version'] : null));
    }

    /** `override` would name PHP's #[Override] class, which the router takes for an invokable controller. */
    public function addOverride(Request $request, string $group, string $periodStart, string $employee): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $data = $request->validate(PayrollRules::override($p->group, $request->input('component')), [], ['amount' => __('validation.attributes.value')]);

        return ApiEnvelope::single($request, $this->sheet->addOverride($p, $employee, $data['component'], $data['amount'], $data['reason']), 201);
    }

    /** Reverts the override to the computed value. */
    public function revertOverride(Request $request, string $group, string $periodStart, string $employee, string $override): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $data = $request->validate(PayrollRules::REVERT);

        return ApiEnvelope::single($request, $this->sheet->revertOverride($p, $employee, $override, $data['reason']));
    }

    public function close(Request $request, string $group, string $periodStart): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $data = $request->validate(PayrollRules::CLOSE);
        $this->closing->close($p, $data['version'] === null ? null : (int) $data['version']);

        return ApiEnvelope::single($request, $this->sheet->sheet($p));
    }

    public function withdraw(Request $request, string $group, string $periodStart): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $data = $request->validate(PayrollRules::WITHDRAW);
        $this->closing->withdraw($p, (int) $data['version'], $data['reason'] ?? null);

        return ApiEnvelope::single($request, $this->sheet->sheet($p));
    }

    public function approve(Request $request, string $group, string $periodStart): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $data = $request->validate(PayrollRules::APPROVE);
        $this->closing->approve($p, (int) $data['version']);

        return ApiEnvelope::single($request, $this->sheet->sheet($p));
    }

    public function refuse(Request $request, string $group, string $periodStart): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $data = $request->validate(PayrollRules::REFUSE);
        $this->closing->refuse($p, (int) $data['version'], $data['reason']);

        return ApiEnvelope::single($request, $this->sheet->sheet($p));
    }

    public function reopen(Request $request, string $group, string $periodStart): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $data = $request->validate(PayrollRules::REFUSE);
        $this->closing->reopen($p, (int) $data['version'], $data['reason']);

        return ApiEnvelope::single($request, $this->sheet->sheet($p));
    }

    public function recordPayment(Request $request, string $group, string $periodStart): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $d = $request->validate(PayrollRules::PAYMENT);
        $this->payouts->record($p, self::version($d), $d['employee_id'], $d['amount'], $d['paid_on'], $d['method'], $d['note'] ?? null);

        return ApiEnvelope::single($request, $this->sheet->sheet($p));
    }

    public function recordBulk(Request $request, string $group, string $periodStart): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $d = $request->validate(PayrollRules::BULK);
        $skipped = $this->payouts->recordBulk($p, self::version($d), $d['employee_ids'], $d['paid_on'], $d['method'], $d['note'] ?? null);

        return ApiEnvelope::single($request, $this->sheet->sheet($p), 200, ['skipped' => $skipped]);
    }

    public function cancelPayment(Request $request, string $group, string $periodStart, string $payment): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $d = $request->validate(PayrollRules::CANCEL);
        $this->payouts->cancel($p, self::version($d), $payment, $d['reason']);

        return ApiEnvelope::single($request, $this->sheet->sheet($p));
    }

    /** @param array<string, mixed> $data */
    private static function version(array $data): ?int
    {
        return $data['version'] === null ? null : (int) $data['version'];
    }

    /** The route's group and period start; a date that does not start one of the group's periods is a 422, as on the attendance pages. */
    private function period(string $group, string $start): Period
    {
        Validator::make(['group' => $group], ['group' => [Rule::enum(EmployeeType::class)]])->validate();

        return $this->grid->periodAt(EmployeeType::from($group), $start);
    }
}
