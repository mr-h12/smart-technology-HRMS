<?php

declare(strict_types=1);

namespace App\Modules\Licence\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** A server that runs this database without a licence, since `created_at`; deleted when it gets one. */
class LicenceGap extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];
}
