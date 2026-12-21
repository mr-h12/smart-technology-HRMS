<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Infrastructure\Eloquent;

use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** The computed sheet frozen at one close. Not Audited: each transition writes its own audit event. */
class PayrollSnapshot extends Model
{
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['data' => 'array', 'number' => 'integer', 'closed_at' => 'datetime', 'decided_at' => 'datetime', 'stale_at' => 'datetime'];
}
