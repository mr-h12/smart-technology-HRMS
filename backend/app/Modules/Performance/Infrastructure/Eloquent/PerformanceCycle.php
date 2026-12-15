<?php

declare(strict_types=1);

namespace App\Modules\Performance\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/** A half-year cycle «دورة التقييم»: year, half (1 = Jan–Jun, 2 = Jul–Dec), open or closed. */
class PerformanceCycle extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $table = 'performance_cycles';

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'year' => 'integer', 'half' => 'integer'];
}
