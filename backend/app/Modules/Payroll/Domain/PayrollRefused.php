<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Domain;

use RuntimeException;

/** Rendered into the error envelope in bootstrap/app.php from its reason. */
final class PayrollRefused extends RuntimeException
{
    /**
     * @param  array<string, string>  $params  lang placeholders
     * @param  list<array{field: string, code: string, message: string}>  $details  the error envelope's details
     */
    private function __construct(public readonly PayrollRefusal $reason, public readonly array $params, public readonly array $details)
    {
        parent::__construct('Payroll refused: '.$reason->value);
    }

    /**
     * @param  array<string, string>  $params
     * @param  list<array{field: string, code: string, message: string}>  $details
     */
    public static function because(PayrollRefusal $reason, array $params = [], array $details = []): self
    {
        return new self($reason, $params, $details);
    }
}
