<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Payroll\Domain\Component;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use App\Modules\Sites\Infrastructure\Eloquent\Site;
use UnexpectedValueException;

/**
 * Site labor cost «ملخص المواقع» (calculations §8, docs/superpowers/specs/2026-12-15-site-labor-cost-design.md): Σ day cost per site and
 * per leave type, read from the frozen snapshot of a closed or approved payroll period; the page lists an open period and never computes
 * it, while the CEO dashboard asks for an estimate of it, computed now (design 2026-12-15-ceo-dashboard).
 * An HR override moves the line's net: that difference goes wholly to the site of the employee's last work day in the period, else
 * to the «unallocated» row (owner, 2026-12-15).
 */
final class SiteLaborCost
{
    /** The groups that have a site cost; office staff have none. */
    public const GROUPS = [EmployeeType::Engineer, EmployeeType::PermanentWorker, EmployeeType::DayLaborer];

    private const KIND_ORDER = ['site' => 0, 'leave' => 1, 'unrecorded' => 2, 'unallocated' => 3];

    /**
     * The field groups' period that holds the 25th of the month, then the day laborers' two halves (owner, 2026-12-15).
     *
     * @return non-empty-list<Period>
     */
    public static function monthPeriods(string $month): array
    {
        return [
            Period::containing(EmployeeType::Engineer, "{$month}-25"),
            Period::containing(EmployeeType::PermanentWorker, "{$month}-25"),
            Period::containing(EmployeeType::DayLaborer, "{$month}-01"),
            Period::containing(EmployeeType::DayLaborer, "{$month}-16"),
        ];
    }

    public function __construct(private readonly PayrollSheet $sheet) {}

    /**
     * @param  list<Period>  $periods
     * @return array{periods: list<array{group: string, start: string, end: string, state: string, included: bool}>, rows: list<array<string, mixed>>, employees: list<array<string, mixed>>, total: numeric-string}
     */
    public function report(array $periods): array
    {
        return $this->reportOf(array_map(fn (Period $p) => $this->load($p, false), $periods));
    }

    /**
     * One period's lines: the current snapshot's of a closed or approved period; of an open one, none, or with $estimate the lines
     * computed now.
     *
     * @return array{group: string, start: string, end: string, state: string, included: bool, estimate: bool, lines: list<array<string, mixed>>}
     */
    public function load(Period $p, bool $estimate): array
    {
        $row = PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->first();
        $state = $row === null ? 'open' : (string) $row->state;
        $snapshot = $state === 'open' ? null : PayrollSnapshot::where('payroll_period_id', $row?->getKey())->whereNull('stale_at')->orderByDesc('number')->first();
        $computed = $snapshot === null && $estimate;
        /** @var list<array<string, mixed>> $lines */
        $lines = $snapshot !== null ? array_values((array) ($snapshot->data['lines'] ?? [])) : ($computed ? $this->sheet->compute($p)['lines'] : []);

        return ['group' => $p->group->value, 'start' => $p->start, 'end' => $p->end, 'state' => $state, 'included' => $snapshot !== null || $computed, 'estimate' => $computed, 'lines' => $lines];
    }

    /**
     * The report of periods already loaded (load()).
     *
     * @param  list<array{group: string, start: string, end: string, state: string, included: bool, estimate: bool, lines: list<array<string, mixed>>}>  $loaded
     * @return array{periods: list<array{group: string, start: string, end: string, state: string, included: bool}>, rows: list<array<string, mixed>>, employees: list<array<string, mixed>>, total: numeric-string}
     */
    public function reportOf(array $loaded): array
    {
        $rows = [];
        $employees = [];
        $listed = [];
        foreach ($loaded as $l) {
            $listed[] = ['group' => $l['group'], 'start' => $l['start'], 'end' => $l['end'], 'state' => $l['state'], 'included' => $l['included']];
            foreach ($l['lines'] as $line) {
                $id = (string) $line['employee']['id'];
                $employees[$id] = [...$line['employee'], 'id' => $id, 'group' => $l['group']];
                $this->addLine($rows, $id, $line);
            }
        }

        return ['periods' => $listed, 'rows' => $this->named($rows), 'employees' => self::sortedEmployees($employees), 'total' => Money::round6(Money::sum('0', ...array_column($rows, 'cost')))];
    }

