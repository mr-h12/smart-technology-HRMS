<?php

declare(strict_types=1);

namespace App\Modules\Leave\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** Whether HR closed a leave year's year-end decisions (leave_year_closes); a reopen keeps its reason. */
class LeaveYearClose extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['year' => 'integer', 'closed' => 'boolean', 'closed_at' => 'datetime', 'reopened_at' => 'datetime', 'version' => 'integer'];
}
