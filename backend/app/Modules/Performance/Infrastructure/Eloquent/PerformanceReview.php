<?php

declare(strict_types=1);

namespace App\Modules\Performance\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One employee's review in one cycle «تقييم»: the criteria as scored (names copied), their average, the rater and the status.
 *
 * @property list<array{criterion_id: string, name_ar: string, name_en: string|null, score: int}> $scores
 * @property string|null $note
 * @property string|null $return_reason
 * @property string|null $edit_reason
 * @property string|null $approved_by
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $approved_at
 * @property Carbon|null $updated_at
 */
class PerformanceReview extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'scores' => 'array', 'submitted_at' => 'immutable_datetime', 'approved_at' => 'immutable_datetime'];
}
