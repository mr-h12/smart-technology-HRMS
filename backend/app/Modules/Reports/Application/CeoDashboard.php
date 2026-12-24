<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Leave\Domain\CashoutStatus;
use App\Modules\Leave\Domain\LeaveStatus;
use App\Modules\Leave\Infrastructure\Eloquent\LeaveRequest;
use App\Modules\Leave\Infrastructure\Eloquent\LeaveYearDecision;
use App\Modules\Payroll\Application\AdvanceLedger;
use App\Modules\Payroll\Domain\Component;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use Carbon\CarbonImmutable;

/**
 * «لوحة المدير العام» (docs/superpowers/specs/2026-12-15-ceo-dashboard-design.md): a calendar month's headcount, payroll and site cost
 * against the month before, the costliest sites, and on the current month what today holds and what waits for the CEO. A closed or
 * approved period reads its frozen snapshot; an open one is an estimate computed now (owner, 2026-12-15). With a site, only the
 * people who worked there count (owner, 2026-12-15).
 */
final class CeoDashboard
{
    public const TOP_SITES = 5;

    /** The rows of «العمالة والفلوس» in order: each group, the workers together, and everyone. */
    private const LABOR_ROWS = [
        'day_laborer' => [EmployeeType::DayLaborer],
        'permanent_worker' => [EmployeeType::PermanentWorker],
        'workers' => [EmployeeType::DayLaborer, EmployeeType::PermanentWorker],
        'engineer' => [EmployeeType::Engineer],
        'office' => [EmployeeType::Office],
        'total' => [EmployeeType::DayLaborer, EmployeeType::PermanentWorker, EmployeeType::Engineer, EmployeeType::Office],
    ];

    /** @var array<string, array{group: string, start: string, end: string, state: string, included: bool, estimate: bool, lines: list<array<string, mixed>>}> */
    private array $loaded = [];

    public function __construct(private readonly SiteLaborCost $cost, private readonly AdvanceLedger $advances) {}

    /**
     * The office period holding the 25th, then the site cost periods of the month (SiteLaborCost::monthPeriods).
     *
     * @return non-empty-list<Period>
     */
    public static function monthPeriods(string $month): array
    {
        return [Period::containing(EmployeeType::Office, "{$month}-25"), ...SiteLaborCost::monthPeriods($month)];
    }

