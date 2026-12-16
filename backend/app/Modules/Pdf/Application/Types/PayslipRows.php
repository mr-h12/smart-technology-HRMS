<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Payroll\Domain\Component;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;

/** The rows a payslip prints, from a snapshot line's components (design 2026-11-29, decision 4). Labels live in the view. */
final class PayslipRows
{
    /** Template rows after the insured basic and incentives, as [printed key, component key]; the office's tower prints as «بدل انتقالات». */
    private const TEMPLATE = [
        'office' => [['travel', 'travel'], ['overtime', 'overtime'], ['transport', 'tower']],
        'field' => [['overtime', 'overtime'], ['transport', 'transport'], ['outside', 'outside']],
    ];

    private const DEDUCTIONS = ['lateness', 'advances', 'absence'];

    /** The Arabic label of each printed row: the template's wording first, the payroll components after it (the PDF and the WhatsApp message). */
    public const LABELS = [
        'insured_basic' => 'الراتب الأساسي', 'incentives' => 'حوافز', 'travel' => 'بدل سفر', 'overtime' => 'وقت أضافى', 'transport' => 'بدل انتقالات',
        'outside' => 'خارج الإسكندرية', 'lateness' => 'تأخير', 'advances' => 'سلفه', 'absence' => 'غياب',
        'wages' => 'اليوميات', 'allowance' => 'بدل', 'tower' => 'بدل انتقالات البرج', 'bonus' => 'مكافأة', 'leave_cashout' => 'صرف نقدي للإجازات', 'unpaid_leave' => 'إجازة بدون أجر',
        'sick_cut' => 'خصم الإجازة المرضية', 'not_employed' => 'أيام خارج فترة العمل', 'deduction' => 'خصم', 'negligence' => 'خصم الإهمال',
        'insurance_employee' => 'التأمينات (حصة الموظف)', 'income_tax' => 'ضريبة كسب العمل',
    ];

    /** Never an extra row: split into the first two rows, a company cost, or the result. */
    private const NEVER = ['salary', 'net', 'insurance_company', 'incentives', 'insured_basic'];

    /**
     * The one rule of «net overridden»: the line's printed rows no longer add up to its net. The bulk issuer and the bundle both ask `of()`.
     *
     * @param  array<string, array{computed: numeric-string, override: mixed, final: numeric-string}>  $components
     */
    public static function netOverridden(string $group, array $components): bool
    {
        try {
            self::of($group, $components);

            return false;
        } catch (PayrollRefused $e) {
            return $e->reason === PayrollRefusal::PayslipNetMismatch ? true : throw $e;
        }
    }

    /**
     * @param  array<string, array{computed: numeric-string, override: mixed, final: numeric-string}>  $components
     * @param  string  $code  the employee code, named in the refusal
     * @return array{rows: list<array{key: string, kind: 'add'|'deduct', amount: numeric-string}>, additions: numeric-string, deductions: numeric-string, net: numeric-string}
     *
     * @throws PayrollRefused additions minus deductions differ from the snapshot net (HR overrode the net)
     */
    public static function of(string $group, array $components, string $code = ''): array
    {
        $final = fn (string $key): string => self::amount($components[$key]['final'] ?? '0');
        $template = self::TEMPLATE[$group === 'office' ? 'office' : 'field'];

        // The engines derive incentives from the computed salary; the payslip derives it from the final values so an overridden salary still sums.
        $rows = [['insured_basic', 'add', $final('insured_basic')], ['incentives', 'add', Money::round6(Money::sub($final('salary'), $final('insured_basic')))]];
        foreach ($template as [$printed, $key]) {
            $rows[] = [$printed, 'add', $final($key)];
        }
        foreach (self::DEDUCTIONS as $key) {
            $rows[] = [$key, 'deduct', $final($key)];
        }

        $printedKeys = [...array_map(fn (array $r) => $r[0], $rows), ...array_column($template, 1)];
        foreach ($components as $key => $component) {
            $sign = Component::tryFrom($key)?->sign() ?? 0;
            if ($sign === 0 || in_array($key, self::NEVER, true) || in_array($key, $printedKeys, true) || bccomp(self::amount($component['final']), '0', 6) === 0) {
                continue;
            }
            $rows[] = [$key, $sign > 0 ? 'add' : 'deduct', $final($key)];
        }

        $additions = $deductions = '0';
        foreach ($rows as [, $kind, $amount]) {
            $kind === 'add' ? $additions = Money::add($additions, $amount) : $deductions = Money::add($deductions, $amount);
        }
        [$additions, $deductions] = [Money::round6($additions), Money::round6($deductions)];
        $net = Money::round6(Money::sub($additions, $deductions));
        if ($net !== $final('net')) {
            throw PayrollRefused::because(PayrollRefusal::PayslipNetMismatch, [], [
                ['field' => 'employee', 'code' => PayrollRefusal::PayslipNetMismatch->value, 'message' => $code],
            ]);
        }

        return [
            'rows' => array_map(fn (array $r) => ['key' => $r[0], 'kind' => $r[1], 'amount' => $r[2]], $rows),
            'additions' => $additions, 'deductions' => $deductions, 'net' => $net,
        ];
    }

    /** @return numeric-string */
    private static function amount(string $value): string
    {
        return Money::round6(is_numeric($value) ? $value : '0');
    }
}
