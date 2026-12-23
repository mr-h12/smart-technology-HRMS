<?php

declare(strict_types=1);

namespace App\Modules\Employees\Application;

use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Employees\Domain\Gender;
use App\Modules\Employees\Domain\PayMethod;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use Closure;
use Illuminate\Validation\Rule;

/** The employee validation rules, shared by the API and the master-data importer so both accept exactly the same input. */
final class EmployeeRules
{
    private const AMOUNT = '\d{1,12}(\.\d{1,6})?';

    /** An amount as the API takes it: up to 12 digits and 6 decimals, as text so no float touches it. */
    public const MONEY = 'regex:/^'.self::AMOUNT.'$/D';

    /** The same, below zero too (a payroll net override). */
    public const SIGNED_MONEY = 'regex:/^-?'.self::AMOUNT.'$/D';

    /** A wage that must be above zero. */
    public const POSITIVE = 'not_regex:/^0+(\.0+)?$/D';

    /** An Egyptian mobile number, kept as text so its leading 0 survives (owner, 2026-11-03). */
    public const MOBILE = 'regex:/^01[0125]\d{8}$/D';

    /** At least three words, as a site manager's new day laborer needs (owner, 2026-11-19); the caller trims and collapses spaces first. */
    public const THREE_PART_NAME = 'regex:/^\S+( \S+){2,}$/uD';

    /**
     * A fingerprint name as the database compares it: the six ASCII whitespace characters removed, then lower-cased (FP-2).
     * The source of truth for uniqueness; the expression index of normalise_fingerprint_name_unique holds the same text.
     */
    public const FINGERPRINT_KEY_SQL = self::KEY_OPEN.'fingerprint_name'.self::KEY_CLOSE;

    /** FINGERPRINT_KEY_SQL of a bound `?` and of a `value` column, so the database alone normalises both sides of a match (#88). */
    public const FINGERPRINT_KEY_OF_BINDING_SQL = self::KEY_OPEN.'?::text'.self::KEY_CLOSE;

    public const FINGERPRINT_KEY_OF_VALUE_SQL = self::KEY_OPEN.'value'.self::KEY_CLOSE;

    private const KEY_OPEN = 'lower(regexp_replace(';

    private const KEY_CLOSE = <<<'SQL'
        , '[ \t\n\r\f\v]+', '', 'g'))
        SQL;

    /**
     * FINGERPRINT_KEY_SQL in PHP, for a check inside one file only. PHP and PostgreSQL lower-case a few letters differently (final
     * sigma, dotted capital I, #88), so anything compared with stored names goes through the SQL keys instead. PCRE's \v
     * would also match the byte 0x85 inside UTF-8 letters, so the vertical tab is \x0B.
     */
    public static function fingerprintKey(string $name): string
    {
        return mb_strtolower((string) preg_replace('/[ \t\n\r\f\x0B]+/', '', $name));
    }

    /** @return array<string, array<mixed>> */
    public static function store(): array
    {
        return [
            ...self::identity(false),
            'type' => ['required', Rule::enum(EmployeeType::class)],
            ...self::pay(),
            'effective_from' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<string, array<mixed>> */
    public static function pay(): array
    {
        return [
            'salary' => ['nullable', self::MONEY],
            'raise' => ['nullable', self::MONEY],
            'insured_basic' => ['nullable', self::MONEY],
            'insurance_deduction' => ['nullable', self::MONEY],
            'daily_wage' => ['nullable', self::MONEY],
            'shift_start' => ['nullable', 'date_format:H:i'],
            'shift_end' => ['nullable', 'date_format:H:i'],
        ];
    }

    /** @return array<string, array<mixed>> */
    public static function identity(bool $patch, ?string $id = null): array
    {
        $r = fn (array $rules) => $patch ? ['sometimes', ...$rules] : $rules;
        $unique = fn (string $col) => Rule::unique('employees', $col)->ignore($id);

        return [
            'name_ar' => $r(['required', 'string']),
            'name_en' => ['nullable', 'string'],
            'fingerprint_name' => ['nullable', 'string', self::uniqueFingerprintName($id)],
            'gender' => $r(['required', Rule::enum(Gender::class)]),
            'national_id' => ['nullable', 'digits:14', $unique('national_id')],
            'insurance_no' => ['nullable', 'string'],
            'phone' => ['nullable', 'string', self::MOBILE],
            'email' => ['nullable', 'string', 'max:255', 'email:rfc'],
            'address' => ['nullable', 'string'],
            'department' => ['nullable', 'string'],
            'residence_id' => ['nullable', 'uuid', Rule::exists('residences', 'id')->whereNull('deleted_at')],
            'pay_method' => ['sometimes', Rule::enum(PayMethod::class)],
            'bank_account' => ['nullable', 'string'],
            'hire_date' => ['nullable', 'date_format:Y-m-d'],
            'contract_end_date' => ['nullable', 'date_format:Y-m-d'],
            'termination_date' => ['nullable', 'date_format:Y-m-d'],
            'termination_reason' => ['nullable', 'string'],
            'hr_notes' => ['nullable', 'string'],
            'crm_user_id' => ['nullable', 'uuid'],
        ];
    }

    /** No other employee not soft-deleted (archived ones included) holds the same key, as the database computes it (#88). */
    private static function uniqueFingerprintName(?string $id): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($id): void {
            $taken = is_string($value) && Employee::query()
                ->whereRaw(self::FINGERPRINT_KEY_SQL.' = '.self::FINGERPRINT_KEY_OF_BINDING_SQL, [$value])
                ->when($id !== null, fn ($q) => $q->whereKeyNot($id))
                ->exists();
            if ($taken) {
                $fail('validation.unique')->translate();
            }
        };
    }
}
