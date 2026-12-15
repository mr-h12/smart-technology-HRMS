<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Pdf\Infrastructure\FilePdfAssets;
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

    /** Signable as soon as the copy is: no rule of its own. */
    public function signRule(stdClass $export, bool $lock): void {}

    /** No rule of its own. */
    public function signable(Builder $exports): Builder
    {
        return $exports;
    }
}
