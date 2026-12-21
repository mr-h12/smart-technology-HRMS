<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A job HR recruits for «وظيفة»: title, employee type, optional site, openings, open or closed.
 *
 * @property Carbon|null $created_at
 */
class JobOpening extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'openings' => 'integer'];
}
