<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Payroll\Domain\Money;
use App\Modules\Reports\Domain\ReportAmount;
use App\Modules\Sites\Domain\LeaveCode;
use App\Modules\Sites\Infrastructure\Eloquent\Site;

/**
 * One report of «التقارير» as labelled tables (design 2026-12-16), in a given language: the Excel file and the PDF print the same
 * figures. An amount is a ReportAmount (a decimal string rounded to 2 decimals); a count stays an int.
 */
final class HrReportTable
{
    public const REPORTS = ['headcount', 'attendance', 'leave', 'payroll', 'turnover'];

    /**
     * @param  array<string, mixed>  $data  HrReports::show()
     * @return array{title: string, scope: list<string>, note: ?string, sections: list<array{heading: ?string, header: list<string>, rows: list<list<string|int|ReportAmount|null>>, totals: list<list<string|int|ReportAmount|null>>}>}
     */
    public static function build(string $report, array $data, string $locale): array
    {
        $t = fn (string $key, array $args = []) => (string) __("reports.hr.{$key}", $args, $locale);
        $group = fn (string $g) => (string) __("errors.employee_type.{$g}", [], $locale);
        $leaveName = fn (string $c) => (string) __("attendance.leave_name.{$c}", [], $locale);
        $amount = fn (string $v) => new ReportAmount(Money::round2(SiteLaborCost::num($v)));
        $en = $locale === 'en';
        /** @var list<string> $groups */
        $groups = $data['groups'];

        $scope = [$t('range', ['from' => $data['from'], 'to' => $data['to']])];
        if ($data['type'] !== null) {
            $scope[] = $t('type').': '.$group((string) $data['type']);
        }
        if ($data['site_id'] !== null) {
            $site = Site::whereKey((string) $data['site_id'])->first();
            $scope[] = $t('site').': '.(string) (($en ? $site?->name_en : null) ?: $site?->name_ar);
        }
        $estimated = [];
        foreach ($data['months'] as $m) {
            foreach ($m['periods'] as $p) {
                if ($p['estimate']) {
                    $estimated[$m['month']] = true;
                }
            }
        }
        $note = $estimated !== [] && $report !== 'turnover' ? $t('estimate_note', ['months' => implode('، ', array_keys($estimated))]) : null;

        $sections = [];
        switch ($report) {
            case 'headcount':
                $rows = [];
                foreach ($data['headcount'] as $m) {
                    $rows[] = [$m['month'], ...array_column($m['groups'], 'count'), $m['total']];
                }
                $avg = $data['totals']['headcount'];
                $average = fn (?string $v) => $v === null ? null : new ReportAmount(SiteLaborCost::num($v));
                $sections[] = ['heading' => null, 'header' => [$t('month'), ...array_map($group, $groups), $t('total')], 'rows' => $rows,
                    'totals' => [[$t('monthly_average'), ...array_values(array_map(fn (array $g) => $average($g['average']), $avg['groups'])), $average($avg['average'])]]];
                break;
            case 'attendance':
                $codes = array_map(fn (LeaveCode $c) => $c->value, LeaveCode::cases());
                $rows = [];
                foreach ($data['attendance'] as $m) {
                    foreach ($m['groups'] as $g) {
                        $rows[] = [$m['month'], $group($g['group']), $g['work'], ...array_map(fn (string $c) => $g['codes'][$c] ?? 0, $codes), $g['missing']];
                    }
                }
                $sections[] = ['heading' => null, 'header' => [$t('month'), $t('group'), $t('work'), ...array_map($leaveName, $codes), $t('missing')], 'rows' => $rows,
                    'totals' => array_values(array_map(fn (array $g) => [$t('range_total'), $group($g['group']), $g['work'], ...array_map(fn (string $c) => $g['codes'][$c] ?? 0, $codes), $g['missing']], $data['totals']['attendance']))];
                break;
            case 'leave':
                $rows = [];
                foreach ($data['leave']['months'] as $m) {
                    foreach ($m['groups'] as $g) {
                        $rows[] = [$m['month'], $group($g['group']), ...array_map(fn (string $k) => $g[$k], HrReports::LEAVE_KINDS)];
                    }
                }
                $sections[] = ['heading' => $t('leave_taken'), 'header' => [$t('month'), $t('group'), ...array_map($leaveName, HrReports::LEAVE_KINDS)], 'rows' => $rows,
                    'totals' => array_values(array_map(fn (array $g) => [$t('range_total'), $group($g['group']), ...array_map(fn (string $k) => $g[$k], HrReports::LEAVE_KINDS)], $data['totals']['leave']))];
                $rows = [];
                foreach ($data['leave']['balances'] as $b) {
                    $rows[] = [$b['code'], (string) (($en ? $b['name_en'] : null) ?: $b['name_ar']), $b['type'] === null ? null : $group((string) $b['type']),
                        $b['entitlement'], $b['carried_in'], $b['used'], $b['remaining'], $b['casual_remaining']];
                }
                $sections[] = ['heading' => $t('balances', ['year' => $data['leave']['year']]),
                    'header' => [$t('code'), $t('name'), $t('group'), $t('entitlement'), $t('carried_in'), $t('used'), $t('remaining'), $t('casual_remaining')], 'rows' => $rows, 'totals' => []];
                break;
            case 'payroll':
                $site = (bool) $data['payroll']['site'];
                $rows = [];
                foreach ($data['payroll']['months'] as $m) {
                    foreach ($m['groups'] as $g) {
                        $label = $group($g['group']).($g['estimate'] ? ' ('.$t('estimate').')' : '');
                        $rows[] = $site
                            ? [$m['month'], $label, $g['people'], $amount($g['cost'])]
                            : [$m['month'], $label, $g['people'], $amount($g['earnings']), $amount($g['deductions']), $amount($g['net']), $amount($g['due']), $amount($g['paid']), $amount($g['remaining'])];
                    }
                }
                $totals = [];
                foreach ($data['totals']['payroll'] as $g) {
                    $label = $group($g['group']).($g['estimate'] ? ' ('.$t('estimate').')' : '');
                    $totals[] = $site
                        ? [$t('range_total'), $label, null, $amount($g['cost'])]
                        : [$t('range_total'), $label, null, $amount($g['earnings']), $amount($g['deductions']), $amount($g['net']), $amount($g['due']), $amount($g['paid']), $amount($g['remaining'])];
                }
                $sections[] = ['heading' => null, 'rows' => $rows, 'totals' => $totals, 'header' => $site
                    ? [$t('month'), $t('group'), $t('people'), $t('site_cost')]
                    : [$t('month'), $t('group'), $t('people'), $t('earnings'), $t('deductions'), $t('net'), $t('due'), $t('paid'), $t('remaining_pay')]];
                break;
            case 'turnover':
                $rows = [];
                foreach ($data['turnover'] ?? [] as $m) {
                    foreach ($m['groups'] as $g) {
                        $rows[] = [$m['month'], $group($g['group']), $g['hired'], $g['left']];
                    }
                }
                $sections[] = ['heading' => null, 'header' => [$t('month'), $t('group'), $t('hired'), $t('left')], 'rows' => $rows,
                    'totals' => array_values(array_map(fn (array $g) => [$t('range_total'), $group($g['group']), $g['hired'], $g['left']], $data['totals']['turnover'] ?? []))];
                break;
        }

        return ['title' => $t("title.{$report}"), 'scope' => $scope, 'note' => $note, 'sections' => $sections];
    }
}
