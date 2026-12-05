<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Infrastructure\Eloquent;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** One punch pulled from the device, kept as read (device link spec, "Storing punches"); unique per (device user, date, time). */
class FingerprintPunch extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['pulled_at' => 'datetime'];

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }
}
