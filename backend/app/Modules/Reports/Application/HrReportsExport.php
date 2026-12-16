<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Reports\Infrastructure\XlsxReportWriter;

/** One report of «التقارير» as an .xlsx of one sheet: a title line naming the range and filters, then the report's tables (design 2026-12-16). */
final class HrReportsExport
{
    public function __construct(private readonly XlsxReportWriter $writer) {}

    /**
     * @param  array<string, mixed>  $data  HrReports::show()
     * @return string the path of a temp file; the caller deletes it
     */
    public function file(string $report, array $data): string
    {
        $table = HrReportTable::build($report, $data, app()->getLocale());
        $rows = [[implode(' — ', [$table['title'], ...$table['scope']])]];
        if ($table['note'] !== null) {
            $rows[] = [$table['note']];
        }
        $bold = [0];
        $freeze = null;
        foreach ($table['sections'] as $i => $s) {
            if ($i > 0) {
                $rows[] = [];
            }
            if ($s['heading'] !== null) {
                $bold[] = count($rows);
                $rows[] = [$s['heading']];
            }
            $bold[] = count($rows);
            $freeze ??= count($rows) + 1;
            $rows[] = $s['header'];
            array_push($rows, ...$s['rows']);
            foreach ($s['totals'] as $total) {
                $bold[] = count($rows);
                $rows[] = $total;
            }
        }

        return $this->writer->write([['name' => $table['title'], 'rows' => $rows, 'bold' => $bold, 'freeze' => $freeze ?? 1]]);
    }
}
