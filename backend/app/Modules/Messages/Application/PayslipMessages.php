<?php

declare(strict_types=1);

namespace App\Modules\Messages\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Messages\Domain\MessageKind;
use App\Modules\Messages\Infrastructure\Eloquent\EmployeeMessage;
use App\Modules\Payroll\Application\PayslipSource;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Pdf\Application\PayslipBundle;
use App\Modules\Pdf\Application\PayslipIssuer;
use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Application\Types\PayslipRows;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use stdClass;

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

    public function __construct(
        private readonly PayslipSource $source,
        private readonly EmployeeMessages $messages,
        private readonly PayslipBundle $bundle,
        private readonly PayslipIssuer $issuer,
    ) {}

    /**
     * The approved periods, newest first, each with how many of its employees a payslip email already went to (queued or sent, not
     * failed), so the page warns before a second send emails them again (owner, 2026-12-18).
     *
     * @return list<array{group: string, start: string, end: string, emailed: int}>
     */
    public function periods(): array
    {
        $periods = PayrollPeriod::where('state', 'approved')->orderByDesc('period_end')->orderBy('employee_type')->limit(self::PERIODS)
            ->get(['id', 'employee_type', 'period_start', 'period_end']);
        $emailed = EmployeeMessage::query()->join('hr_form_exports', 'hr_form_exports.id', '=', 'employee_messages.export_id')
            ->whereIn('hr_form_exports.payroll_period_id', $periods->pluck('id'))
            ->where(['employee_messages.channel' => 'email', 'employee_messages.kind' => MessageKind::Payslip->value])->where('employee_messages.status', '!=', 'failed')
            ->groupBy('hr_form_exports.payroll_period_id')->selectRaw('hr_form_exports.payroll_period_id as period_id, count(distinct employee_messages.employee_id) as n')
            ->pluck('n', 'period_id');

        return array_values($periods->map(fn (PayrollPeriod $p) => [
            'group' => (string) $p->employee_type, 'start' => self::day($p->period_start), 'end' => self::day($p->period_end), 'emailed' => (int) ($emailed[(string) $p->id] ?? 0),
        ])->all());
    }

    /**
     * @return array{batch_id: string, sent: list<array<string, mixed>>, skipped: list<array{id: string, name_ar: string, reason: string}>}
     */
    public function send(EmployeeType $group, string $start, string $key, string $actorId): array
    {
        $period = Period::startingAt($group, $start);
        [, $lines] = $this->approved($period);

        return $this->once($key, $actorId, ['whatsapp', $group->value, $start], function (string $batch) use ($group, $period, $lines): array {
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

            return [...$this->messages->logEach($prepared, MessageKind::Payslip->value, $batch), 'skipped' => $skipped];
        });
    }

    /**
     * The payslip of every employee of the approved period who has an email, by email, the issued payslip PDF attached (owner,
     * 2026-12-16). An employee whose payslip of the current snapshot is not issued yet, or failed to render, gets it issued here (a serial each, rendered on
     * the pdf queue); the send waits for the render. No email, or an overridden net (no payslip PDF), is skipped and named.
     *
     * @return array{batch_id: string, sent: list<array<string, mixed>>, skipped: list<array{id: string, name_ar: string, reason: string}>}
     */
    public function email(EmployeeType $group, string $start, string $key, Authenticatable $actor): array
    {
        $period = Period::startingAt($group, $start);
        [$current, $lines] = $this->approved($period);

        return $this->once($key, (string) $actor->getAuthIdentifier(), ['email', $group->value, $start], function (string $batch) use ($group, $period, $current, $lines, $actor): array {
            $issued = collect($this->bundle->rowsOf($current['id'], $current['number']))->keyBy(fn (stdClass $row) => (string) $row->employee_id);
            $ids = array_map(fn (array $l) => (string) $l['employee']['id'], $lines);
            $employees = Employee::whereIn('id', $ids)->get(['id', 'name_ar', 'gender', 'email'])->keyBy('id');
            $version = (int) PayrollPeriod::whereKey($current['id'])->value('version');
            $prepared = $skipped = [];
            foreach ($lines as $line) {
                $e = $employees->get((string) $line['employee']['id']);
                if ($e === null) {
                    continue;
                }
                $id = (string) $e->id;
                if (! filled($e->email)) {
                    $skipped[] = ['id' => $id, 'name_ar' => (string) $e->name_ar, 'reason' => 'no_email'];

                    continue;
                }
                try {
                    PayslipRows::of($group->value, $line['components']);
                } catch (PayrollRefused) {
                    $skipped[] = ['id' => $id, 'name_ar' => (string) $e->name_ar, 'reason' => 'net_overridden'];

                    continue;
                }
                // A payslip whose render failed is issued again (a new serial that supersedes it), so HR's next send recovers.
                $export = $issued->get($id);
                $export = $export !== null && $export->status !== 'failed' ? $export : $this->issue($period, $version, $id, $actor);
                $prepared[] = ['employee' => $e, 'body' => self::emailText($e, $period), 'export_id' => (string) $export->id];
            }

            return [...$this->messages->logEmails($prepared, $batch), 'skipped' => $skipped];
        });
    }

    /**
     * The approved snapshot of the period, or a 422 when it is not approved.
     *
     * @return array{0: array{id: string, number: int}, 1: list<array<string, mixed>>}
     */
    private function approved(Period $period): array
    {
        $refused = fn () => ValidationException::withMessages(['period_start' => __('messages.payslip_not_approved')]);
        $current = $this->source->current($period) ?? throw $refused();

        return [$current, $this->source->currentLines($current['id']) ?? throw $refused()];
    }

    /**
     * Runs a send once per idempotency key (coding standards §8): the batch id is derived from the key and the actor, so a retried
     * request answers the first send's result (its skipped list too, for a day) instead of logging and sending again. The same key for
     * another channel or period is a conflict.
     *
     * @param  list<string>  $request  channel, group, period start
     * @param  callable(string): array{batch_id: string, sent: list<array<string, mixed>>, skipped: list<array{id: string, name_ar: string, reason: string}>}  $make
     * @return array{batch_id: string, sent: list<array<string, mixed>>, skipped: list<array{id: string, name_ar: string, reason: string}>}
     */
    private function once(string $key, string $actorId, array $request, callable $make): array
    {
        $batch = (string) Uuid::uuid5($key, $actorId);

        return DB::transaction(function () use ($batch, $actorId, $request, $make): array {
            DB::table('users')->where('id', $actorId)->lockForUpdate()->first();
            $cached = Cache::get(self::cacheKey($batch));
            if (is_array($cached)) {
                /** @var array{request: list<string>, result: array{batch_id: string, sent: list<array<string, mixed>>, skipped: list<array{id: string, name_ar: string, reason: string}>}} $cached */
                return $cached['request'] === $request ? $cached['result'] : throw new ConcurrencyConflict;
            }
            if (EmployeeMessage::where('batch_id', $batch)->exists()) {
                return ['batch_id' => $batch, 'sent' => $this->messages->batch($batch), 'skipped' => []];
            }
            $result = $make($batch);
            DB::afterCommit(fn () => Cache::put(self::cacheKey($batch), ['request' => $request, 'result' => $result], now()->addDay()));

            return $result;
        });
    }

    private static function cacheKey(string $batch): string
    {
        return "payslip-send:{$batch}";
    }

    /** Issues one employee's payslip of the current snapshot and queues its render. */
    private function issue(Period $period, int $version, string $employeeId, Authenticatable $actor): stdClass
    {
        [$rows] = $this->issuer->issue($period, $version, $employeeId, (string) Str::uuid7(), $actor, null);
        $row = $rows[0];
        if ($row->status === 'pending') {
            Bus::dispatch(new RenderPdf((string) $row->id));
        }

        return $row;
    }

    /** The email's text: a greeting by gender, the month and its dates, and HR's signature line. */
    public static function emailText(Employee $e, Period $period): string
    {
        [$year, $month] = explode('-', $period->end);
        $date = fn (string $d) => str_replace('-', '/', $d);

        return (string) __('messages.payslip_email.body', [
            'title' => __('messages.payslip_email.'.($e->gender === 'female' ? 'female' : 'male'), [], 'ar'), 'name' => (string) $e->name_ar,
            'month' => (int) $month.'/'.$year, 'start' => $date($period->start), 'end' => $date($period->end),
        ], 'ar');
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
                    $lines[] = '• '.PayslipRows::label($r['key']).': '.Money::round2($r['amount']);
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
