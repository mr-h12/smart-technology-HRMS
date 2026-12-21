<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain;

/** The types the inbox lists: the ones the frontend (`VIEWS` in lib/notifications.tsx) can show. A frontend test fails when the two lists differ. */
final class NotificationTypes
{
    public const KNOWN = [
        'advance_cash_installment_due',
        'attendance_missing_days', 'attendance_past_edit', 'attendance_request_created', 'attendance_request_decided', 'attendance_signed',
        'fare_requested', 'fare_approved', 'fare_refused',
        'leave_cashout_requested', 'leave_cashout_decided',
        'performance_submitted', 'performance_returned',
        'leave_anniversary', 'leave_requested', 'leave_escalated', 'leave_decided', 'leave_cancelled',
        'payroll_closed', 'payroll_approved', 'payroll_refused',
        'reminder_contract_end', 'reminder_probation_end', 'reminder_document_expiry',
        'wage_proposed', 'wage_approved', 'wage_refused',
    ];
}
