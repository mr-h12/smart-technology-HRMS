<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Attendance\Application\PermissionSignatures;
use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use Illuminate\Support\Facades\DB;

/**
 * The company's «إذن انصراف» (docs/templates/إذن انصراف.pdf; owner 2026-12-05): the late permission's letter in its own
 * view, with the paper's own request, «إذن بالانصراف مبكراً عن العمل», and no duration. Every value comes from the early-leave permission; only the
 * job title is typed. The employee's signature drawn for them (owner, 2026-12-06) prints on «التوقيع/»; the copy keeps the signature
 * it was made with, so a signature added later needs a new copy.
 */
final class EarlyLeavePermissionPdf extends LatePermissionPdf
{
    protected const REQUEST_TYPE = 'early';

    protected const SUBJECT = 'early_leave_permission_id';

    protected const TITLE = 'إذن انصراف';

    protected const VIEW = 'pdf.early-leave-permission';

    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
    {
        [$employeeId, $snapshot] = parent::snapshot($subjectId, $fields, $scope, $showsPay);
        $signature = DB::table('attendance_requests')->where('id', $subjectId)->first(['employee_signature_path', 'employee_signature_checksum']);

        return [$employeeId, [...$snapshot,
            'employee_signature_path' => $signature?->employee_signature_path, 'employee_signature_checksum' => $signature?->employee_signature_checksum]];
    }

    public function view(array $snapshot): array
    {
        [$view, $data] = parent::view($snapshot);
        $path = $snapshot['employee_signature_path'] ?? null;
        $data['employeeSignature'] = $path === null ? null
            : FilePdfAssets::dataUrl('image/png', PermissionSignatures::read($path, (string) $snapshot['employee_signature_checksum']));

        return [$view, $data];
    }
}
