<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Identity\Domain\Rbac\AuthorizationRefused;
use App\Modules\Payroll\Application\PayslipSource;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Pdf\Application\Types\PayslipRows;
use App\Modules\Pdf\Domain\PdfType;
use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use stdClass;

/**
 * The combined PDF of a period's payslips (design 2026-11-29): one file per set of current rows, named by the sha1 of their ids, so the
 * same set is a cache hit and a changed set is a new file. Its state lives in the file and two cache keys, never in a table.
 */
final class PayslipBundle
{
    /** A pending mark outlives the job's 300 s timeout, so a worker that died cannot leave a period pending for long. */
    private const PENDING_SECONDS = 900;

    private const FAILED_SECONDS = 86400;

    public function __construct(private readonly PayslipSource $source, private readonly PdfExports $exports) {}

    /**
     * The payslips of the period's current approved snapshot, in serial order: unsigned, not deleted, not superseded.
     *
     * @return array{period_id: string, rows: list<stdClass>}
     */
    public function current(Period $p): array
    {
        $current = $this->source->current($p);

        return ['period_id' => $current['id'] ?? '', 'rows' => $current === null ? [] : $this->rowsOf($current['id'], $current['number'])];
    }

    /**
     * The current rows of a period by id, none when it is not approved.
     *
     * @return list<stdClass>
     */
    public function currentRows(string $periodId): array
    {
        $number = $this->source->currentNumber($periodId);

        return $number === null ? [] : $this->rowsOf($periodId, $number);
    }

    /** @return list<stdClass> */
    public function rowsOf(string $periodId, int $number): array
    {
        return array_values(DB::table('hr_form_exports')->where('form_type', PdfType::Payslip->value)->where('payroll_period_id', $periodId)
            ->where('stage', 'unsigned')->whereNull('deleted_at')->whereRaw("(snapshot->>'snapshot_number')::int = ?", [$number])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('hr_form_exports as successor')->whereColumn('successor.regenerated_from_id', 'hr_form_exports.id'))
            ->orderBy('serial_number')->get()->all());
    }

    /** @param  list<stdClass>  $rows */
    public function key(array $rows): string
    {
        return sha1(implode(',', array_map(fn (stdClass $row) => (string) $row->id, $rows)));
    }

    public function path(string $periodId, string $key): string
    {
        return self::directory($periodId)."/{$key}.pdf";
    }

    public static function directory(string $periodId): string
    {
        return "hr-forms/payslip-bundles/{$periodId}";
    }

    public static function pendingKey(string $key): string
    {
        return "payslip-bundle:pending:{$key}";
    }

    public static function failedKey(string $key): string
    {
        return "payslip-bundle:failed:{$key}";
    }

    public static function markFailed(string $key): void
    {
        Cache::forget(self::pendingKey($key));
        Cache::put(self::failedKey($key), true, self::FAILED_SECONDS);
    }

    /**
     * The caller must already be authorised: see authorize().
     *
     * @return array{status: 'none'|'pending'|'ready'|'failed', rows: int}
     */
    public function state(Period $p): array
    {
        ['period_id' => $periodId, 'rows' => $rows] = $this->current($p);
        if ($rows === []) {
            return ['status' => 'none', 'rows' => 0];
        }
        $key = $this->key($rows);
        $status = match (true) {
            Storage::disk('local')->exists($this->path($periodId, $key)) => 'ready',
            Cache::has(self::pendingKey($key)) => 'pending',
            Cache::has(self::failedKey($key)) => 'failed',
            default => 'none',
        };

        return ['status' => $status, 'rows' => count($rows)];
    }

    /**
     * Asks for the combined PDF of the current set: ready when its file exists, else queued once.
     *
     * @return array{status: 'ready'|'pending'}
     *
     * @throws PayrollRefused wrong state (not approved), or payslips_not_ready (a line without a ready current row)
     */
    public function request(Period $p, Authenticatable $actor, ?string $scope): array
    {
        $this->authorize($actor, $scope);
        $current = $this->source->current($p) ?? throw PayrollRefused::because(PayrollRefusal::WrongState);
        $rows = $this->rowsOf($current['id'], $current['number']);
        $ready = collect($rows)->where('status', 'ready')->pluck('employee_id')->map(fn ($id) => (string) $id)->all();
        $lines = $this->source->currentLines($current['id']) ?? throw PayrollRefused::because(PayrollRefusal::WrongState);
        // A line the bulk skips for an overridden net has no row and does not block (owner, 2026-11-29); any other line needs a ready one.
        $needed = array_values(array_filter(array_map(fn (array $line) => PayslipRows::netOverridden($p->group->value, $line['components'])
            ? null : (string) $line['employee']['id'], $lines)));
        if ($needed === [] || array_diff($needed, $ready) !== []) {
            throw PayrollRefused::because(PayrollRefusal::PayslipsNotReady);
        }
        $key = $this->key($rows);
        if (Storage::disk('local')->exists($this->path($current['id'], $key))) {
            return ['status' => 'ready'];
        }
        Cache::forget(self::failedKey($key));
        // One job per set: a second click while the first is queued or running adds nothing.
        if (Cache::add(self::pendingKey($key), true, self::PENDING_SECONDS)) {
            RenderPayslipBundle::dispatch($current['id'], $key);
        }

        return ['status' => 'pending'];
    }

    /** The stored file of the current set, or null: a file of an older set is never answered. */
    public function file(Period $p, Authenticatable $actor, ?string $scope): ?string
    {
        $this->authorize($actor, $scope);
        ['period_id' => $periodId, 'rows' => $rows] = $this->current($p);
        $path = $rows === [] ? null : $this->path($periodId, $this->key($rows));

        return $path !== null && Storage::disk('local')->exists($path) ? $path : null;
    }

    public function authorize(Authenticatable $actor, ?string $scope): void
    {
        if ($scope !== null) {
            throw AuthorizationRefused::of('hr_forms.view');
        }
        if (! $this->exports->canViewPay($actor)) {
            throw AuthorizationRefused::of('employee.view');
        }
    }

    /**
     * One page per row from the stored snapshots only, in the rows' order.
     *
     * @param  list<stdClass>  $rows
     */
    public function html(array $rows): string
    {
        $images = [];   // every row of a period carries the same two stamps: each image is read once
        $sheets = array_map(function (stdClass $row) use (&$images): array {
            $snapshot = json_decode((string) $row->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $stamps = $snapshot['stamps'] ?? [];
            $key = json_encode($stamps, JSON_THROW_ON_ERROR);

            return ['snapshot' => $snapshot, 'serial' => $row->serial_number, 'feminine' => ($snapshot['gender'] ?? null) === 'female',
                'stamps' => $images[$key] ??= RenderPdf::stampImages($stamps)];
        }, $rows);

        return view('pdf.payslip-bundle', [
            'title' => 'مفردات مرتب', 'serial' => $rows[0]->serial_number.'-'.$rows[count($rows) - 1]->serial_number, 'sheets' => $sheets,
            ...FilePdfAssets::fonts(),
        ])->render();
    }
}
