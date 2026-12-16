<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Payroll\Domain\Money;
use App\Modules\Reports\Domain\ReportAmount;
use App\Modules\Reports\Infrastructure\XlsxReportWriter;

/**
 * The site labor cost report as an .xlsx (design 2026-12-15): «ملخص المواقع» (which periods it covers, then each row's days, people
 * and cost, then the total) and «المواقع × الأفراد» (each row's cost per person, as the Excel's SUMIF matrix).
 */
final class SiteLaborCostExport
{
    public function __construct(private readonly XlsxReportWriter $writer) {}

    /**
     * @param  array{periods: list<array{group: string, start: string, end: string, state: string, included: bool}>, rows: list<array<string, mixed>>, employees: list<array<string, mixed>>, total: numeric-string}  $report
     * @return string the path of a temp file; the caller deletes it
     */
    public function file(array $report, string $title): string
    {
        $t = fn (string $key, array $args = []) => (string) __("reports.site_cost.{$key}", $args);
        $en = app()->getLocale() === 'en';
        $name = fn (array $r) => match ($r['kind']) {
            'unrecorded', 'unallocated' => $t($r['kind']),
            default => (string) (($en ? $r['name_en'] : null) ?: $r['name_ar'] ?: $r['leave_code'] ?: $r['site_id']),
        };
        $person = fn (array $e) => (($en ? $e['name_en'] : null) ?: $e['name_ar'])." ({$e['code']})";
        $amount = self::amount(...);

        $summary = [[$title]];
        foreach ($report['periods'] as $p) {
            $args = ['group' => $t("group.{$p['group']}"), 'start' => $p['start'], 'end' => $p['end'], 'state' => $t("state.{$p['state']}")];
            $summary[] = [$t($p['included'] ? 'included' : 'left_out', $args)];
        }
        $head = count($summary);
        $summary[] = [$t('site'), $t('days'), $t('people'), $t('cost')];
        foreach ($report['rows'] as $r) {
            $summary[] = [$name($r), $r['days'], count($r['people']), $amount($r['cost'])];
        }
        $summary[] = [$t('total'), array_sum(array_column($report['rows'], 'days')), count($report['employees']), $amount($report['total'])];

        $matrix = [[$t('site'), ...array_map($person, $report['employees']), $t('total')]];
        foreach ($report['rows'] as $r) {
            $cells = array_column($r['people'], 'cost', 'employee_id');
            $matrix[] = [$name($r), ...array_map(fn (array $e) => isset($cells[$e['id']]) ? $amount($cells[$e['id']]) : null, $report['employees']), $amount($r['cost'])];
        }
        /** @var array<string, numeric-string> $byPerson */
        $byPerson = [];
        foreach ($report['rows'] as $r) {
            foreach ($r['people'] as $p) {
                $byPerson[$p['employee_id']] = Money::add($byPerson[$p['employee_id']] ?? '0', $p['cost']);
            }
        }
        $matrix[] = [$t('total'), ...array_map(fn (array $e) => $amount($byPerson[$e['id']] ?? '0'), $report['employees']), $amount($report['total'])];

        return $this->writer->write([
            ['name' => $t('title'), 'rows' => $summary, 'bold' => [0, $head, count($summary) - 1], 'freeze' => $head + 1],
            ['name' => $t('matrix'), 'rows' => $matrix, 'bold' => [0, count($matrix) - 1], 'freeze' => 1],
        ]);
    }

    /** @param  numeric-string  $v */
    private static function amount(string $v): ReportAmount
    {
        return new ReportAmount(Money::round2($v));
    }
}
