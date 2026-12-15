<?php

declare(strict_types=1);

namespace App\Modules\Training\Infrastructure\Eloquent;

use App\Modules\Audit\Infrastructure\Audited;
use App\Support\Database\HasStandardColumns;
use Illuminate\Database\Eloquent\Model;

/**
 * One employee in one course «تسجيل»: enrolled, completed or absent, with an optional certificate.
 *
 * @property string|null $note
 * @property string|null $cert_id
 * @property string|null $cert_mime
 * @property string|null $cert_original_name
 * @property int|null $cert_size_bytes
 */
class TrainingEnrolment extends Model
{
    use Audited;
    use HasStandardColumns;

    protected $guarded = [];

    protected $casts = ['version' => 'integer', 'cert_size_bytes' => 'integer'];
}
