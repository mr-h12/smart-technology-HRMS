<?php

declare(strict_types=1);

namespace App\Modules\Messages\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Messages\Domain\MessageKind;
use App\Modules\Payroll\Application\PayslipSource;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Pdf\Application\Types\PayslipRows;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The payslip «مفردات المرتب» as a WhatsApp message (owner, 2026-12-16): for an approved period only, one message per employee in its
 * approved snapshot, written from the same rows as the payslip PDF (PayslipRows). Each is logged on the employee's file and opened
 * through wa.me, HR presses send. An employee with no mobile, or whose net HR overrode (the rows no longer add up, as the PDF refuses),
 * is skipped and named.
 */
final class PayslipMessages
{
    /** How many approved periods the page offers. */
    private const PERIODS = 24;

    public function __construct(private readonly PayslipSource $source, private readonly EmployeeMessages $messages) {}

    /** @return list<array{group: string, start: string, end: string}> the approved periods, newest first */
    public function periods(): array
    {
        return array_values(PayrollPeriod::where('state', 'approved')->orderByDesc('period_end')->orderBy('employee_type')->limit(self::PERIODS)
            ->get(['employee_type', 'period_start', 'period_end'])
            ->map(fn (PayrollPeriod $p) => ['group' => (string) $p->employee_type, 'start' => self::day($p->period_start), 'end' => self::day($p->period_end)])->all());
    }

    /**
     * @return array{batch_id: string, sent: list<array<string, mixed>>, skipped: list<array{id: string, name_ar: string, reason: string}>}
     */
    public function send(EmployeeType $group, string $start): array
    {
        $period = Period::startingAt($group, $start);
        $id = $this->source->current($period)['id'] ?? throw ValidationException::withMessages(['period_start' => __('messages.payslip_not_approved')]);
        $lines = $this->source->currentLines($id) ?? throw ValidationException::withMessages(['period_start' => __('messages.payslip_not_approved')]);

        return DB::transaction(function () use ($group, $period, $lines): array {
            $ids = array_map(fn (array $l) => (string) $l['employee']['id'], $lines);
            $employees = Employee::whereIn('id', $ids)->get(['id', 'name_ar', 'phone'])->keyBy('id');
            $prepared = $skipped = [];
            foreach ($lines as $line) {
                $e = $employees->get((string) $line['employee']['id']);
                if ($e === null) {
                    continue;
                }
                if (! filled($e->phone)) {
                    $skipped[] = ['id' => (string) $e->id, 'name_ar' => (string) $e->name_ar, 'reason' => 'no_phone'];

                    continue;
                }
                try {
                    $rows = PayslipRows::of($group->value, $line['components']);
                } catch (PayrollRefused) {
                    $skipped[] = ['id' => (string) $e->id, 'name_ar' => (string) $e->name_ar, 'reason' => 'net_overridden'];

                    continue;
                }
                $prepared[] = ['employee' => $e, 'body' => self::text((string) $e->name_ar, $period, $rows)];
            }

            return [...$this->messages->logEach($prepared, MessageKind::Payslip->value), 'skipped' => $skipped];
        });
    }

    /**
     * The message: the period, each non-zero row under additions or deductions, then the totals and the net, as the PDF prints them.
     *
     * @param  array{rows: list<array{key: string, kind: 'add'|'deduct', amount: numeric-string}>, additions: numeric-string, deductions: numeric-string, net: numeric-string}  $slip
     */
    public static function text(string $name, Period $period, array $slip): string
    {
        $t = fn (string $key, array $args = []) => (string) __("messages.payslip.{$key}", $args, 'ar');
        [$year, $month] = explode('-', $period->end);
        $date = fn (string $d) => str_replace('-', '/', $d);
        $lines = [$t('title', ['name' => $name]), $t('period', ['month' => (int) $month.'/'.$year, 'start' => $date($period->start), 'end' => $date($period->end)])];
        foreach (['add' => 'additions_head', 'deduct' => 'deductions_head'] as $kind => $head) {
            $items = array_filter($slip['rows'], fn (array $r) => $r['kind'] === $kind && bccomp($r['amount'], '0', 6) !== 0);
            if ($items !== []) {
                $lines[] = '';
                $lines[] = $t($head);
                foreach ($items as $r) {
                    $lines[] = '• '.(PayslipRows::LABELS[$r['key']] ?? $r['key']).': '.Money::round2($r['amount']);
                }
            }
        }
        $lines[] = '';
        $lines[] = $t('additions', ['amount' => Money::round2($slip['additions'])]);
        $lines[] = $t('deductions', ['amount' => Money::round2($slip['deductions'])]);
        $lines[] = $t('net', ['amount' => Money::round2($slip['net'])]);

        return implode("\n", $lines);
    }

    private static function day(mixed $value): string
    {
        return substr((string) $value, 0, 10);
    }
}
