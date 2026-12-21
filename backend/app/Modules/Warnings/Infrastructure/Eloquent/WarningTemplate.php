<?php

declare(strict_types=1);

namespace App\Modules\Warnings\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** One ready-made violation text HR keeps for warnings. */
class WarningTemplate extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'active' => 'boolean'];
}
