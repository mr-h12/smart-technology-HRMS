<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Authentication;

/** Why a login (or a return from view-as) was refused; the value is the API error code and the lang key suffix. */
enum RefusalReason: string
{
    case InvalidCredentials = 'invalid_credentials';
    case AccountSuspended = 'account_suspended';
    case RateLimited = 'rate_limited';
    case NotViewingAs = 'not_viewing_as';

    public function status(): int
    {
        return match ($this) {
            self::InvalidCredentials => 401,
            self::AccountSuspended => 403,
            self::RateLimited => 429,
            self::NotViewingAs => 409,
        };
    }
}
