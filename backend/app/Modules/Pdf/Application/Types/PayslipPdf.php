<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Support\Database\ConcurrencyConflict;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use LogicException;
use stdClass;

final class PayslipPdf implements PdfDocument
{
    public function rules(): array
    {
        return [];
    }

    public function normalise(array $fields): array
    {
        return $fields;
    }

    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
    {
        throw new LogicException('not built yet');
    }

    public function subjectColumn(): string
    {
        return 'employee_id';
    }

    public function view(array $snapshot): array
    {
        return ['pdf.payslip', ['title' => 'مفردات مرتب']];
    }

    /** Never signed: approval happened at period level. */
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
