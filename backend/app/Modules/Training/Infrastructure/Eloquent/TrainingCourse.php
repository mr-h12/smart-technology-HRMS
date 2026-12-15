<?php

declare(strict_types=1);

namespace App\Modules\Training\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A training course «دورة تدريبية»: title, provider (null = internal), dates, location.
 *
 * @property CarbonImmutable $start_date
 * @property CarbonImmutable $end_date
 */
class TrainingCourse extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'start_date' => 'immutable_date', 'end_date' => 'immutable_date'];
}