    /** @return array<string, mixed> */
    public function show(string $month, ?string $siteId): array
    {
        $today = now('Africa/Cairo')->toDateString();
        $previous = CarbonImmutable::parse("{$month}-01")->subMonth()->format('Y-m');
        $now = $this->month($month, $siteId);
        $before = $this->month($previous, $siteId);

        return [
            'month' => $month,
            'previous_month' => $previous,
            'site_id' => $siteId,
            'periods' => $now['periods'],
            'headcount' => [...$now['headcount'], 'previous' => $before['headcount']['total']],
            'payroll' => ['groups' => array_map(fn (array $g) => [...$g, 'previous' => $before['payroll'][$g['group']]['amount']], array_values($now['payroll'])),
                'total' => self::total($now['payroll']), 'previous' => self::total($before['payroll'])],
            'labor' => $siteId === null ? self::labor($now, $before) : null,   // a payment belongs to a person, not to a site
            'top_sites' => $siteId === null ? array_slice($now['sites'], 0, self::TOP_SITES) : [],
            'site_total' => $now['site_total'],
            'site_total_previous' => $before['site_total'],
            'today' => substr($today, 0, 7) === $month ? $this->today($today, $siteId) : null,
            'approvals' => [
                'escalated_leave' => LeaveRequest::where('status', LeaveStatus::Escalated->value)->count(),
                'pending_cashouts' => LeaveYearDecision::where('cashout_status', CashoutStatus::Pending->value)->count(),
                // a closed payroll period waits for the CEO's approval (owner, 2026-12-15)
                'payroll' => PayrollPeriod::where('state', 'closed')->orderBy('period_start')->orderBy('employee_type')->get(['employee_type', 'period_start', 'period_end'])
                    ->map(fn (PayrollPeriod $r) => ['group' => (string) $r->employee_type, 'start' => self::date($r->period_start), 'end' => self::date($r->period_end)])->values()->all(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function month(string $month, ?string $siteId): array
    {
        $loaded = array_map($this->load(...), self::monthPeriods($month));
        $siteKey = $siteId === null ? null : 'site:'.$siteId;
        $report = $this->cost->reportOf(array_values(array_filter($loaded, fn (array $l) => $l['group'] !== EmployeeType::Office->value)));
        $siteRow = $siteKey === null ? null : (array_values(array_filter($report['rows'], fn (array $r) => $r['key'] === $siteKey))[0] ?? null);
        $siteCost = [];
        foreach ($siteRow['people'] ?? [] as $p) {
            $siteCost[$p['employee_id']] = $p['cost'];
        }

        /** @var array<string, array<string, true>> $people */
        $people = [];
        /** @var array<string, numeric-string> $amount */
        $amount = [];
        $estimate = [];
        $included = [];
        foreach (EmployeeType::cases() as $type) {
            [$people[$type->value], $amount[$type->value], $estimate[$type->value], $included[$type->value]] = [[], '0', false, false];
        }
        foreach ($loaded as $l) {
            $g = $l['group'];
            $estimate[$g] = $estimate[$g] || $l['estimate'];
            $included[$g] = $included[$g] || $l['included'];
            foreach ($l['lines'] as $line) {
                $id = (string) $line['employee']['id'];
                if ($siteId === null) {
                    $people[$g][$id] = true;
                    $amount[$g] = Money::add($amount[$g], SiteLaborCost::num($line['components'][Component::Net->value]['final'] ?? '0'));
                } elseif (self::workedAt($line, $siteId)) {
                    $people[$g][$id] = true;
                }
            }
        }
        if ($siteId !== null) {
            // the site's cost per group: each person's share of its row, by the group of the line it came from
            foreach ($report['employees'] as $e) {
                if (isset($siteCost[$e['id']])) {
                    $amount[$e['group']] = Money::add($amount[$e['group']], $siteCost[$e['id']]);
                }
            }
            unset($amount[EmployeeType::Office->value], $people[EmployeeType::Office->value]);
        }
        $payroll = [];
        foreach ($amount as $g => $a) {
            $payroll[$g] = ['group' => $g, 'amount' => Money::round6($a), 'estimate' => $estimate[$g], 'included' => $included[$g]];
        }

        $first = "{$month}-01";
        $last = CarbonImmutable::parse($first)->endOfMonth()->toDateString();
        $sites = array_values(array_filter($report['rows'], fn (array $r) => $r['kind'] === 'site'));
        usort($sites, fn (array $a, array $b) => bccomp($b['cost'], $a['cost'], 6) ?: strcmp((string) $a['name_ar'], (string) $b['name_ar']));

        return [
            'periods' => array_map(fn (array $l) => array_diff_key($l, ['lines' => true]), $loaded),
            'people' => $people,
            'money' => $siteId === null ? $this->money($loaded) : [],
            'headcount' => [
                'groups' => array_map(fn (string $g) => ['group' => $g, 'count' => count($people[$g])], array_keys($people)),
                'total' => count(array_replace([], ...array_values($people))),   // one person in two groups (a type change) counts once
                'hired' => $siteId === null ? Employee::whereBetween('hire_date', [$first, $last])->count() : null,
                'left' => $siteId === null ? Employee::whereBetween('termination_date', [$first, $last])->count() : null,
            ],
            'payroll' => $payroll,
            'sites' => array_map(fn (array $r) => ['site_id' => $r['site_id'], 'name_ar' => $r['name_ar'], 'name_en' => $r['name_en'], 'days' => $r['days'], 'people' => count($r['people']), 'cost' => $r['cost']], $sites),
            'site_total' => $siteRow !== null ? $siteRow['cost'] : ($siteId === null ? Money::round6(Money::sum('0', ...array_column($sites, 'cost'))) : '0.000000'),
        ];
    }

    /**
     * What each group was paid for the month's periods (as «التقارير» counts it) and the advances it was given in their dates. `settled`:
     * every period with people in it is approved, so its payments may have been made. A person whose type changed inside overlapping
     * periods is on two sheets: the advance counts once, in the group they belonged to that day.
     *
     * @param  list<array{group: string, start: string, end: string, state: string, included: bool, estimate: bool, lines: list<array<string, mixed>>}>  $loaded
     * @return array<string, array{paid: numeric-string, advances: numeric-string, settled: bool}>
     */
    private function money(array $loaded): array
    {
        $groups = array_column(EmployeeType::cases(), 'value');
        /** @var array<string, numeric-string> $paid */
        $paid = array_fill_keys($groups, '0');
        $advances = $paid;
        $settled = array_fill_keys($groups, true);
        $given = [];
        foreach ($loaded as $l) {
            $g = $l['group'];
            $employed = [];
            foreach ($l['lines'] as $line) {
                $employed[(string) $line['employee']['id']] = array_column(array_filter((array) ($line['days'] ?? []),
                    fn (array $d) => in_array($d['state'], ['work', 'open', 'leave', 'missing'], true)), 'date', 'date');
            }
            $ids = array_map(strval(...), array_keys($employed));
            if ($ids === []) {
                continue;
            }
            $settled[$g] = $settled[$g] && $l['state'] === 'approved';
            $paid[$g] = Money::add($paid[$g], HrReports::paid($l, $ids));
            foreach ($this->advances->given($ids, $l['start'], $l['end']) as $a) {
                $own = isset($employed[$a['employee_id']][$a['date']]);
                if (! isset($given[$a['key']]) || ($own && ! $given[$a['key']]['own'])) {
                    $given[$a['key']] = ['group' => $g, 'amount' => $a['amount'], 'own' => $own];
                }
            }
        }
        foreach ($given as $a) {
            $advances[$a['group']] = Money::add($advances[$a['group']], $a['amount']);
        }
        $out = [];
        foreach ($groups as $g) {
            $out[$g] = ['paid' => $paid[$g], 'advances' => $advances[$g], 'settled' => $settled[$g]];
        }

        return $out;
    }

    /**
     * The month's people and money beside the month before, per row of LABOR_ROWS.
     *
     * @param  array<string, mixed>  $now
     * @param  array<string, mixed>  $before
     * @return list<array<string, mixed>>
     */
    private static function labor(array $now, array $before): array
    {
        $rows = [];
        foreach (self::LABOR_ROWS as $key => $types) {
            $groups = array_map(fn (EmployeeType $t) => $t->value, $types);
            // one person in two groups counts once in a joint row
            $people = fn (array $m) => count(array_replace([], ...array_map(fn (string $g) => $m['people'][$g], $groups)));
            $sum = fn (array $m, string $k) => Money::sum('0', ...array_map(fn (string $g) => $k === 'net' ? $m['payroll'][$g]['amount'] : $m['money'][$g][$k], $groups));
            $settled = fn (array $m) => array_reduce($groups, fn (bool $all, string $g) => $all && $m['money'][$g]['settled'], true);
            $pair = fn (string $k) => ['now' => Money::round6($sum($now, $k)), 'previous' => Money::round6($sum($before, $k)), 'change' => Money::round6(Money::sub($sum($now, $k), $sum($before, $k)))];
            $rows[] = [
                'key' => $key,
                'estimate' => array_reduce($groups, fn (bool $any, string $g) => $any || $now['payroll'][$g]['estimate'], false),
                'people' => ['now' => $people($now), 'previous' => $people($before), 'change' => $people($now) - $people($before)],
                'net' => $pair('net'),
                'paid' => [...$pair('paid'), 'settled' => $settled($now), 'previous_settled' => $settled($before)],
                'advances' => $pair('advances'),
            ];
        }

        return $rows;
    }

    /**
     * Today's day of each person, from the period of each group that holds today: present (a work or open day), absent (`absent`),
     * another leave day-type, or not recorded yet. With a site: the people present there.
     *
     * @return array<string, mixed>
     */
    private function today(string $today, ?string $siteId): array
    {
        $groups = [];
        foreach (EmployeeType::cases() as $type) {
            if ($siteId !== null && $type === EmployeeType::Office) {
                continue;
            }
            $counts = ['group' => $type->value, 'present' => 0, 'absent' => 0, 'leave' => 0, 'missing' => 0];
            foreach ($this->load(Period::containing($type, $today))['lines'] as $line) {
                $day = array_values(array_filter((array) ($line['days'] ?? []), fn (array $d) => $d['date'] === $today))[0] ?? null;
                $state = $day['state'] ?? null;
                $present = $state === 'work' || $state === 'open';
                if ($siteId !== null) {
                    $counts['present'] += $present && $day['site_id'] === $siteId ? 1 : 0;

                    continue;
                }
                $key = match (true) {
                    $present => 'present',
                    $state === 'leave' => $day['leave_code'] === 'absent' ? 'absent' : 'leave',
                    $state === 'missing' => 'missing',
                    default => null,   // not employed today
                };
                if ($key !== null) {
                    $counts[$key]++;
                }
            }
            $groups[] = $counts;
        }

        return ['date' => $today, 'groups' => $groups];
    }

    /** @return array{group: string, start: string, end: string, state: string, included: bool, estimate: bool, lines: list<array<string, mixed>>} */
    private function load(Period $p): array
    {
        return $this->loaded[$p->group->value.'|'.$p->start] ??= $this->cost->load($p, true);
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

    /** @param  array<string, array{amount: numeric-string, estimate: bool}>  $payroll */
    private static function total(array $payroll): string
    {
        return Money::round6(Money::sum('0', ...array_column($payroll, 'amount')));
    }

    private static function date(mixed $v): string
    {
        return $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : substr((string) $v, 0, 10);
    }
}
