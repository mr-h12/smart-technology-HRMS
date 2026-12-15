<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Localization\ArabicFormDate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * The company's «خطاب قبول توظيف» (docs/templates/job offer.docx), printed from a candidate «مرشح» (owner 2026-12-09, onboarding س1 ب,
 * س2 ب): the name, address, job title, the salary HR typed, the reply deadline and the start date all come from the candidate. The
 * candidate signs the acceptance by hand. The export carries the employee only once the candidate was hired.
 */
final class JobOfferPdf implements PdfDocument
{
    public function rules(): array
    {
        return ['paper_decision_date' => ['missing']];
    }

    public function normalise(array $fields): array
    {
        return $fields;
    }

    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
    {
        $c = DB::table('candidates')->where('id', $subjectId)->whereNull('deleted_at')->lockForUpdate()->first() ?? throw new ModelNotFoundException;
        // the offer prints only once it is made (recruitment, owner 2026-12-15): before it there is no salary or date to print
        if (! in_array($c->status, ['offered', 'accepted', 'hired'], true)) {
            throw ValidationException::withMessages(['subject_id' => __('onboarding.offer_not_made')]);
        }

        return [$c->employee_id === null ? null : (string) $c->employee_id, [
            'candidate_id' => $subjectId,
            'name_ar' => (string) $c->name_ar, 'gender' => (string) $c->gender, 'address' => $c->address,
            'job_title' => (string) $c->job_title, 'salary' => (string) $c->salary, 'reply_by' => (string) $c->reply_by,
            'hire_date' => (string) $c->start_date,
            'issued_on' => now('Africa/Cairo')->toDateString(),
        ]];
    }

    public function subjectColumn(): string
    {
        return 'snapshot->candidate_id';
    }

    public function view(array $snapshot): array
    {
        return ['pdf.job-offer-letter', [
            'title' => 'خطاب قبول توظيف',
            'logo' => FilePdfAssets::asset('letterhead/logo.png', 'image/png'),
            'issued' => ArabicFormDate::spaced($snapshot['issued_on'])['date'],
            'replyBy' => ArabicFormDate::spaced($snapshot['reply_by'])['date'],
            'starts' => ArabicFormDate::spaced($snapshot['hire_date'])['date'],
            'salary' => bcround($snapshot['salary'], 2),
        ]];
    }

    /** Never signed. */
    public function approval(stdClass $export, Authenticatable $actor, bool $lock): ?string
    {
        throw new ConcurrencyConflict;
    }

    /** Never signed. */
    public function signable(Builder $exports, Authenticatable $actor): Builder
    {
        return $exports->whereRaw('false');
    }
}
