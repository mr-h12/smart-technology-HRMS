<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Infrastructure\Eloquent;

use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** A site manager's sign-off of one field employee's period. Not Audited: AttendanceSignoffs::sign writes its own audit event. */
class AttendanceSignoff extends Model
{
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['signed_at' => 'datetime'];
}
