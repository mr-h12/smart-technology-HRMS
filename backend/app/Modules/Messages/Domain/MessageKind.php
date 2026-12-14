<?php

declare(strict_types=1);

namespace App\Modules\Messages\Domain;

/** What a message is for (Release 3 item 3); HR writes the text of each. */
enum MessageKind: string
{
    case Congratulation = 'congratulation';
    case Condolence = 'condolence';
    case Alert = 'alert';
    case Warning = 'warning';
    case General = 'general';
}
