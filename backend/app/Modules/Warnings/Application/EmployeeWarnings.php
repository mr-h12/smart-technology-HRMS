<?php

declare(strict_types=1);

namespace App\Modules\Warnings\Application;

use App\Modules\Warnings\Infrastructure\Eloquent\EmployeeWarning;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * An employee's warnings (إنذار, Release 3 item 2). HR writes the text for each case (client question 17, answer أ: free text, no
 * ready-made violation list ⚑) and prints the company's «نموذج انذار». A wrong one is corrected or removed (the audit log keeps both).
 */
final class EmployeeWarnings
{
    /** Printable limit: the paragraph must keep the form on one A4 page. */
    public const MAX_BODY = 1200;

    /** @return list<array<string, mixed>> newest first */
    public function forEmployee(string $employeeId): array
    {
        return array_values(EmployeeWarning::where('employee_id', $employeeId)->orderByDesc('issued_on')->orderByDesc('id')->get()
            ->map(fn (EmployeeWarning $w) => self::row($w))->all());
    }

    /** @return array<string, mixed> */
    public function give(string $employeeId, string $issuedOn, string $body): array
    {
        return self::row(EmployeeWarning::create(['employee_id' => $employeeId, 'issued_on' => $issuedOn, 'body' => $body, 'version' => 1]));
    }

    /**
     * @param  array{issued_on?: string, body?: string}  $data
     * @return array<string, mixed>
     */
    public function correct(string $employeeId, string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($employeeId, $id, $version, $data): array {
            $w = $this->locked($employeeId, $id, $version);
            $w->fill([...$data, 'version' => $version + 1])->save();

            return self::row($w);
        });
    }

    public function remove(string $employeeId, string $id, int $version): void
    {
        DB::transaction(fn () => $this->locked($employeeId, $id, $version)->delete());
    }

    private function locked(string $employeeId, string $id, int $version): EmployeeWarning
    {
        $w = EmployeeWarning::where('employee_id', $employeeId)->lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
        if ($w->version !== $version) {
            throw new ConcurrencyConflict;
        }

        return $w;
    }

    /** @return array<string, mixed> */
    private static function row(EmployeeWarning $w): array
    {
        return ['id' => $w->id, 'employee_id' => $w->employee_id, 'issued_on' => $w->issued_on->format('Y-m-d'), 'body' => $w->body, 'version' => $w->version];
    }
}
