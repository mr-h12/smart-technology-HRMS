<?php

declare(strict_types=1);

namespace App\Modules\Reports\Presentation;

use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Reports\Application\HrReports;
use App\Modules\Reports\Application\HrReportsExport;
use App\Support\Http\ApiEnvelope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** «التقارير» (`report.view`): headcount, attendance, leave, payroll and turnover for a month-to-month range, on screen or one report as .xlsx. */
final class ReportController
{
    public function __construct(private readonly HrReports $reports, private readonly HrReportsExport $export) {}

    public function show(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, $this->reports->show(...$this->filters($request)));
    }

    public function export(Request $request): BinaryFileResponse
    {
        $report = $request->validate(['report' => ['required', Rule::in(HrReportsExport::REPORTS)]])['report'];
        $filters = $this->filters($request);

        return response()->download($this->export->file($report, $this->reports->show(...$filters)), "{$report}-{$filters[0]}-{$filters[1]}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            ->deleteFileAfterSend();
    }

    /** @return array{string, string, ?string, ?string} from, to, type, site */
    private function filters(Request $request): array
    {
        $q = $request->validate([
            'from' => ['required', 'date_format:Y-m'],
            'to' => ['required', 'date_format:Y-m'],
            'type' => ['nullable', Rule::enum(EmployeeType::class)],
            'site_id' => ['nullable', 'uuid', Rule::exists('sites', 'id')->where('kind', 'work')],
        ]);
        $current = now('Africa/Cairo')->format('Y-m');
        if ($q['to'] > $current) {
            throw ValidationException::withMessages(['to' => __('reports.hr.future_month')]);
        }
        $months = CarbonImmutable::parse("{$q['from']}-01")->diffInMonths(CarbonImmutable::parse("{$q['to']}-01"), false) + 1;
        if ($months < 1 || $months > HrReports::MAX_MONTHS) {
            throw ValidationException::withMessages(['from' => __('reports.hr.too_long', ['max' => HrReports::MAX_MONTHS])]);
        }

        return [$q['from'], $q['to'], $q['type'] ?? null, $q['site_id'] ?? null];
    }
}
