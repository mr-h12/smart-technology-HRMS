<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use App\Support\Database\Precision;
use Illuminate\Database\Eloquent\Model;

/** An advance that is not only a day's amount: a manual one HR typed, or the installment plan of a day advance (source 'day', amount null). */
class EmployeeAdvance extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['amount' => Precision::CAST_MONEY, 'installments' => 'integer', 'version' => 'integer', 'deduct_from_salary' => 'boolean'];
}
