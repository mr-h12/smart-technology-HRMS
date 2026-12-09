<?php

declare(strict_types=1);

namespace App\Modules\Custody\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** One custody kind in HR's list; items name it by `code`. */
class CustodyKindRow extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $table = 'custody_kinds';

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'active' => 'boolean'];
}
