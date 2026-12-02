<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Infrastructure\Eloquent;

use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/**
 * The one fingerprint device's settings and pull status (device link spec). Not Audited: FingerprintDevices writes its own audit
 * row, so the communication key never reaches the audit log; the key is encrypted at rest and hidden from every array.
 */
class FingerprintDevice extends Model
{
    use HasStandardColumns;

    protected $guarded = [];

    protected $hidden = ['comm_key'];

    protected $casts = [
        'enabled' => 'boolean',
        'port' => 'integer',
        'comm_key' => 'encrypted',
        'version' => 'integer',
        'failures' => 'integer',
        'failure_notified' => 'boolean',
        'last_pull_at' => 'datetime',
        'last_success_at' => 'datetime',
    ];
}
