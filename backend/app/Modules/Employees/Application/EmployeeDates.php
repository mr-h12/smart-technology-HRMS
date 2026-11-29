<?php

declare(strict_types=1);

namespace App\Modules\Employees\Application;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Employees\Infrastructure\Eloquent\EmployeeDocument;
use Illuminate\Database\Eloquent\Builder;

/**
 * The stored dates other modules remind about, so they never query Employees' tables. Every method keeps only live employees not
 * archived on $on (no termination date before it: the termination day itself is still worked, CONTEXT.md, Archive) and dates in
 * [$from, $to]; a null bound is open. Rows are sorted by date.
 */
final class EmployeeDates
{
    /** @return list<array{employee_id: string, date: string}> */
    public function contractEnds(?string $from, ?string $to, string $on): array
    {
        return $this->column('contract_end_date', $from, $to, $on);
    }

    /** @return list<array{employee_id: string, date: string}> */
    public function hireDates(?string $from, ?string $to, string $on): array
    {
        return $this->column('hire_date', $from, $to, $on);
    }

    /** @return list<array{employee_id: string, date: string, document_id: string, kind: string}> live documents with an expiry date */
    public function documentExpiries(?string $from, ?string $to, string $on): array
    {
        $employees = $this->employedOn($on)->select('id');
        $rows = EmployeeDocument::query()
            ->whereIn('employee_id', $employees)
            ->whereNotNull('expires_at')
            ->when($from !== null, fn (Builder $q) => $q->where('expires_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('expires_at', '<=', $to))
            ->orderBy('expires_at')->orderBy('id')
            ->get(['id', 'employee_id', 'kind', 'expires_at']);

        return array_values($rows->map(fn (EmployeeDocument $d) => [
            'employee_id' => (string) $d->employee_id,
            'date' => substr((string) $d->getRawOriginal('expires_at'), 0, 10),
            'document_id' => (string) $d->id,
            'kind' => (string) $d->kind,
        ])->all());
    }

    /** @return list<array{employee_id: string, date: string}> */
    private function column(string $column, ?string $from, ?string $to, string $on): array
    {
        $rows = $this->employedOn($on)
            ->whereNotNull($column)
            ->when($from !== null, fn (Builder $q) => $q->where($column, '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where($column, '<=', $to))
            ->orderBy($column)->orderBy('code')
            ->get(['id', $column]);

        return array_values($rows->map(fn (Employee $e) => [
            'employee_id' => (string) $e->id,
            'date' => substr((string) $e->getRawOriginal($column), 0, 10),
        ])->all());
    }

    /** @return Builder<Employee> */
    private function employedOn(string $on): Builder
    {
        return Employee::query()->where(fn (Builder $q) => $q->whereNull('termination_date')->orWhere('termination_date', '>=', $on));
    }
}
