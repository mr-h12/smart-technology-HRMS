<?php

declare(strict_types=1);

namespace App\Modules\Messages\Domain;

/** The wa.me link that opens a chat with an Egyptian mobile (01xxxxxxxxx → 201xxxxxxxxx) and the text filled in; HR presses send. */
final class WhatsAppLink
{
    public static function to(string $mobile, string $text): string
    {
        return 'https://wa.me/2'.$mobile.'?text='.rawurlencode($text);
    }
}
