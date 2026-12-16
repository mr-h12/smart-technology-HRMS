<?php

declare(strict_types=1);

namespace App\Modules\Messages\Domain;

/** What a message is for (Release 3 item 3); HR writes the text of each, except a payslip, which the approved payroll writes (owner 2026-12-16). */
enum MessageKind: string
{
    case Congratulation = 'congratulation';
    case Condolence = 'condolence';
    case Alert = 'alert';
    case Warning = 'warning';
    case General = 'general';
    case Payslip = 'payslip';
}
