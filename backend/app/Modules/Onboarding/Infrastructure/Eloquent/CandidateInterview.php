<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One interview of a candidate «مقابلة»: when, who interviewed (a typed name), the result and a note.
 *
 * @property CarbonImmutable $at
 */
class CandidateInterview extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'at' => 'immutable_datetime'];
}
