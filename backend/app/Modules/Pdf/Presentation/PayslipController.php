<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Presentation;

use App\Modules\Attendance\Application\AttendanceGrid;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Presentation\RequestScope;
use App\Modules\Pdf\Application\PayslipBundle;
use App\Modules\Pdf\Application\PayslipIssuer;
use App\Support\Http\ApiEnvelope;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The payslips of one payroll period (design 2026-11-29): issue them for the group or one employee, and list the current ones. */
final class PayslipController
{
    public const RULES = [
        'version' => ['required', 'integer', 'min:0'],
        'idempotency_key' => ['required', 'uuid'],
        'employee_id' => ['nullable', 'uuid'],
    ];

    public function __construct(private readonly PayslipIssuer $issuer, private readonly AttendanceGrid $grid, private readonly ExportRows $presenter, private readonly PayslipBundle $bundle) {}

    public function store(Request $request, string $group, string $periodStart): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $data = $request->validate(self::RULES);
        $actor = $request->user() ?? throw new AuthenticationException;
        [$rows, $made, $skipped] = $this->issuer->issue($p, (int) $data['version'], $data['employee_id'] ?? null, $data['idempotency_key'], $actor,
            RequestScope::narrowestOwnerId($request, 'hr_forms.generate', 'payroll.view'));

        return ApiEnvelope::single($request, [
            'rows' => array_map(fn (stdClass $row) => $made ? $this->presenter->queued($row, $actor) : $this->presenter->row($row, $actor), $rows),
            'skipped' => $skipped,
        ], $made ? 202 : 200);
    }

    public function index(Request $request, string $group, string $periodStart): JsonResponse
    {
        $p = $this->period($group, $periodStart);
        $actor = $request->user() ?? throw new AuthenticationException;
        $rows = $this->issuer->current($p, $actor, RequestScope::narrowestOwnerId($request, 'hr_forms.view', 'payroll.view'));

        return ApiEnvelope::single($request, [
            'rows' => array_map(fn (stdClass $row) => $this->presenter->row($row, $actor), $rows),
            'bundle' => $this->bundle->state($p),
        ]);
    }

    /** Ready (200) when the current set's file exists, else queued once (202). */
    public function bundle(Request $request, string $group, string $periodStart): JsonResponse
    {
        $result = $this->bundle->request($this->period($group, $periodStart), $request->user() ?? throw new AuthenticationException,
            RequestScope::narrowestOwnerId($request, 'hr_forms.view', 'payroll.view'));

        return ApiEnvelope::single($request, $result, $result['status'] === 'ready' ? 200 : 202);
    }

    public function download(Request $request, string $group, string $periodStart): StreamedResponse
    {
        $p = $this->period($group, $periodStart);
        $path = $this->bundle->file($p, $request->user() ?? throw new AuthenticationException, RequestScope::narrowestOwnerId($request, 'hr_forms.view', 'payroll.view'));
        abort_if($path === null, 404);

        return Storage::disk('local')->download($path, "payslips-{$group}-{$periodStart}.pdf", [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The route's group, a monthly one, and a period start; a date that does not start one of its periods is a 422, as on the payroll routes. */
    private function period(string $group, string $start): Period
    {
        Validator::make(['group' => $group], ['group' => [Rule::enum(EmployeeType::class)->only([EmployeeType::Office, EmployeeType::Engineer, EmployeeType::PermanentWorker])]])->validate();

        return $this->grid->periodAt(EmployeeType::from($group), $start);
    }
}
