<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use Illuminate\Database\Query\Builder;
use stdClass;

/** Everything that varies per PdfType; PdfExports::document() picks the class. */
interface PdfDocument
{
    /** @return array<string, list<string>> Laravel rules for the keys of the form's fields */
    public function rules(): array;

    /**
     * The validated fields as the snapshot stores them (optional keys filled, casts applied); a replay compares these.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function normalise(array $fields): array;

    /**
     * Locks the subject row, checks reach and builds the snapshot.
     *
     * @param  array<string, mixed>  $fields  normalised
     * @return array{0: string|null, 1: array<string, mixed>} [employee_id, snapshot]; null for a subject that is no employee yet (a candidate)
     */
    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array;

    /** The hr_form_exports column (or snapshot path) that holds the subject id. */
    public function subjectColumn(): string;

    /**
     * The view data must hold `title`, the form name that `pdf.page` prints with the serial as the PDF's document title.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{0: view-string, 1: array<string, mixed>} [view name, type-specific view data]
     */
    public function view(array $snapshot): array;

    /** The paper's own rule for signing a line of this copy (the leave request: the leave is approved); throws 409 when it refuses. $lock: sign's transaction locks the subject row, a read does not. */
    public function signRule(stdClass $export, bool $lock): void;

    /** The same rule as SQL, so the awaiting-signature list filters in the database. */
    public function signable(Builder $exports): Builder;
}
