<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** HR's choice for one office day on the «لم يبصم» list (F5): it holds while the attendance day keeps the version the choice wrote. */
class MissedPunchDecision extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['day_version' => 'integer', 'version' => 'integer'];
}
