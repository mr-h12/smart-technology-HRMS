<?php

declare(strict_types=1);

namespace App\Modules\Settings\Presentation;

use App\Modules\Settings\Application\BusinessRules;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SettingController
{
    private const INTEGER = 'regex:/^\d{1,3}$/D';

    private const PERCENT = 'regex:/^(100|[1-9]?\d)$/D';

    private const DECIMAL = 'regex:/^\d{1,6}(\.\d{1,6})?$/D';

    /** Above zero (a divisor), up to 3 whole and 6 decimal digits. */
    private const POSITIVE_DECIMAL = 'regex:/^(?!0+(\.0+)?$)\d{1,3}(\.\d{1,6})?$/D';

    /** Above zero (a divisor): a whole number of up to 3 digits. */
    private const POSITIVE_INTEGER = 'regex:/^(?!0+$)\d{1,3}$/D';

    /** A whole number of minutes, 0 to 720. */
    private const NIGHT_WINDOW = 'regex:/^(?:\d{1,2}|[1-6]\d{2}|7(?:[01]\d|20))$/D';

    /** A fraction of a day, 0 to 1, up to 6 decimal digits (the «نسي البصمة» deductions, F5). */
    private const DAY_FRACTION = 'regex:/^(0(\.\d{1,6})?|1(\.0{1,6})?)$/D';

    private const TIME = 'date_format:H:i';

    private const DAYS = 'regex:/^(saturday|sunday|monday|tuesday|wednesday|thursday|friday)(,(saturday|sunday|monday|tuesday|wednesday|thursday|friday))*$/D';

    private const DIGITS = 'regex:/^\d{1,20}$/D';

    /** A switch: '1' on, '0' off. */
    private const SWITCH = 'in:0,1';

    /** Blank (no limit) or a whole number. */
    private const OPTIONAL_INTEGER = 'regex:/^\d{1,3}$/D';

    /** The settings that may be blank; a blank value is stored as ''. */
    public const OPTIONAL = ['late_permission_max_minutes', 'late_permission_max_per_month', 'early_leave_permission_max_minutes', 'early_leave_permission_max_per_month', 'advance_limit_percent_same_period', 'advance_limit_percent_installments'];

    public const RULES = [
        'month_days' => self::POSITIVE_INTEGER,
        'day_hours' => self::POSITIVE_DECIMAL,
        'overtime_multiplier' => self::DECIMAL,
        'lateness_multiplier_office' => self::DECIMAL,
        'lateness_multiplier_engineer' => self::DECIMAL,
        'lateness_multiplier_permanent_worker' => self::DECIMAL,
        'lateness_multiplier_day_laborer' => self::DECIMAL,
        'office_grace_minutes' => self::INTEGER,
        'tower_transport_divisor' => self::POSITIVE_DECIMAL,
        'night_shift_window_minutes' => self::NIGHT_WINDOW,
        'missed_punch_deduction_days' => self::DAY_FRACTION,
        'office_shift_start' => self::TIME,
        'office_shift_end' => self::TIME,
        'worker_shift_start' => self::TIME,
        'worker_shift_end' => self::TIME,
        'manager_yesterday_until' => self::TIME,
        'weekly_off_office' => self::DAYS,
        'weekly_off_field' => self::DAYS,
        'leave_days_under_one_year' => self::INTEGER,
        'leave_days_one_year_plus' => self::INTEGER,
        'leave_casual_days' => self::INTEGER,
        // from leave_decision_first_year (2027; a migration-only setting, as leave_carry_first_year)
        'leave_days_under_one_year_2027' => self::INTEGER,
        'leave_days_one_year_plus_2027' => self::INTEGER,
        'leave_days_casual_2027' => self::INTEGER,
        'leave_annual_notice_days' => self::INTEGER,
        'sick_leave_pay_percent' => self::PERCENT,
        'reminder_days_contract_end' => self::INTEGER,
        'reminder_days_probation_end' => self::INTEGER,
        'reminder_days_document_expiry' => self::INTEGER,
        'probation_days' => self::INTEGER,
        'notification_overdue_working_days' => self::INTEGER,
        'company_insurance_number' => self::DIGITS,
        'overtime_needs_approval_engineer' => self::SWITCH,
        'overtime_needs_approval_permanent_worker' => self::SWITCH,
        'overtime_needs_approval_day_laborer' => self::SWITCH,
        'late_permission_max_minutes' => self::OPTIONAL_INTEGER,
        'late_permission_max_per_month' => self::OPTIONAL_INTEGER,
        'early_leave_permission_max_minutes' => self::OPTIONAL_INTEGER,
        'early_leave_permission_max_per_month' => self::OPTIONAL_INTEGER,
        // percent of pay, above 100 allowed (an advance of two salaries is 200)
        'advance_limit_percent_same_period' => self::OPTIONAL_INTEGER,
        'advance_limit_percent_installments' => self::OPTIONAL_INTEGER,
        'early_leave_hr_signs_office' => self::SWITCH,
        // leave_carry_first_year is not here: the owner set it (2027) and only a migration changes it
        'leave_cashout_min_years' => self::INTEGER,
        'leave_cashout_day_value_office' => self::DECIMAL,
        'leave_cashout_day_value_engineer' => self::DECIMAL,
        'leave_cashout_day_value_permanent_worker' => self::DECIMAL,
    ];

    public function __construct(private readonly BusinessRules $rules) {}

    public function index(Request $request): JsonResponse
    {
        return self::answer($request, $this->rules->all());
    }

    public function update(Request $request): JsonResponse
    {
        /** @var array<string, string|null> $values */
        $values = $request->validate(array_merge(
            array_map(fn (string $rule) => ['sometimes', 'string', $rule], self::RULES),
            array_fill_keys(self::OPTIONAL, ['sometimes', 'nullable', 'string', self::OPTIONAL_INTEGER]),
            ['version' => ['sometimes', 'string', 'size:64']],
        ));
        $version = $values['version'] ?? null;
        unset($values['version']);

        return self::answer($request, $this->rules->update(array_map(fn (?string $v) => $v ?? '', $values), $version));
    }

    /** @param  array<string, string>  $values */
    private static function answer(Request $request, array $values): JsonResponse
    {
        return ApiEnvelope::single($request, [...$values, 'version' => BusinessRules::version($values)]);
    }
}
