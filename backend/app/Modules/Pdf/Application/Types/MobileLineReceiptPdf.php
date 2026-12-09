<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Localization\ArabicFormDate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The company's «استلام خط موبايل» (docs/templates/استلام خط موبايل.docx): the employee's receipt for a mobile line in the custody
 * register. Every value comes from the custody item (the line number, the hand-over day) and the employee; nothing is typed. The
 * paper holds three receipts to cut apart; the PDF prints one, for this line (⚑ owner).
 */
final class MobileLineReceiptPdf implements PdfDocument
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
        $item = DB::table('custody_items')->where(['id' => $subjectId, 'kind' => 'mobile_line'])->whereNull('deleted_at')
            ->lockForUpdate()->first() ?? throw new ModelNotFoundException;
        $employeeId = (string) $item->employee_id;
        $employee = Employee::query()->withTrashed()->findOrFail($employeeId, ['name_ar', 'name_en', 'code', 'gender'])->toArray();

        return [$employeeId, [
            ...array_intersect_key($employee, array_flip(['name_ar', 'name_en', 'code', 'gender'])),
            ...$fields,
            'custody_item_id' => $subjectId,
            'line_number' => (string) $item->identifier,
            'handed_on' => (string) $item->handed_on,
        ]];
    }

    public function subjectColumn(): string
    {
        return 'snapshot->custody_item_id';
    }

    public function view(array $snapshot): array
    {
        return ['pdf.mobile-line-receipt', [
            'title' => 'استلام خط موبايل',
            'logo' => FilePdfAssets::asset('letterhead/logo.png', 'image/png'),
            'written' => ArabicFormDate::onDay($snapshot['handed_on']),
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
