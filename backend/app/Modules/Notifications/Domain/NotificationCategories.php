<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain;

/** The inbox's tabs (design 2026-12-15): every known type sits in one category; `overdue` is computed, not a type list. */
final class NotificationCategories
{
    public const OVERDUE = 'overdue';

    public const TYPES = [
        'action' => ['leave_requested', 'leave_escalated', 'leave_cashout_requested', 'attendance_request_created', 'wage_proposed', 'fare_requested', 'payroll_closed', 'performance_submitted', 'performance_returned'],
        'daily' => ['attendance_missing_days', 'attendance_past_edit', 'attendance_signed'],
        'upcoming' => ['reminder_contract_end', 'reminder_probation_end', 'reminder_document_expiry', 'leave_anniversary', 'advance_cash_installment_due'],
        'decisions' => [
            'leave_decided', 'leave_cancelled', 'leave_cashout_decided', 'attendance_request_decided',
            'fare_approved', 'fare_refused', 'payroll_approved', 'payroll_refused', 'wage_approved', 'wage_refused',
        ],
    ];

    /** The reminders that turn overdue once their date passes while they are unread. */
    public const DATED_REMINDERS = ['reminder_contract_end', 'reminder_probation_end', 'reminder_document_expiry'];

    public static function of(string $type): ?string
    {
        foreach (self::TYPES as $category => $types) {
            if (in_array($type, $types, true)) {
                return $category;
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return [...array_keys(self::TYPES), self::OVERDUE];
    }
}
