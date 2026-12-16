<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Leave\Application\LeaveBalances;
use App\Modules\Payroll\Application\PayrollPayouts;
use App\Modules\Payroll\Domain\Component;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Sites\Domain\LeaveCode;
use Carbon\CarbonImmutable;

/**
 * «التقارير» (docs/superpowers/specs/2026-12-16-hr-reports-design.md): headcount, attendance, leave, payroll and turnover for each month of a
 * range, read from the month's payroll lines as the CEO dashboard reads them (closed periods from their snapshot, open ones computed now
 * as an estimate). A type keeps one group; a work site keeps the people who worked there in the month (owner, 2026-12-16).
 */
final class HrReports
{
    public const MAX_MONTHS = 12;

    /** The leave codes that are leave kinds, counted as leave taken. */
    public const LEAVE_KINDS = ['annual', 'casual', 'sick', 'unpaid'];

    /** The type in force on the hire date and on the termination date (Employee::TYPE_ON on a column). */
    private const TYPE_ON_HIRE = '(select t.type from employee_type_changes t where t.employee_id = employees.id and t.deleted_at is null and t.effective_from <= employees.hire_date order by t.effective_from desc limit 1)';

    private const TYPE_ON_LEFT = '(select t.type from employee_type_changes t where t.employee_id = employees.id and t.deleted_at is null and t.effective_from <= employees.termination_date order by t.effective_from desc limit 1)';

    /** @var array<string, array{group: string, start: string, end: string, state: string, included: bool, estimate: bool, lines: list<array<string, mixed>>}> */
    private array $loaded = [];

    public function __construct(private readonly SiteLaborCost $cost, private readonly LeaveBalances $balances) {}

    /** @return list<string> the months from $from to $to, both YYYY-MM */
    public static function months(string $from, string $to): array
    {
        $months = [];
        for ($m = CarbonImmutable::parse("{$from}-01"); $m->format('Y-m') <= $to; $m = $m->addMonth()) {
            $months[] = $m->format('Y-m');
        }

        return $months;
    }

    /** @return array<string, mixed> */
    public function show(string $from, string $to, ?string $type, ?string $siteId): array
    {
        $groups = array_values(array_filter(
            EmployeeType::cases(),
            fn (EmployeeType $t) => ($type === null || $t->value === $type) && ($siteId === null || $t !== EmployeeType::Office),
        ));
        $months = [];
        $people = [];
        foreach (self::months($from, $to) as $month) {
            $months[] = $this->month($month, $groups, $siteId, $people);
        }

        $report = [
            'from' => $from, 'to' => $to, 'type' => $type, 'site_id' => $siteId,
            'groups' => array_map(fn (EmployeeType $g) => $g->value, $groups),
            'months' => array_map(fn (array $m) => ['month' => $m['month'], 'periods' => $m['periods']], $months),
            'headcount' => array_map(fn (array $m) => ['month' => $m['month'], ...$m['headcount']], $months),
            'attendance' => array_map(fn (array $m) => ['month' => $m['month'], 'groups' => $m['attendance']], $months),
            'leave' => [
                'months' => array_map(fn (array $m) => ['month' => $m['month'], 'groups' => $m['leave']], $months),
                'year' => (int) substr($to, 0, 4),
                'balances' => $this->balances((int) substr($to, 0, 4), $groups, $siteId === null ? null : array_keys($people)),
            ],
            'payroll' => ['site' => $siteId !== null, 'months' => array_map(fn (array $m) => ['month' => $m['month'], 'groups' => $m['payroll']], $months)],
            'turnover' => $siteId === null ? array_map(fn (string $m) => ['month' => $m, 'groups' => self::turnover($m, $groups)], self::months($from, $to)) : null,
        ];
        $report['totals'] = self::totals($report);

        return $report;
    }

