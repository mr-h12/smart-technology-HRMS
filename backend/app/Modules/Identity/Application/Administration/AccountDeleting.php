<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Administration;

/** Fired in the transaction that deletes an account. A listener lets go of the account, or throws a ValidationException on `account` to keep it. */
final class AccountDeleting
{
    public function __construct(public readonly string $userId) {}
}
