<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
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
        ]];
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