    /**
     * The range's total of each report (owner 2026-12-16): the sum of the months per group for attendance, leave days taken, payroll
     * and turnover (payroll's total is an estimate when a month with people in it is); for headcount, the monthly average over the months that
     * have anyone in them, 2 decimals. Payroll has no people total: the same person is in every month.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private static function totals(array $report): array
    {
        /** @var list<string> $groups */
        $groups = $report['groups'];
        $sum = function (array $months, callable $add) use ($groups): array {
            $out = [];
            foreach ($groups as $g) {
                $total = null;
                foreach ($months as $m) {
                    foreach ($m['groups'] as $row) {
                        if ($row['group'] === $g) {
                            $total = $total === null ? $row : $add($total, $row);
                        }
                    }
                }
                if ($total !== null) {
                    $out[] = $total;
                }
            }

            return $out;
        };
        $ints = fn (array $keys) => function (array $a, array $b) use ($keys): array {
            foreach ($keys as $k) {
                $a[$k] = (int) $a[$k] + (int) $b[$k];
            }

            return $a;
        };

        $counted = array_values(array_filter($report['headcount'], fn (array $m) => $m['total'] > 0));
        $average = fn (array $counts) => $counted === [] ? null : Money::round2(Money::div((string) array_sum($counts), (string) count($counted)));

