<?php

declare(strict_types=1);

namespace App\Modules\Offboarding\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** The employee's offboarding case: why and when the employment ends, the clearance day and the end-of-service figure HR settled. */
class EmployeeOffboarding extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'submitted_on' => 'date:Y-m-d', 'last_day' => 'date:Y-m-d', 'cleared_on' => 'date:Y-m-d'];
}
