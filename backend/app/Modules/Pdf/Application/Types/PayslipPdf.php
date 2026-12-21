<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Sites\Infrastructure\Eloquent\Site;
use Illuminate\Database\Query\Builder;
use stdClass;

/** The payslip («مفردات مرتب»): one row per employee and approved period, issued by PayslipIssuer, never signed. */
final class PayslipPdf implements PdfDocument
{
    public function rules(): array
    {
        return [];
    }

    public function normalise(array $fields): array
    {
        return $fields;
    }

    /**
     * @param  array<string, mixed>  $fields  the issuer's payload: {line, period: {id, group, start, end, number}, payments: {employee id: [{method, paid_on}]}, company_insurance_number}
     */
    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
    {
        $employee = Employee::withTrashed()->findOrFail($subjectId);
        ['line' => $line, 'period' => $period] = $fields;
        $account = trim((string) $employee->bank_account);
        $notes = array_map(fn (array $payment) => $payment['method'] === 'bank_transfer'
            ? ['kind' => 'bank_transfer', 'date' => $payment['paid_on'], ...($account === '' ? [] : ['account' => $account])]
            : ['kind' => 'cash', 'date' => $payment['paid_on']], $fields['payments'][$subjectId] ?? []);
        if ($notes === []) {
            $notes = [$employee->pay_method === 'bank' ? ['kind' => 'will_bank', ...($account === '' ? [] : ['account' => $account])] : ['kind' => 'will_cash']];
        }

        return [$subjectId, [
            'name_ar' => $employee->name_ar, 'name_en' => $employee->name_en, 'code' => (string) $employee->code, 'gender' => $employee->gender,
            'national_id' => $employee->national_id, 'insurance_no' => $employee->insurance_no,
            'company_insurance_number' => (string) $fields['company_insurance_number'],
            'group' => $period['group'], 'period_start' => $period['start'], 'period_end' => $period['end'], 'snapshot_number' => $period['number'],
            ...PayslipRows::of($period['group'], $line['components'], (string) $employee->code),
            'notes' => $notes, 'shows_pay' => true, 'payroll_period_id' => $period['id'],
            ...($period['group'] === 'day_laborer' ? ['days' => self::days($line['days'] ?? [])] : []),
            ...(($period['stamps'] ?? []) === [] ? [] : ['stamps' => $period['stamps']]),
        ]];
    }

    /**
     * A day laborer's days, as the Excel sheet printed them above its totals (owner, 2026-12-18): the site, or the day type, and the
     * day's amounts from the approved snapshot.
     *
     * @param  list<array{date: string, state: string, leave_code: ?string, site_id: ?string, parts: array<string, string>, day_cost: string}>  $days
     * @return list<array{date: string, place: string, wages: string, allowance: string, transport: string, overtime: string, lateness: string, total: string}>
     */
    private static function days(array $days): array
    {
        $sites = Site::withTrashed()->whereKey(array_values(array_filter(array_column($days, 'site_id'))))->pluck('name_ar', 'id')->all();

        return array_map(fn (array $d): array => [
            'date' => $d['date'],
            'place' => match (true) {
                $d['leave_code'] !== null => AttendanceSheetPdf::DAY_TYPES[$d['leave_code']] ?? $d['leave_code'],
                $d['state'] === 'work' || $d['state'] === 'open' => (string) ($sites[$d['site_id']] ?? AttendanceSheetPdf::DAY_TYPES['present']),
                default => AttendanceSheetPdf::DAY_TYPES[$d['state']] ?? $d['state'],
            },
            ...array_combine(['wages', 'allowance', 'transport', 'overtime', 'lateness'], array_map(fn (string $k) => (string) ($d['parts'][$k] ?? '0'), ['wages', 'allowance', 'transport', 'overtime', 'lateness'])),
            'total' => $d['day_cost'],
        ], $days);
    }

    public function subjectColumn(): string
    {
        return 'employee_id';
    }

    public function view(array $snapshot): array
    {
        return ['pdf.payslip', ['title' => 'مفردات مرتب', 'period' => ['start' => $snapshot['period_start'], 'end' => $snapshot['period_end']]]];
    }

    /** Signable as soon as the copy is: no rule of its own. */
    public function signRule(stdClass $export, bool $lock): void {}

    /** No rule of its own. */
    public function signable(Builder $exports): Builder
    {
        return $exports;
    }
}
