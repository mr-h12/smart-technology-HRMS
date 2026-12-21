<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Infrastructure\Eloquent;

use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** One group's payroll period; no row means open. Not Audited: each transition writes its own audit event. */
class PayrollPeriod extends Model
{
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer'];
}
