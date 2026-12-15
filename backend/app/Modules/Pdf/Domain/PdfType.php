<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Domain;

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

    /** Null when the type is never signed. */
    public function approvePermission(): ?string
    {
        return match ($this) {
            self::ExperienceCertificate => 'hr_forms.approve',
            self::LeaveRequest => 'hr_forms.approve_leave_request',
            self::AdvanceRequest, self::OvertimeRequest, self::Payslip, self::LatePermission, self::EarlyLeavePermission, self::EarlyLeaveLetter, self::MobileLineReceipt, self::Warning,
            self::Resignation, self::Clearance, self::EndOfService, self::JobOffer, self::AttendanceSheet => null,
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
