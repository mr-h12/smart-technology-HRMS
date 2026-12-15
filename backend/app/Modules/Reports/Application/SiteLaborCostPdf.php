<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * «ملخص المواقع» as a PDF (design 2026-12-15, "PDF"): the summary, then each row's people, no signature lines (owner, 2026-12-15). Always
 * Arabic, as every generated PDF. One file per report content, named by its sha1: the same figures are a cache hit, a re-closed period
 * is a new file. Rendered on the `pdf` queue as the payslip bundle; its state lives in the file and two cache keys, never in a table.
 */
final class SiteLaborCostPdf
{
    /** A pending mark outlives the job's timeout, so a worker that died cannot leave a report pending for long. */
    private const PENDING_SECONDS = 600;

    private const FAILED_SECONDS = 86400;

    public const DIRECTORY = 'reports/site-cost';

    public function __construct(private readonly SiteLaborCost $cost) {}

    /**
     * @param  list<Period>  $periods
     * @return array{status: 'none'|'pending'|'ready'|'failed'}
     */
    public function state(array $periods): array
    {
        $report = $this->cost->report($periods);
        if ($report['rows'] === []) {
            return ['status' => 'none'];
        }
        $key = self::key($report);

        return ['status' => match (true) {
            Storage::disk('local')->exists(self::path($key)) => 'ready',
            Cache::has(self::pendingKey($key)) => 'pending',
            Cache::has(self::failedKey($key)) => 'failed',
            default => 'none',
        }];
    }

    /**
     * Ready when the file of these figures exists, else queued once. A scope with no cost is a 422 `scope`.
     *
     * @param  list<Period>  $periods
     * @return array{status: 'ready'|'pending'}
     */
    public function request(array $periods, ?string $month): array
    {
        $report = $this->cost->report($periods);
        if ($report['rows'] === []) {
            throw ValidationException::withMessages(['scope' => __('reports.site_cost.empty')]);
        }
        $key = self::key($report);
        if (Storage::disk('local')->exists(self::path($key))) {
            return ['status' => 'ready'];
        }
        Cache::forget(self::failedKey($key));
        if (Cache::add(self::pendingKey($key), true, self::PENDING_SECONDS)) {
            RenderSiteCostPdf::dispatch(array_map(fn (Period $p) => [$p->group->value, $p->start], $periods), $month, $key);
        }

        return ['status' => 'pending'];
    }

    /**
     * The stored file of the current figures, or null: a file of older figures is never answered.
     *
     * @param  list<Period>  $periods
     */
    public function file(array $periods): ?string
    {
        $report = $this->cost->report($periods);
        $path = $report['rows'] === [] ? null : self::path(self::key($report));

        return $path !== null && Storage::disk('local')->exists($path) ? $path : null;
    }

    /**
     * The job's work: renders and stores the figures that are current now, if they are still the ones asked for.
     *
     * @param  list<array{0: string, 1: string}>  $spec  [group, period start] of each period
     * @param  callable(string): string  $render  HTML → PDF bytes
     */
    public function render(array $spec, ?string $month, string $key, callable $render): void
    {
        $periods = array_map(fn (array $s) => Period::startingAt(EmployeeType::from($s[0]), $s[1]), $spec);
        $report = $this->cost->report($periods);
        $disk = Storage::disk('local');
        if ($report['rows'] !== [] && self::key($report) === $key && ! $disk->exists(self::path($key))) {
            $pdf = $render($this->html($report, $month));
            if (! str_starts_with($pdf, '%PDF-') || ! $disk->put(self::path($key), $pdf)) {
                throw new RuntimeException('site_cost_pdf_render_failed');
            }
        }
        Cache::forget(self::pendingKey($key));
    }

    /** @param  array{periods: list<array{group: string, start: string, end: string, state: string, included: bool}>, rows: list<array<string, mixed>>, employees: list<array<string, mixed>>, total: numeric-string}  $report */
    public function html(array $report, ?string $month): string
    {
        $t = fn (string $k, array $args = []) => (string) __("reports.site_cost.{$k}", $args, 'ar');
        $first = $report['periods'][0];
        $people = array_column($report['employees'], null, 'id');
        $name = fn (array $r) => match ($r['kind']) {
            'unrecorded', 'unallocated' => $t($r['kind']),
            default => (string) ($r['name_ar'] ?: $r['leave_code'] ?: $r['site_id']),
        };
        $money = fn (string $v) => number_format((float) Money::round2(self::numeric($v)), 2);

        return view('pdf.site-cost', [
            'title' => $t('title'),
            'scope' => $month !== null ? $t('month', ['month' => $month]) : $t('period', ['group' => $t("group.{$first['group']}"), 'start' => $first['start'], 'end' => $first['end']]),
            'printed' => now('Africa/Cairo')->format('Y-m-d H:i'),
            'periods' => array_map(fn (array $p) => $t($p['included'] ? 'included' : 'left_out', ['group' => $t("group.{$p['group']}"), 'start' => $p['start'], 'end' => $p['end'], 'state' => $t("state.{$p['state']}")]), $report['periods']),
            'labels' => ['site' => $t('site'), 'days' => $t('days'), 'people' => $t('people'), 'cost' => $t('cost'), 'total' => $t('total'), 'person' => $t('person'), 'printed' => $t('printed')],
            'rows' => array_map(fn (array $r) => [
                'name' => $name($r), 'days' => $r['days'], 'count' => count($r['people']), 'cost' => $money($r['cost']),
                'people' => array_map(fn (array $p) => [
                    'name' => (string) ($people[$p['employee_id']]['name_ar'] ?? ''), 'code' => (string) ($people[$p['employee_id']]['code'] ?? ''),
                    'days' => $p['days'], 'cost' => $money($p['cost']),
                ], $r['people']),
            ], $report['rows']),
            'total' => ['days' => array_sum(array_column($report['rows'], 'days')), 'count' => count($report['employees']), 'cost' => $money($report['total'])],
            'logo' => FilePdfAssets::asset('letterhead/logo.png', 'image/png'),
            ...FilePdfAssets::fonts(),
        ])->render();
    }

    /** @param  array<string, mixed>  $report */
    public static function key(array $report): string
    {
        return sha1(json_encode([$report['periods'], $report['rows'], $report['total']], JSON_THROW_ON_ERROR));
    }

    public static function path(string $key): string
    {
        return self::DIRECTORY."/{$key}.pdf";
    }

    public static function pendingKey(string $key): string
    {
        return "site-cost-pdf:pending:{$key}";
    }

    public static function failedKey(string $key): string
    {
        return "site-cost-pdf:failed:{$key}";
    }

    public static function markFailed(string $key): void
    {
        Cache::forget(self::pendingKey($key));
        Cache::put(self::failedKey($key), true, self::FAILED_SECONDS);
    }

    /** @return numeric-string */
    private static function numeric(string $v): string
    {
        return is_numeric($v) ? $v : '0';
    }
}
