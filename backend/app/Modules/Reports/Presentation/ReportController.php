<?php

declare(strict_types=1);

namespace App\Modules\Reports\Presentation;

use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Reports\Application\HrReports;
use App\Modules\Reports\Application\HrReportsExport;
use App\Modules\Reports\Application\HrReportsPdf;
use App\Modules\Reports\Application\HrReportTable;
use App\Support\Http\ApiEnvelope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** «التقارير» (`report.view`): headcount, attendance, leave, payroll and turnover for a month-to-month range, on screen, or one report as .xlsx or PDF. */
final class ReportController
{
    public function __construct(private readonly HrReports $reports, private readonly HrReportsExport $export, private readonly HrReportsPdf $pdf) {}

    public function show(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, $this->reports->show(...$this->filters($request)));
    }

    public function export(Request $request): BinaryFileResponse
    {
        $report = $this->report($request);
        $filters = $this->filters($request);

        return response()->download($this->export->file($report, $this->reports->show(...$filters)), "{$report}-{$filters[0]}-{$filters[1]}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            ->deleteFileAfterSend();
    }

    /** The PDF of the current figures of one report: `ready` or `pending`, `none` or `failed` until asked again. */
    public function pdfState(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, $this->pdf->state($this->report($request), $this->filters($request)));
    }

    /** Asks for the PDF: 200 `ready` when its file exists, else 202 `pending` (queued once). */
    public function pdfRequest(Request $request): JsonResponse
    {
        $result = $this->pdf->request($this->report($request), $this->filters($request));

        return ApiEnvelope::single($request, $result, $result['status'] === 'ready' ? 200 : 202);
    }

    public function pdfDownload(Request $request): StreamedResponse
    {
        $report = $this->report($request);
        $filters = $this->filters($request);
        $path = $this->pdf->file($report, $filters);
        abort_if($path === null, 404);

        return Storage::disk('local')->download($path, "{$report}-{$filters[0]}-{$filters[1]}.pdf", ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function report(Request $request): string
    {
        return (string) $request->validate(['report' => ['required', Rule::in(HrReportTable::REPORTS)]])['report'];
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
