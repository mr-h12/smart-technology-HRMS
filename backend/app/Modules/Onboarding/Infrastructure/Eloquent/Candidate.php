<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** A person HR offered a job, before they are an employee. */
class Candidate extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'start_date' => 'date:Y-m-d', 'reply_by' => 'date:Y-m-d'];
}
