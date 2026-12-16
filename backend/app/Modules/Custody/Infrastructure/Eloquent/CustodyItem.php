<?php

declare(strict_types=1);

namespace App\Modules\Custody\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** One item an employee holds, from the day it was handed over to the day it was closed (null while held or in repair); `status` says how it stands. */
class CustodyItem extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'handed_on' => 'date:Y-m-d', 'returned_on' => 'date:Y-m-d'];
}