        return [
            'headcount' => [
                'months' => count($counted),
                'groups' => array_map(fn (string $g) => ['group' => $g, 'average' => $average(array_map(
                    fn (array $m) => (int) (array_column($m['groups'], 'count', 'group')[$g] ?? 0), $counted))], $groups),
                'average' => $average(array_column($counted, 'total')),
            ],
            'attendance' => $sum($report['attendance'], function (array $a, array $b): array {
                $a['work'] += $b['work'];
                $a['missing'] += $b['missing'];
                foreach ($b['codes'] as $code => $n) {
                    $a['codes'][$code] = ($a['codes'][$code] ?? 0) + $n;
                }

                return $a;
            }),
            'leave' => $sum($report['leave']['months'], $ints(self::LEAVE_KINDS)),
            // an open month with nobody in it does not make the total an estimate
            'payroll' => array_map(fn (array $g) => [...$g, 'people' => null], $sum(array_map(fn (array $m) => [...$m, 'groups' => array_map(
                fn (array $g) => [...$g, 'estimate' => $g['estimate'] && $g['people'] > 0], $m['groups'])], $report['payroll']['months']), function (array $a, array $b): array {
                    foreach (['earnings', 'deductions', 'net', 'due', 'paid', 'remaining', 'cost'] as $k) {
                        $a[$k] = Money::round6(Money::add($a[$k], $b[$k]));
                    }
                    $a['estimate'] = $a['estimate'] || $b['estimate'];
                    $a['included'] = $a['included'] || $b['included'];

                    return $a;
                })),
            'turnover' => $report['turnover'] === null ? null : $sum($report['turnover'], $ints(['hired', 'left'])),
        ];
    }

    /**
     * @param  list<EmployeeType>  $groups
     * @param  array<string, true>  $people  every person counted in the range (for the site's balances), filled here
     * @return array<string, mixed>
     */
    private function month(string $month, array $groups, ?string $siteId, array &$people): array
    {
        $values = array_map(fn (EmployeeType $g) => $g->value, $groups);
        $periods = array_values(array_filter(CeoDashboard::monthPeriods($month), fn (Period $p) => in_array($p->group->value, $values, true)));
        $loaded = array_map(fn (Period $p) => $this->loaded[$p->group->value.'|'.$p->start] ??= $this->cost->load($p, true), $periods);

        /** @var array<string, array<string, true>> $seen */
        $seen = [];
        /** @var array<string, array{group: string, work: int, missing: int, codes: array<string, int>}> $attendance */
        $attendance = [];
        /** @var array<string, array<string, int|string>> $leave */
        $leave = [];
        /** @var array<string, array{group: string, estimate: bool, included: bool, people: int, earnings: numeric-string, deductions: numeric-string, net: numeric-string, due: numeric-string, paid: numeric-string, remaining: numeric-string, cost: numeric-string}> $payroll */
        $payroll = [];
        foreach ($values as $g) {
            $seen[$g] = [];
            $attendance[$g] = ['group' => $g, 'work' => 0, 'missing' => 0, 'codes' => array_fill_keys(array_map(fn (LeaveCode $c) => $c->value, LeaveCode::cases()), 0)];
            $leave[$g] = ['group' => $g, ...array_fill_keys(self::LEAVE_KINDS, 0)];
            $payroll[$g] = ['group' => $g, 'estimate' => false, 'included' => false, 'people' => 0, 'earnings' => '0', 'deductions' => '0', 'net' => '0', 'due' => '0', 'paid' => '0', 'remaining' => '0', 'cost' => '0'];
        }

        foreach ($loaded as $l) {
            $g = $l['group'];
            $payroll[$g]['estimate'] = $payroll[$g]['estimate'] || $l['estimate'];
            $payroll[$g]['included'] = $payroll[$g]['included'] || $l['included'];
            $ids = [];
            foreach ($l['lines'] as $line) {
                if ($siteId !== null && ! self::workedAt($line, $siteId)) {
                    continue;
                }
                $id = (string) $line['employee']['id'];
                $ids[] = $id;
                $seen[$g][$id] = true;
                $people[$id] = true;
                $att = $attendance[$g];
                $kinds = $leave[$g];
                foreach ((array) ($line['days'] ?? []) as $d) {
                    if ($d['state'] === 'work' || $d['state'] === 'open') {
                        $att['work']++;
                    } elseif ($d['state'] === 'missing') {
                        $att['missing']++;
                    } elseif ($d['state'] === 'leave') {
                        $code = (string) $d['leave_code'];
                        $att['codes'][$code] = ($att['codes'][$code] ?? 0) + 1;
                        if (in_array($code, self::LEAVE_KINDS, true)) {
                            $kinds[$code] = (int) $kinds[$code] + 1;
                        }
                    }   // any other state: not employed that day
                }
                [$attendance[$g], $leave[$g]] = [$att, $kinds];
                if ($siteId === null) {
                    self::addLine($payroll[$g], $line);
                }
            }
            if ($siteId === null) {
                $payroll[$g]['paid'] = Money::add($payroll[$g]['paid'], self::paid($l, $ids));
            }
        }

        if ($siteId !== null) {
            $report = $this->cost->reportOf($loaded);
            $row = array_values(array_filter($report['rows'], fn (array $r) => $r['key'] === 'site:'.$siteId))[0] ?? null;
            $byPerson = array_column($row['people'] ?? [], 'cost', 'employee_id');
            foreach ($report['employees'] as $e) {
                if (isset($byPerson[$e['id']], $payroll[$e['group']])) {
                    $payroll[$e['group']]['cost'] = Money::add($payroll[$e['group']]['cost'], $byPerson[$e['id']]);
                }
            }
        }
        foreach ($payroll as $g => $p) {
            $p['people'] = count($seen[$g]);
            $p['remaining'] = Money::sub($p['due'], $p['paid']);
            foreach (['earnings', 'deductions', 'net', 'due', 'paid', 'remaining', 'cost'] as $k) {
                $p[$k] = Money::round6($p[$k]);
            }
            $payroll[$g] = $p;
        }

        return [
            'month' => $month,
            'periods' => array_map(fn (array $l) => array_diff_key($l, ['lines' => true]), $loaded),
            'headcount' => [
                'groups' => array_map(fn (string $g) => ['group' => $g, 'count' => count($seen[$g])], $values),
                'total' => count(array_replace([], ...array_values($seen))),   // a type change in the month counts once
            ],
            'attendance' => array_values($attendance),
            'leave' => array_values($leave),
            'payroll' => array_values($payroll),
        ];
    }

    /**
     * Earnings, deductions, net and due of one line, from the final values (overrides included).
     *
     * @param  array<string, mixed>  $payroll
     * @param  array<string, mixed>  $line
     */
    private static function addLine(array &$payroll, array $line): void
    {
        foreach ((array) $line['components'] as $key => $c) {
            $sign = Component::tryFrom((string) $key)?->sign() ?? 0;
            $final = SiteLaborCost::num($c['final'] ?? '0');
            if ($sign > 0) {
                $payroll['earnings'] = Money::add($payroll['earnings'], $final);
            } elseif ($sign < 0) {
                $payroll['deductions'] = Money::add($payroll['deductions'], $final);
            }
        }
        $net = SiteLaborCost::num($line['components'][Component::Net->value]['final'] ?? '0');
        $payroll['net'] = Money::add($payroll['net'], $net);
        $payroll['due'] = Money::add($payroll['due'], PayrollPayouts::dueOf($net));
    }

    /**
     * The payments not cancelled in one period for these people.
     *
     * @param  array{group: string, start: string}  $loaded
     * @param  list<string>  $ids
     * @return numeric-string
     */
    private static function paid(array $loaded, array $ids): string
    {
        $period = PayrollPeriod::where(['employee_type' => $loaded['group'], 'period_start' => $loaded['start']])->value('id');
        if ($period === null || $ids === []) {
            return '0';
        }

        return SiteLaborCost::num((string) (PayrollPayment::where('payroll_period_id', $period)->whereIn('employee_id', $ids)->whereNull('cancelled_at')->sum('amount') ?: '0'));
    }

    /**
     * Hired and left in the month, per group by the type in force on the hire or termination date.
     *
     * @param  list<EmployeeType>  $groups
     * @return list<array{group: string, hired: int, left: int}>
     */
    private static function turnover(string $month, array $groups): array
    {
        $first = "{$month}-01";
        $last = CarbonImmutable::parse($first)->endOfMonth()->toDateString();
        $hired = self::countByType('hire_date', self::TYPE_ON_HIRE, $first, $last);
        $left = self::countByType('termination_date', self::TYPE_ON_LEFT, $first, $last);

        return array_map(fn (EmployeeType $g) => ['group' => $g->value, 'hired' => $hired[$g->value] ?? 0, 'left' => $left[$g->value] ?? 0], $groups);
    }

    /**
     * @param  literal-string  $typeOn
     * @return array<string, int> type => people whose $column falls in the dates
     */
    private static function countByType(string $column, string $typeOn, string $first, string $last): array
    {
        return Employee::query()->withoutGlobalScopes()->whereBetween($column, [$first, $last])
            ->selectRaw($typeOn.' as type_on, count(*) as n')->groupByRaw('type_on')->pluck('n', 'type_on')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * Each monthly employee's balance in the year, as the «الأرصدة» tab reads it; with a site, only the people who worked there.
     *
     * @param  list<EmployeeType>  $groups
     * @param  list<string>|null  $only
     * @return list<array<string, mixed>>
     */
    private function balances(int $year, array $groups, ?array $only): array
    {
        $rows = [];
        foreach ($groups as $g) {
            if (! $g->isMonthly()) {
                continue;
            }
            $page = 1;
            do {
                $result = $this->balances->list($year, $g->value, null, 100, $page++, null);
                foreach ($result['data'] as $r) {
                    if ($only === null || in_array((string) $r['id'], $only, true)) {
                        $rows[] = [
                            'id' => $r['id'], 'code' => $r['code'], 'name_ar' => $r['name_ar'], 'name_en' => $r['name_en'], 'type' => $r['type'],
                            'entitlement' => $r['entitlement'] ?? null, 'carried_in' => $r['carried_in'] ?? 0, 'used' => $r['used'] ?? 0,
                            'remaining' => $r['remaining'] ?? null, 'casual_remaining' => $r['casual_remaining'] ?? null,
                        ];
                    }
                }
            } while ($result['pagination']['has_next_page']);
        }
        usort($rows, fn (array $a, array $b) => $a['code'] <=> $b['code']);

        return $rows;
    }

    /** @param  array<string, mixed>  $line */
    private static function workedAt(array $line, string $siteId): bool
    {
        foreach ((array) ($line['days'] ?? []) as $d) {
            if (in_array($d['state'], ['work', 'open'], true) && $d['site_id'] === $siteId) {
                return true;
            }
        }

        return false;
    }
}