    /**
     * @param  array<string, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $line  a snapshot line: employee, components (computed/final), days
     */
    private function addLine(array &$rows, string $employeeId, array $line): void
    {
        $lastSite = null;
        foreach ((array) ($line['days'] ?? []) as $d) {
            $cost = self::num($d['day_cost']);
            $worked = in_array($d['state'], ['work', 'open'], true) && $d['site_id'] !== null;
            if ($worked) {
                $lastSite = (string) $d['site_id'];
                $key = 'site:'.$lastSite;
            } elseif ($d['leave_code'] !== null) {
                $key = 'leave:'.$d['leave_code'];
            } elseif (bccomp($cost, '0', 6) !== 0) {
                $key = 'unrecorded';
            } else {
                continue;   // not employed, a future day: nothing to show
            }
            self::add($rows, $key, $employeeId, $cost, 1, $worked ? $lastSite : null, $worked ? null : $d['leave_code']);
        }

        $net = $line['components'][Component::Net->value] ?? null;
        $difference = $net === null ? '0' : Money::sub(self::num($net['final']), self::num($net['computed']));
        if (bccomp($difference, '0', 6) !== 0) {
            self::add($rows, $lastSite === null ? 'unallocated' : 'site:'.$lastSite, $employeeId, $difference, 0, $lastSite, null);
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $rows
     * @param  numeric-string  $cost
     */
    private static function add(array &$rows, string $key, string $employeeId, string $cost, int $days, ?string $siteId, ?string $leaveCode): void
    {
        $kind = explode(':', $key)[0];
        $rows[$key] ??= ['key' => $key, 'kind' => $kind, 'site_id' => $siteId, 'leave_code' => $leaveCode, 'days' => 0, 'cost' => '0', 'people' => []];
        $rows[$key]['days'] += $days;
        $rows[$key]['cost'] = Money::add($rows[$key]['cost'], $cost);
        $person = $rows[$key]['people'][$employeeId] ?? ['days' => 0, 'cost' => '0'];
        $rows[$key]['people'][$employeeId] = ['days' => $person['days'] + $days, 'cost' => Money::add($person['cost'], $cost)];
    }

    /**
     * Each row with its names (a site's, or the leave type's `sites` row; deleted ones included), costs rounded to 6 decimals, people
     * as a list by cost, the rows by kind then Arabic name.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function named(array $rows): array
    {
        $sites = Site::withTrashed()->whereKey(array_filter(array_column($rows, 'site_id')))->get(['id', 'name_ar', 'name_en'])->keyBy('id');
        $leaves = Site::withTrashed()->where('kind', 'leave')->whereIn('leave_code', array_filter(array_column($rows, 'leave_code')))
            ->orderBy('deleted_at')->get(['leave_code', 'name_ar', 'name_en'])->unique('leave_code')->keyBy('leave_code');
        $out = [];
        foreach ($rows as $r) {
            $named = $r['site_id'] !== null ? $sites->get($r['site_id']) : ($r['leave_code'] !== null ? $leaves->get($r['leave_code']) : null);
            $people = [];
            foreach ($r['people'] as $id => $p) {
                $people[] = ['employee_id' => (string) $id, 'days' => $p['days'], 'cost' => Money::round6($p['cost'])];
            }
            usort($people, fn (array $a, array $b) => bccomp($b['cost'], $a['cost'], 6) ?: strcmp($a['employee_id'], $b['employee_id']));
            $out[] = [...$r, 'name_ar' => $named?->name_ar, 'name_en' => $named?->name_en, 'cost' => Money::round6($r['cost']), 'people' => $people];
        }
        usort($out, fn (array $a, array $b) => [self::KIND_ORDER[$a['kind']], (string) $a['name_ar'], $a['key']] <=> [self::KIND_ORDER[$b['kind']], (string) $b['name_ar'], $b['key']]);

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $employees
     * @return list<array<string, mixed>>
     */
    private static function sortedEmployees(array $employees): array
    {
        $list = array_values($employees);
        usort($list, fn (array $a, array $b) => [(int) $a['code'], $a['id']] <=> [(int) $b['code'], $b['id']]);

        return $list;
    }

    /**
     * A stored amount, which a jsonb round trip may hand back as a number.
     *
     * @return numeric-string
     */
    public static function num(mixed $v): string
    {
        $s = is_int($v) || is_float($v) || is_string($v) ? (string) $v : '';

        return is_numeric($s) ? $s : throw new UnexpectedValueException('A snapshot amount is not a number.');
    }
}
