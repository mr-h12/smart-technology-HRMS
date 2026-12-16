<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Payroll\Domain\Money;
use App\Modules\Reports\Infrastructure\XlsxReportWriter;
use App\Modules\Sites\Domain\LeaveCode;
use App\Modules\Sites\Infrastructure\Eloquent\Site;

/** One report of «التقارير» as an .xlsx of one sheet: a title line naming the range and filters, then the report's table (design 2026-12-16). */
final class HrReportsExport
{
    public const REPORTS = ['headcount', 'attendance', 'leave', 'payroll', 'turnover'];

    public function __construct(private readonly XlsxReportWriter $writer) {}

    /**
     * @param  array<string, mixed>  $data  HrReports::show()
     * @return string the path of a temp file; the caller deletes it
     */
    public function file(string $report, array $data): string
    {
        $t = fn (string $key, array $args = []) => (string) __("reports.hr.{$key}", $args);
        $group = fn (string $g) => (string) __("errors.employee_type.{$g}");
        $amount = fn (string $v) => (float) Money::round2(SiteLaborCost::num($v));
        /** @var list<string> $groups */
        $groups = $data['groups'];

        $title = [$t("title.{$report}").' — '.$t('range', ['from' => $data['from'], 'to' => $data['to']])];
        if ($data['type'] !== null) {
            $title[] = $t('type').': '.$group((string) $data['type']);
        }
        if ($data['site_id'] !== null) {
            $site = Site::whereKey((string) $data['site_id'])->first();
            $title[] = $t('site').': '.(string) ((app()->getLocale() === 'en' ? $site?->name_en : null) ?: $site?->name_ar);
        }
        $rows = [[implode(' — ', $title)]];
        $estimated = [];
        foreach ($data['months'] as $m) {
            foreach ($m['periods'] as $p) {
                if ($p['estimate']) {
                    $estimated[] = $m['month'];
                }
            }
        }
        if ($estimated !== [] && in_array($report, ['headcount', 'attendance', 'leave', 'payroll'], true)) {
            $rows[] = [$t('estimate_note', ['months' => implode('، ', array_unique($estimated))])];
        }
        $head = count($rows);

        switch ($report) {
            case 'headcount':
                $rows[] = [$t('month'), ...array_map($group, $groups), $t('total')];
                foreach ($data['headcount'] as $m) {
                    $rows[] = [$m['month'], ...array_column($m['groups'], 'count'), $m['total']];
                }
                break;
            case 'attendance':
                $codes = array_map(fn (LeaveCode $c) => $c->value, LeaveCode::cases());
                $rows[] = [$t('month'), $t('group'), $t('work'), ...array_map(fn (string $c) => (string) __("attendance.leave_name.{$c}"), $codes), $t('missing')];
                foreach ($data['attendance'] as $m) {
                    foreach ($m['groups'] as $g) {
                        $rows[] = [$m['month'], $group($g['group']), $g['work'], ...array_map(fn (string $c) => $g['codes'][$c] ?? 0, $codes), $g['missing']];
                    }
                }
                break;
            case 'leave':
                $rows[] = [$t('month'), $t('group'), ...array_map(fn (string $k) => (string) __("attendance.leave_name.{$k}"), HrReports::LEAVE_KINDS)];
                foreach ($data['leave']['months'] as $m) {
                    foreach ($m['groups'] as $g) {
                        $rows[] = [$m['month'], $group($g['group']), ...array_map(fn (string $k) => $g[$k], HrReports::LEAVE_KINDS)];
                    }
                }
                $rows[] = [];
                $rows[] = [$t('balances', ['year' => $data['leave']['year']])];
                $rows[] = [$t('code'), $t('name'), $t('group'), $t('entitlement'), $t('carried_in'), $t('used'), $t('remaining'), $t('casual_remaining')];
                foreach ($data['leave']['balances'] as $b) {
                    $rows[] = [$b['code'], (app()->getLocale() === 'en' ? $b['name_en'] : null) ?: $b['name_ar'], $b['type'] === null ? null : $group((string) $b['type']),
                        $b['entitlement'], $b['carried_in'], $b['used'], $b['remaining'], $b['casual_remaining']];
                }
                break;
            case 'payroll':
                $site = $data['payroll']['site'];
                $rows[] = $site
                    ? [$t('month'), $t('group'), $t('people'), $t('site_cost')]
                    : [$t('month'), $t('group'), $t('people'), $t('earnings'), $t('deductions'), $t('net'), $t('due'), $t('paid'), $t('remaining_pay')];
                foreach ($data['payroll']['months'] as $m) {
                    foreach ($m['groups'] as $g) {
                        $label = $group($g['group']).($g['estimate'] ? ' ('.$t('estimate').')' : '');
                        $rows[] = $site
                            ? [$m['month'], $label, $g['people'], $amount($g['cost'])]
                            : [$m['month'], $label, $g['people'], $amount($g['earnings']), $amount($g['deductions']), $amount($g['net']), $amount($g['due']), $amount($g['paid']), $amount($g['remaining'])];
                    }
                }
                break;
            case 'turnover':
                $rows[] = [$t('month'), $t('group'), $t('hired'), $t('left')];
                foreach ($data['turnover'] ?? [] as $m) {
                    foreach ($m['groups'] as $g) {
                        $rows[] = [$m['month'], $group($g['group']), $g['hired'], $g['left']];
                    }
                }
                break;
        }

        return $this->writer->write([['name' => $t("title.{$report}"), 'rows' => $rows, 'bold' => [0, $head], 'freeze' => $head + 1]]);
    }
}
