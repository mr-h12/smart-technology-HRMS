<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Presentation;

use App\Modules\Employees\Application\EmployeeRules;
use Closure;

/** The advances API's body rules (format only; AdvanceWrites checks the rest). Installments are JSON integers, 1 to 120 (a technical bound, no setting). */
final class AdvanceRules
{
    private const DATE = ['required', 'date_format:Y-m-d'];

    private const INSTALLMENTS = ['required', 'integer:strict', 'between:1,120'];

    private const DUE = ['nullable', 'date_format:Y-m-d'];

    private const DEDUCT = ['nullable', 'boolean'];

    /** Made once per form by the client and sent again with a retry (coding standards §8). */
    public const KEY = ['required', 'uuid'];

    private const NOTE = ['nullable', 'string', 'max:500'];

    private const REASON = ['required', 'string', 'max:500'];

    private const VERSION = ['required', 'integer', 'min:1'];

    public const SHOW = ['as_of' => ['sometimes', 'date_format:Y-m-d']];

    public const LIMIT = ['date' => self::DATE];

    public const OPEN = [
        'q' => ['sometimes', 'nullable', 'string', 'max:100'],
        'page' => ['sometimes', 'integer', 'min:1'],
        'per_page' => ['sometimes', 'integer', 'between:1,100'],
    ];

    public const DELETE = ['reason' => self::REASON, 'version' => self::VERSION];

    /** @return array<string, array<mixed>> */
    public static function add(): array
    {
        return ['idempotency_key' => self::KEY, 'date' => self::DATE, 'amount' => self::amount(), 'installments' => self::INSTALLMENTS, 'note' => self::NOTE, 'due_date' => self::DUE, 'deduct_from_salary' => self::DEDUCT];
    }

    /** @return array<string, array<mixed>> exactly one of `advance_id` (a manual advance or plan row) or `day` (a day advance without a row yet) */
    public static function plan(): array
    {
        return [...self::target(), 'installments' => self::INSTALLMENTS, 'version' => ['nullable', 'integer', 'min:1'], 'due_date' => self::DUE, 'deduct_from_salary' => self::DEDUCT];
    }

    /** @return array<string, array<mixed>> the rows' dates and amounts; AdvanceWrites checks them against the advance */
    public static function installments(): array
    {
        return ['version' => self::VERSION, 'installments' => ['required', 'array', 'min:1', 'max:120'], 'installments.*.due_date' => self::DATE, 'installments.*.amount' => self::amount(), 'installments.*.deduct_from_salary' => ['sometimes', 'boolean'], 'day_amount' => ['sometimes', ...self::amount()]];
    }

    /** @return array<string, array<mixed>> */
    public static function repayment(): array
    {
        return ['idempotency_key' => self::KEY, ...self::target(), 'date' => self::DATE, 'amount' => self::amount(), 'note' => self::NOTE];
    }

    /** @return array<string, array<mixed>> */
    private static function target(): array
    {
        return [
            'advance_id' => ['nullable', 'uuid', 'required_without:day', 'prohibits:day'],
            'day' => ['nullable', 'date_format:Y-m-d', 'required_without:advance_id', 'prohibits:advance_id'],
        ];
    }

    /** @return array<mixed> */
    private static function amount(): array
    {
        $positive = fn (string $attribute, mixed $value, Closure $fail) => preg_match('/[1-9]/', (string) $value) === 1 ?: $fail(__('validation.gt.numeric', ['attribute' => $attribute, 'value' => 0]));

        return ['required', 'string', EmployeeRules::MONEY, $positive];
    }
}
