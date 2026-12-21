<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** HR kept the stored day over the device's punches; the day waits again only when a newer punch arrives for it (owner, 2026-11-29). */
class FingerprintDayKeep extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['kept_version' => 'integer', 'kept_at' => 'datetime'];
}
