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

    private const TIME = 'date_format:H:i';

    private const DAYS = 'regex:/^(saturday|sunday|monday|tuesday|wednesday|thursday|friday)(,(saturday|sunday|monday|tuesday|wednesday|thursday|friday))*$/D';

    private const DIGITS = 'regex:/^\d{1,20}$/D';

    /** A switch: '1' on, '0' off. */
    private const SWITCH = 'in:0,1';

    public const RULES = [
        'month_days' => self::INTEGER,
        'day_hours' => self::DECIMAL,
        'overtime_multiplier' => self::DECIMAL,
        'lateness_multiplier_office' => self::DECIMAL,
        'lateness_multiplier_engineer' => self::DECIMAL,
        'lateness_multiplier_permanent_worker' => self::DECIMAL,
        'lateness_multiplier_day_laborer' => self::DECIMAL,
        'office_grace_minutes' => self::INTEGER,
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
        'sick_leave_pay_percent' => self::PERCENT,
        'company_insurance_number' => self::DIGITS,
        'overtime_needs_approval_engineer' => self::SWITCH,
        'overtime_needs_approval_permanent_worker' => self::SWITCH,
        'overtime_needs_approval_day_laborer' => self::SWITCH,
    ];

    public function __construct(private readonly BusinessRules $rules) {}

    public function index(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, $this->rules->all());
    }

    public function update(Request $request): JsonResponse
    {
        /** @var array<string, string> $values */
        $values = $request->validate(array_map(fn (string $rule) => ['sometimes', 'string', $rule], self::RULES));

        return ApiEnvelope::single($request, $this->rules->update($values));
    }
}
