<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * The company's «إستقالة» (docs/templates/إستقالة.docx): the employee's letter to the general manager, from a resignation case. The
 * name and national ID come from the employee; the paper has no date line and the employee signs by hand.
 */
final class ResignationPdf implements PdfDocument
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
        [$case, $employeeId, $employee] = OffboardingCase::load($subjectId, fn (stdClass $c) => $c->kind === 'resignation');

        return [$employeeId, [...$employee, ...$fields, 'offboarding_id' => $subjectId, 'submitted_on' => (string) $case->submitted_on]];
    }

    public function subjectColumn(): string
    {
        return 'snapshot->offboarding_id';
    }

    public function view(array $snapshot): array
    {
        return ['pdf.resignation-letter', ['title' => 'إستقالة', 'logo' => FilePdfAssets::asset('letterhead/logo.png', 'image/png')]];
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
