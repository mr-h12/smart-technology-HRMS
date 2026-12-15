<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Domain;

use InvalidArgumentException;

/** The HR forms served as PDFs; the value is the `form_type` column of `hr_form_exports`. */
enum PdfType: string
{
    case ExperienceCertificate = 'experience_certificate';
    case LeaveRequest = 'leave_request';
    case AdvanceRequest = 'advance_request';
    case OvertimeRequest = 'overtime_request';
    case Payslip = 'payslip';
    case LatePermission = 'late_permission';
    case EarlyLeavePermission = 'early_leave_permission';
    case EarlyLeaveLetter = 'early_leave_letter';   // 'early_leave_request' is the November form's value, kept unserved
    case MobileLineReceipt = 'mobile_line_receipt';
    case Warning = 'warning';
    case Resignation = 'resignation_letter';  // 'resignation' is the November form's value, kept unserved (owner 2026-11-13)
    case Clearance = 'clearance';
    case EndOfService = 'end_of_service_bonus';
    case AttendanceSheet = 'attendance_sheet';   // one employee's days in one payroll period; no money, never signed (E1, #170)
    case JobOffer = 'job_offer_letter';  // 'job_offer' is the November form's value, kept unserved (owner 2026-11-13)

    /**
     * The paper's lines HR and the CEO sign from the system (owner 2026-12-14; design 2026-12-14-system-signing).
     *
     * @return list<'hr'|'ceo'>
     */
    public function signLines(): array
    {
        return match ($this) {
            self::ExperienceCertificate, self::EndOfService => ['ceo'],
            self::JobOffer => ['hr'],
            self::LeaveRequest, self::AdvanceRequest, self::OvertimeRequest, self::LatePermission, self::EarlyLeavePermission,
            self::EarlyLeaveLetter, self::Warning, self::Clearance => ['hr', 'ceo'],
            self::Payslip, self::MobileLineReceipt, self::Resignation, self::AttendanceSheet => [],
        };
    }

    /** The permission (scope all) that signs a line. */
    public static function signPermission(string $line): string
    {
        return match ($line) {
            'hr' => 'hr_forms.sign_hr',
            'ceo' => 'hr_forms.sign_ceo',
            default => throw new InvalidArgumentException("Unknown signature line {$line}."),
        };
    }

    /** Whether a caller holding the route's hr_forms permission at own scope only may use the type (on employees in reach). */
    public function ownScope(): bool
    {
        // the site manager prints their own late permission's copy, as the advance (owner 2026-12-04, answer 3أ), and both early-leave papers
        return $this === self::AdvanceRequest || $this === self::LatePermission || $this === self::EarlyLeavePermission || $this === self::EarlyLeaveLetter;
    }

    /** The layout new rows of this type are made with. */
    public function templateVersion(): int
    {
        return 2;
    }

    public function fileName(int $serial, string $stage): string
    {
        return str_replace('_', '-', $this->value)."-{$serial}-{$stage}.pdf";
    }
}
