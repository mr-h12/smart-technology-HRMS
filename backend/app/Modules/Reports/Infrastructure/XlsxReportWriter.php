<?php

declare(strict_types=1);

namespace App\Modules\Reports\Infrastructure;

use App\Modules\Reports\Domain\ReportAmount;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Throwable;

/**
 * A report as a right-to-left .xlsx: each sheet a list of rows already worded by the caller. A string is a text cell (never a
 * formula), a ReportAmount an amount with 2 decimals shown (a number only in the file: xlsx stores numbers as doubles), an int a count, null an empty cell; rows listed in `bold` are bold.
 */
final class XlsxReportWriter
{
    /**
     * @param  non-empty-list<array{name: string, rows: list<list<string|ReportAmount|int|null>>, bold: list<int>, freeze: int<0, max>}>  $sheets
     * @return string the path of a temp file; the caller deletes it
     */
    public function write(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'report-');
        if ($path === false) {
            throw new RuntimeException('Cannot create a temp file for the Excel file.');
        }
        $writer = new Writer(new Options);
        try {
            $writer->openToFile($path);
            foreach ($sheets as $i => $s) {
                $sheet = $i === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $sheet->setName($s['name'])->setSheetView(new SheetView(rightToLeft: true, tabSelected: $i === 0, freezeRow: $s['freeze'], freezeColumn: 'B'));
                $widths = [];
                foreach ($s['rows'] as $row) {
                    foreach ($row as $c => $v) {
                        $widths[$c] = max($widths[$c] ?? 8, min(40, mb_strlen($v instanceof ReportAmount ? $v->display() : (string) $v) + 3));
                    }
                }
                foreach ($widths as $c => $w) {
                    $sheet->setColumnWidth($w, $c + 1);
                }
                foreach ($s['rows'] as $r => $row) {
                    $bold = in_array($r, $s['bold'], true);
                    $writer->addRow(new Row(array_map(fn (string|ReportAmount|int|null $v) => self::cell($v, $bold), $row)));
                }
            }
            $writer->close();
        } catch (Throwable $e) {
            try {
                $writer->close();   // also removes OpenSpout's working folder
            } catch (Throwable) {
                // The first error is the one to report.
            }
            @unlink($path);

            throw $e;
        }

        return $path;
    }

    private static function cell(string|ReportAmount|int|null $v, bool $bold): Cell
    {
        return match (true) {
            $v === null || $v === '' => new EmptyCell(null, new Style(fontBold: $bold)),
            $v instanceof ReportAmount => new NumericCell((float) $v->value, new Style(fontBold: $bold, format: '#,##0.00')),
            is_int($v) => new NumericCell($v, new Style(fontBold: $bold, format: '0')),
            default => new StringCell($v, new Style(fontBold: $bold, format: '@')),
        };
    }
}
