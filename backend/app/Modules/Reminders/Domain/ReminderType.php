<?php

declare(strict_types=1);

namespace App\Modules\Reminders\Domain;

/** The dated events HR is reminded about (calculations §11). Each one's lead days are a setting. */
enum ReminderType: string
{
    case ContractEnd = 'contract_end';
    case ProbationEnd = 'probation_end';
    case DocumentExpiry = 'document_expiry';

    /** The setting holding the days before the event the reminder starts. */
    public function leadDaysSetting(): string
    {
        return 'reminder_days_'.$this->value;
    }

    public function notificationType(): string
    {
        return 'reminder_'.$this->value;
    }

    /** A past probation end needs no action, so it is never listed as overdue. */
    public function listsOverdue(): bool
    {
        return $this !== self::ProbationEnd;
    }
}
