<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use App\Modules\Reports\Domain\ReportAmount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * One report of «التقارير» as a PDF (owner, 2026-12-16): a file per report, the same tables as its Excel, no signature lines; always
 * Arabic, as every generated PDF. As «ملخص المواقع» (SiteLaborCostPdf): one file per content, named by its sha1, so the same figures are a
 * cache hit and new figures a new file; rendered on the `pdf` queue, with its state in the file and two cache keys, never in a table.
 */
final class HrReportsPdf
{
    /** A pending mark outlives the job's timeout, so a worker that died cannot leave a report pending for long. */
    private const PENDING_SECONDS = 600;

    private const FAILED_SECONDS = 86400;

    public const DIRECTORY = 'reports/hr';

    /** Raise it when the PDF's layout changes, so a stored file of the old layout is not answered. */
    private const LAYOUT = 2;

    /** The wide reports print on a landscape page. */
    private const LANDSCAPE = ['attendance', 'payroll'];

    public function __construct(private readonly HrReports $reports) {}

    /**
     * @param  array{0: string, 1: string, 2: ?string, 3: ?string}  $filters  from, to, type, site
     * @return array{status: 'none'|'pending'|'ready'|'failed'}
     */
    public function state(string $report, array $filters): array
    {
        // the page polls every 3 s while pending: answer that from the key the request computed, not by computing the report again
        $asked = Cache::get(self::askedKey($report, $filters));
        if (is_string($asked) && Cache::has(self::pendingKey($asked))) {
            return ['status' => 'pending'];
        }
        $key = $this->key($report, $filters);

        return ['status' => match (true) {
            Storage::disk('local')->exists(self::path($key)) => 'ready',
            Cache::has(self::pendingKey($key)) => 'pending',
            Cache::has(self::failedKey($key)) => 'failed',
            default => 'none',
        }];
    }

    /**
     * Ready when the file of these figures exists, else queued once.
     *
     * @param  array{0: string, 1: string, 2: ?string, 3: ?string}  $filters
     * @return array{status: 'ready'|'pending'}
     */
    public function request(string $report, array $filters): array
    {
        $key = $this->key($report, $filters);
        if (Storage::disk('local')->exists(self::path($key))) {
            return ['status' => 'ready'];
        }
        Cache::forget(self::failedKey($key));
        if (Cache::add(self::pendingKey($key), true, self::PENDING_SECONDS)) {
            RenderHrReportPdf::dispatch($report, $filters, $key);
        }
        Cache::put(self::askedKey($report, $filters), $key, self::PENDING_SECONDS);

        return ['status' => 'pending'];
    }

    /**
     * The stored file of the current figures, or null: a file of older figures is never answered.
     *
     * @param  array{0: string, 1: string, 2: ?string, 3: ?string}  $filters
     */
    public function file(string $report, array $filters): ?string
    {
        $path = self::path($this->key($report, $filters));

        return Storage::disk('local')->exists($path) ? $path : null;
    }

    /**
     * The job's work: renders and stores the figures that are current now, if they are still the ones asked for.
     *
     * @param  array{0: string, 1: string, 2: ?string, 3: ?string}  $filters
     * @param  callable(string): string  $render  HTML → PDF bytes
     */
    public function render(string $report, array $filters, string $key, callable $render): void
    {
        $table = $this->table($report, $filters);
        $disk = Storage::disk('local');
        if (self::keyOf($report, $table) === $key && ! $disk->exists(self::path($key))) {
            $pdf = $render($this->html($report, $table));
            if (! str_starts_with($pdf, '%PDF-') || ! $disk->put(self::path($key), $pdf)) {
                throw new RuntimeException('hr_report_pdf_render_failed');
            }
        }
        Cache::forget(self::pendingKey($key));
    }

    /** @param  array{title: string, scope: list<string>, note: ?string, sections: list<array{heading: ?string, header: list<string>, rows: list<list<string|int|ReportAmount|null>>, totals: list<list<string|int|ReportAmount|null>>}>}  $table */
    public function html(string $report, array $table): string
    {
        $cell = fn (string|int|ReportAmount|null $v) => match (true) {
            $v === null => '—',
            $v instanceof ReportAmount => $v->display(),
            default => (string) $v,
        };

        // a month (2026-10) inside Arabic text reads right to left unless isolated as left-to-right
        $ltr = fn (string $text) => (string) preg_replace('/\d{4}-\d{2}/', "\u{2066}\$0\u{2069}", $text);

        $row = fn (array $r) => array_map(fn (string|int|ReportAmount|null $v) => ['text' => $cell($v), 'num' => ! is_string($v)], $r);

        return view('pdf.hr-report', [
            'title' => $table['title'],
            'scope' => array_map($ltr, $table['scope']),
            'note' => $table['note'] === null ? null : $ltr($table['note']),
            'landscape' => in_array($report, self::LANDSCAPE, true),
            'printed' => now('Africa/Cairo')->format('Y-m-d H:i'),
            'printedLabel' => (string) __('reports.site_cost.printed', [], 'ar'),
            'empty' => (string) __('reports.hr.empty', [], 'ar'),
            'sections' => array_map(fn (array $s) => [
                'heading' => $s['heading'],
                'header' => $s['header'],
                'rows' => array_map($row, $s['rows']),
                'totals' => array_map($row, $s['totals']),
            ], $table['sections']),
            'logo' => FilePdfAssets::asset('letterhead/logo.png', 'image/png'),
            ...FilePdfAssets::fonts(),
        ])->render();
    }

    /**
     * @param  array{0: string, 1: string, 2: ?string, 3: ?string}  $filters
     * @return array{title: string, scope: list<string>, note: ?string, sections: list<array{heading: ?string, header: list<string>, rows: list<list<string|int|ReportAmount|null>>, totals: list<list<string|int|ReportAmount|null>>}>}
     */
    private function table(string $report, array $filters): array
    {
        return HrReportTable::build($report, $this->reports->show(...$filters), 'ar');
    }

    /** @param  array{0: string, 1: string, 2: ?string, 3: ?string}  $filters */
    private function key(string $report, array $filters): string
    {
        return self::keyOf($report, $this->table($report, $filters));
    }

    /** @param  array<string, mixed>  $table */
    private static function keyOf(string $report, array $table): string
    {
        return sha1(json_encode([self::LAYOUT, $report, $table['scope'], $table['note'], $table['sections']], JSON_THROW_ON_ERROR));
    }

    public static function path(string $key): string
    {
        return self::DIRECTORY."/{$key}.pdf";
    }

    public static function pendingKey(string $key): string
    {
        return "hr-report-pdf:pending:{$key}";
    }

    /**
     * The file key the last request of this report and these filters computed, while it renders.
     *
     * @param  array{0: string, 1: string, 2: ?string, 3: ?string}  $filters
     */
    private static function askedKey(string $report, array $filters): string
    {
        return 'hr-report-pdf:asked:'.sha1(json_encode([self::LAYOUT, $report, $filters], JSON_THROW_ON_ERROR));
    }

    public static function failedKey(string $key): string
    {
        return "hr-report-pdf:failed:{$key}";
    }

    public static function markFailed(string $key): void
    {
        Cache::forget(self::pendingKey($key));
        Cache::put(self::failedKey($key), true, self::FAILED_SECONDS);
    }
}
