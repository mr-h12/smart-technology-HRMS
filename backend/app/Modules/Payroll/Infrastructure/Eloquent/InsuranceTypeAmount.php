<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use App\Support\Database\Precision;
use Illuminate\Database\Eloquent\Model;

/** An employee type's monthly insurance deduction from a payroll period on. */
class InsuranceTypeAmount extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['amount' => Precision::CAST_MONEY];
}
