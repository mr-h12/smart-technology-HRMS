<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** HR's probation decision for one employee. */
class ProbationReview extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'decided_on' => 'date:Y-m-d', 'extended_to' => 'date:Y-m-d'];
}
