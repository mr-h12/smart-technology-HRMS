<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Presentation;

use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Pdf\Application\PdfExports;
use App\Modules\Pdf\Application\RenderPdf;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Bus;
use stdClass;
use Throwable;

/** The API shape of an `hr_form_exports` row, and the queueing of its render, for every controller that answers rows. */
final class ExportRows
{
    public function __construct(private readonly PdfExports $exports, private readonly EmployeeRoster $roster) {}

    /** @return array<string, mixed> the row, queued for render when it is pending; a job that never reached the queue fails only that row */
    public function queued(stdClass $row, Authenticatable $actor): array
    {
        if ($row->status === 'pending') {
            try {
                Bus::dispatch(new RenderPdf((string) $row->id));
            } catch (Throwable $e) {
                report($e);
                $row = $this->exports->dispatchFailed((string) $row->id);
            }
        }

        return $this->row($row, $actor);
    }

    /**
     * @param  array<string, array<string, mixed>>|null  $employees  the page's employees by id (one query for a list); null reads the row's own
     * @return array<string, mixed> never the snapshot; `employee` is the four naming keys only, as a manager receives this row too
     */
    public function row(stdClass $row, Authenticatable $actor, ?array $employees = null): array
    {
        $employeeId = (string) $row->employee_id;
        $employees ??= $this->roster->names($employeeId === '' ? [] : [$employeeId]);

        return [
            'id' => $row->id, 'type' => $row->form_type,
            ...array_intersect_key((array) $row, array_flip([
                'serial_number', 'stage', 'status', 'employee_id', 'unsigned_export_id', 'regenerated_from_id',
                'approved_by', 'approved_at', 'impersonator_id', 'failure_code', 'sha256', 'size_bytes', 'created_at',
            ])),
            'file_name' => PdfController::fileName($row),
            'shows_pay' => PdfExports::showsPay($row),
            'signed_lines' => array_keys(PdfExports::stamps($row)),
            'employee' => $employees[$employeeId] ?? null,
            'actions' => $this->exports->actions($row, $actor),
        ];
    }
}
