<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Presentation;

use App\Modules\Payroll\Application\AdvanceLedger;
use App\Modules\Payroll\Application\AdvanceLimit;
use App\Modules\Payroll\Application\AdvanceRefused;
use App\Modules\Payroll\Application\AdvanceWrites;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The advances ledger API (spec 2026-11-28, "API"). Payroll's permissions, no `.own` scope: a site manager is 403 before anything else.
 * The body is validated before any row is looked up, as in PayrollController.
 */
final class AdvanceController
{
    public function __construct(private readonly AdvanceLedger $ledger, private readonly AdvanceWrites $writes, private readonly AdvanceLimit $limit) {}

    public function show(Request $request, string $employee): JsonResponse
    {
        $q = $request->validate(AdvanceRules::SHOW);

        return ApiEnvelope::single($request, $this->ledger->ledger($employee, $q['as_of'] ?? self::today()));
    }

    /** What the employee may still take on a date, per kind of advance; 422 when not employed then. */
    public function limit(Request $request, string $employee): JsonResponse
    {
        return ApiEnvelope::single($request, $this->limit->on($employee, $request->validate(AdvanceRules::LIMIT)['date']) ?? throw new AdvanceRefused('employee_not_employed'));
    }

    /** Everyone who still owes, by code; `q` matches the code or either name. */
    public function open(Request $request): JsonResponse
    {
        $v = $request->validate(AdvanceRules::OPEN);
        $needle = mb_strtolower(trim((string) ($v['q'] ?? '')));
        $rows = array_values(array_filter($this->ledger->balances(null), fn (array $r) => $needle === ''
            || str_contains(mb_strtolower("{$r['employee']['code']} {$r['employee']['name_ar']} {$r['employee']['name_en']}"), $needle)));
        $perPage = (int) ($v['per_page'] ?? 20);
        $page = (int) ($v['page'] ?? 1);
        $pages = max(1, (int) ceil(count($rows) / $perPage));

        return ApiEnvelope::collection($request, array_slice($rows, ($page - 1) * $perPage, $perPage), [
            'page' => $page, 'per_page' => $perPage, 'total' => count($rows), 'total_pages' => $pages,
            'has_next_page' => $page < $pages, 'has_previous_page' => $page > 1,
        ]);
    }

    public function add(Request $request, string $employee): JsonResponse
    {
        $d = $request->validate(AdvanceRules::add());

        return ApiEnvelope::single($request, $this->writes->addAdvance($employee, $d['date'], $d['amount'], $d['installments'], $d['note'] ?? null, $d['due_date'] ?? null, isset($d['deduct_from_salary']) ? (bool) $d['deduct_from_salary'] : true, $d['idempotency_key']), 201);
    }

    public function plan(Request $request, string $employee): JsonResponse
    {
        $d = $request->validate(AdvanceRules::plan());

        return ApiEnvelope::single($request, $this->writes->setPlan($employee, $d['advance_id'] ?? null, $d['day'] ?? null, $d['installments'], isset($d['version']) ? (int) $d['version'] : null, $d['due_date'] ?? null, isset($d['deduct_from_salary']) ? (bool) $d['deduct_from_salary'] : null));
    }

    public function installments(Request $request, string $employee, string $advance): JsonResponse
    {
        $d = $request->validate(AdvanceRules::installments());

        return ApiEnvelope::single($request, $this->writes->setInstallments($employee, $advance, array_values($d['installments']), (int) $d['version'], $d['day_amount'] ?? null));
    }

    public function repay(Request $request, string $employee): JsonResponse
    {
        $d = $request->validate(AdvanceRules::repayment());

        return ApiEnvelope::single($request, $this->writes->addRepayment($employee, $d['advance_id'] ?? null, $d['day'] ?? null, $d['date'], $d['amount'], $d['note'] ?? null, $d['idempotency_key']), 201);
    }

    public function deleteAdvance(Request $request, string $employee, string $advance): JsonResponse
    {
        $d = $request->validate(AdvanceRules::DELETE);

        return ApiEnvelope::single($request, $this->writes->deleteAdvance($employee, $advance, $d['reason'], (int) $d['version']));
    }

    public function deleteRepayment(Request $request, string $employee, string $repayment): JsonResponse
    {
        $d = $request->validate(AdvanceRules::DELETE);

        return ApiEnvelope::single($request, $this->writes->deleteRepayment($employee, $repayment, $d['reason'], (int) $d['version']));
    }

    private static function today(): string
    {
        return now('Africa/Cairo')->toDateString();
    }
}
