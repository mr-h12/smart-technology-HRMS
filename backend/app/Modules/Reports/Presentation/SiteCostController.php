<?php

declare(strict_types=1);

namespace App\Modules\Reports\Presentation;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Reports\Application\SiteLaborCost;
use App\Modules\Reports\Application\SiteLaborCostExport;
use App\Modules\Reports\Application\SiteLaborCostPdf;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** «ملخص المواقع» (`site_cost.view`): one group period (`group` + `period_start`) or a month of every group (`month`), on screen, as .xlsx or as a PDF. */
final class SiteCostController
{
    public function __construct(private readonly SiteLaborCost $cost, private readonly SiteLaborCostExport $export, private readonly SiteLaborCostPdf $pdf) {}

    public function show(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, $this->cost->report($this->periods($request)));
    }

    public function export(Request $request): BinaryFileResponse
    {
        $periods = $this->periods($request);
        $month = $request->query('month');
        $title = is_string($month)
            ? (string) __('reports.site_cost.month', ['month' => $month])
            : (string) __('reports.site_cost.period', ['group' => __('reports.site_cost.group.'.$periods[0]->group->value), 'start' => $periods[0]->start, 'end' => $periods[0]->end]);
        $name = is_string($month) ? "site-cost-{$month}.xlsx" : "site-cost-{$periods[0]->group->value}-{$periods[0]->start}.xlsx";

        return response()->download($this->export->file($this->cost->report($periods), $title), $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            ->deleteFileAfterSend();
    }

    /** The PDF of the current figures: `ready` or `pending`, `none` or `failed` until asked again. */
    public function pdfState(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, $this->pdf->state($this->periods($request)));
    }

    /** Asks for the PDF: 200 `ready` when its file exists, else 202 `pending` (queued once). */
    public function pdfRequest(Request $request): JsonResponse
    {
        $result = $this->pdf->request($this->periods($request), self::month($request));

        return ApiEnvelope::single($request, $result, $result['status'] === 'ready' ? 200 : 202);
    }

    public function pdfDownload(Request $request): StreamedResponse
    {
        $path = $this->pdf->file($this->periods($request));
        abort_if($path === null, 404);
        $month = self::month($request);
        $name = $month !== null ? "site-cost-{$month}.pdf" : 'site-cost-'.$request->query('group').'-'.$request->query('period_start').'.pdf';

        return Storage::disk('local')->download($path, $name, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private static function month(Request $request): ?string
    {
        $month = $request->query('month');

        return is_string($month) ? $month : null;
    }

    /** @return non-empty-list<Period> */
    private function periods(Request $request): array
    {
        $q = $request->validate([
            'month' => ['required_without:group', 'prohibits:group,period_start', 'date_format:Y-m'],
            'group' => ['required_without:month', Rule::in(array_map(fn (EmployeeType $g) => $g->value, SiteLaborCost::GROUPS))],
            'period_start' => ['required_with:group', 'date_format:Y-m-d'],
        ]);
        if (isset($q['month'])) {
            return SiteLaborCost::monthPeriods($q['month']);
        }
        try {
            return [Period::startingAt(EmployeeType::from($q['group']), $q['period_start'])];
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['period_start' => __('attendance.invalid_period')]);
        }
    }
}
