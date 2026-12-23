<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use RuntimeException;

/** A refused ledger write; bootstrap/app.php renders it as the error envelope with the `errors.<reason>` message. */
final class AdvanceRefused extends RuntimeException
{
    /** @param  array<string, string>  $params  lang placeholders */
    public function __construct(public readonly string $reason, public readonly int $status = 422, public readonly array $params = [])
    {
        parent::__construct($reason);
    }
}
