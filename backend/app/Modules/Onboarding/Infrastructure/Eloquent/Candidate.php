<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A person applying for a job, before they are an employee (recruitment, owner 2026-12-15).
 *
 * @property Carbon|null $start_date null until the offer is made
 * @property Carbon|null $reply_by null until the offer is made
 * @property string|null $salary null until the offer is made
 * @property Carbon|null $created_at
 */
class Candidate extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'start_date' => 'date:Y-m-d', 'reply_by' => 'date:Y-m-d'];
}
