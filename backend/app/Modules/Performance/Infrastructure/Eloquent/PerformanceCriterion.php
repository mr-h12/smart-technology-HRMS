<?php

declare(strict_types=1);

namespace App\Modules\Performance\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** A criterion HR scores reviews on «معيار», 1–5. */
class PerformanceCriterion extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $table = 'performance_criteria';

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'sort' => 'integer', 'active' => 'boolean'];
}
