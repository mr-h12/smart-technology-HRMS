<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Infrastructure\Eloquent;

use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** One payment against a closed sheet line. Not Audited: record and cancel write their own audit events. */
class PayrollPayment extends Model
{
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['paid_on' => 'date', 'cancelled_at' => 'datetime'];
}
