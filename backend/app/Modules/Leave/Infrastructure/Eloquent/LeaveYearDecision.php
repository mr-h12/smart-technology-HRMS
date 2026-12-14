<?php

declare(strict_types=1);

namespace App\Modules\Leave\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use App\Support\Database\Precision;
use Illuminate\Database\Eloquent\Model;

/** HR's year-end choice for one employee and year, and the CEO's decision on a cash-out (leave_year_decisions). */
class LeaveYearDecision extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = [
        'year' => 'integer', 'days' => 'integer', 'balance_days' => 'integer', 'service_years' => 'integer', 'version' => 'integer',
        'day_value' => Precision::CAST_MONEY, 'amount' => Precision::CAST_MONEY, 'decided_at' => 'datetime',
    ];
}
