<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Localization\ArabicFormDate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * The company's «شهادة إخلاء طرف» (docs/templates/شهادة اخلاء طرف.docx), only from a case HR cleared, which needs every custody item
 * back: dated on the clearance day, the contract ending on the case's last day. HR types the job title; the departments sign by hand.
 */
final class ClearancePdf implements PdfDocument
{
    public const LIMITS = ['job_title' => 80];

    public function rules(): array
    {
        return ['job_title' => ['required', 'string', 'max:'.self::LIMITS['job_title']], 'paper_decision_date' => ['missing']];
    }

    public function normalise(array $fields): array
    {
        return $fields;
    }

    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
    {
        [$case, $employeeId, $employee] = OffboardingCase::load($subjectId, fn (stdClass $c) => $c->cleared_on !== null);
        // a return undone after the clearance puts an item back in the employee's hands: no certificate until it is back again
        $held = DB::table('custody_items')->where('employee_id', $employeeId)->whereNull('returned_on')->whereNull('deleted_at')->count();
        if ($held > 0) {
            throw ValidationException::withMessages(['job_title' => trans_choice('offboarding.custody_held', $held, ['count' => $held])]);
        }

        return [$employeeId, [...$employee, ...$fields, 'offboarding_id' => $subjectId, 'last_day' => (string) $case->last_day, 'cleared_on' => (string) $case->cleared_on]];
    }

    public function subjectColumn(): string
    {
        return 'snapshot->offboarding_id';
    }

    public function view(array $snapshot): array
    {
        return ['pdf.clearance', [
            'title' => 'شهادة إخلاء طرف',
            'logo' => FilePdfAssets::asset('letterhead/logo.png', 'image/png'),
            'day' => ArabicFormDate::spaced($snapshot['cleared_on']),
            'ends' => ArabicFormDate::format($snapshot['last_day'])['date'],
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
