<?php

declare(strict_types=1);

namespace App\Modules\Warnings\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** One warning (إنذار) HR gave an employee: its day and the text HR wrote for the case. */
class EmployeeWarning extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'issued_on' => 'date:Y-m-d'];
}
