<?php

declare(strict_types=1);

namespace App\Modules\Custody\Application;

use App\Modules\Custody\Domain\BuiltInCustodyKind;
use App\Modules\Custody\Infrastructure\Eloquent\CustodyItem;
use App\Modules\Custody\Infrastructure\Eloquent\CustodyKindRow;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The custody register (عهدة, Release 3 item 5): HR records each item handed to an employee and the day it came back. An item still
 * held keeps the clearance (إخلاء طرف) from being issued. A return may be recorded after the employee left; a wrong entry is removed
 * (soft-deleted, the audit log keeps it).
 */
final class CustodyRegister
{
    public function __construct(private readonly CustodyKinds $kinds) {}

    /** @return list<array<string, mixed>> the employee's items, those still held first, then the newest */
    public function forEmployee(string $employeeId): array
    {
        $names = self::names();

        return array_values(CustodyItem::where('employee_id', $employeeId)
            ->orderByRaw('returned_on is not null')->orderByDesc('handed_on')->orderByDesc('id')->get()
            ->map(fn (CustodyItem $i) => self::row($i, $names))->all());
    }

    /** @return list<array<string, mixed>> the items the employee still holds */
    public function held(string $employeeId): array
    {
        $names = self::names();

        return array_values(CustodyItem::where('employee_id', $employeeId)->whereNull('returned_on')->orderBy('handed_on')->get()
            ->map(fn (CustodyItem $i) => self::row($i, $names))->all());
    }

    /**
     * The items still held, as open items that hold back a termination date (owner 2026-12-09, custody س1). Locks the employee's
     * held items, so a return in flight settles first; call inside the caller's transaction.
     *
     * @return list<array{kind: string, id: string, description: string}>
     */
    public function openItems(string $employeeId): array
    {
        return array_values(CustodyItem::where('employee_id', $employeeId)->whereNull('returned_on')->orderBy('handed_on')->orderBy('id')->lockForUpdate()->get()
            ->map(fn (CustodyItem $i) => ['kind' => 'custody', 'id' => (string) $i->id, 'description' => $i->description])->all());
    }

    /**
     * @param  array{kind: string, description: string, identifier?: string|null, amount?: string|null, handed_on: string, note?: string|null}  $data
     * @return array<string, mixed>
     */
    public function hand(string $employeeId, array $data): array
    {
        return DB::transaction(function () use ($employeeId, $data): array {
            // an employee with a termination date takes no new custody: the date waits for every item (owner 2026-12-09, custody س1),
            // so an item handed after it would leave with them. The lock settles a termination date being saved at the same time.
            if (Employee::whereKey($employeeId)->lockForUpdate()->value('termination_date') !== null) {
                throw ValidationException::withMessages(['handed_on' => __('custody.employee_leaving')]);
            }
            $this->assertUsable($data['kind']);
            $item = new CustodyItem([
                'employee_id' => $employeeId, 'kind' => $data['kind'], 'description' => $data['description'], 'identifier' => $data['identifier'] ?? null,
                'amount' => $data['amount'] ?? null, 'handed_on' => $data['handed_on'], 'note' => $data['note'] ?? null, 'version' => 1,
            ]);
            self::assertDetails($item);
            $item->save();

            return self::row($item->refresh());   // the amount as stored (NUMERIC 18,6), the same on every read
        });
    }

    /**
     * Corrects an item's details; a returned item keeps its return.
     *
     * @param  array{kind?: string, description?: string, identifier?: string|null, amount?: string|null, handed_on?: string, note?: string|null}  $data
     * @return array<string, mixed>
     */
    public function correct(string $employeeId, string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($employeeId, $id, $version, $data): array {
            $item = $this->locked($employeeId, $id, $version);
            $handed = $data['handed_on'] ?? $item->handed_on->format('Y-m-d');
            if ($item->returned_on !== null && $handed > $item->returned_on->format('Y-m-d')) {
                throw ValidationException::withMessages(['handed_on' => __('custody.handed_after_return')]);
            }
            if (isset($data['kind']) && $data['kind'] !== $item->kind) {
                $this->assertUsable($data['kind']);
            }
            $item->fill($data);
            if ($item->kind !== BuiltInCustodyKind::Money->value && ! array_key_exists('amount', $data)) {
                $item->amount = null;   // moved off cash custody: the amount goes with it
            }
            self::assertDetails($item);
            $item->version = $version + 1;
            $item->save();

            return self::row($item->refresh());
        });
    }

    /** @return array<string, mixed> */
    public function giveBack(string $employeeId, string $id, int $version, string $returnedOn, ?string $note): array
    {
        return DB::transaction(function () use ($employeeId, $id, $version, $returnedOn, $note): array {
            $item = $this->locked($employeeId, $id, $version);
            if ($item->returned_on !== null) {
                throw new ConcurrencyConflict;
            }
            if ($returnedOn < $item->handed_on->format('Y-m-d')) {
                throw ValidationException::withMessages(['returned_on' => __('custody.returned_before_handed')]);
            }
            $item->fill(['returned_on' => $returnedOn, 'return_note' => $note, 'version' => $version + 1])->save();

            return self::row($item);
        });
    }

    /**
     * Takes back a return recorded by mistake.
     *
     * @return array<string, mixed>
     */
    public function undoReturn(string $employeeId, string $id, int $version): array
    {
        return DB::transaction(function () use ($employeeId, $id, $version): array {
            $item = $this->locked($employeeId, $id, $version);
            if ($item->returned_on === null) {
                throw new ConcurrencyConflict;
            }
            $item->fill(['returned_on' => null, 'return_note' => null, 'version' => $version + 1])->save();

            return self::row($item);
        });
    }

    public function remove(string $employeeId, string $id, int $version): void
    {
        DB::transaction(fn () => $this->locked($employeeId, $id, $version)->delete());
    }

    private function assertUsable(string $kind): void
    {
        if (! $this->kinds->usable($kind)) {
            throw ValidationException::withMessages(['kind' => __('custody.kind_stopped')]);
        }
    }

    /** A mobile line needs its number; cash custody, and only it, needs an amount. */
    private static function assertDetails(CustodyItem $item): void
    {
        if ($item->kind === BuiltInCustodyKind::MobileLine->value && ($item->identifier === null || $item->identifier === '')) {
            throw ValidationException::withMessages(['identifier' => __('custody.line_number_required')]);
        }
        $money = $item->kind === BuiltInCustodyKind::Money->value;
        if ($money && $item->amount === null) {
            throw ValidationException::withMessages(['amount' => __('custody.amount_required')]);
        }
        if (! $money && $item->amount !== null) {
            throw ValidationException::withMessages(['amount' => __('custody.amount_not_allowed')]);
        }
    }

    private function locked(string $employeeId, string $id, int $version): CustodyItem
    {
        $item = CustodyItem::where('employee_id', $employeeId)->lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
        if ($item->version !== $version) {
            throw new ConcurrencyConflict;
        }

        return $item;
    }

    /** @return array<string, array{0: string, 1: string|null}> each kind's Arabic and English name by code */
    private static function names(): array
    {
        return CustodyKindRow::get(['code', 'name_ar', 'name_en'])->mapWithKeys(fn (CustodyKindRow $k) => [$k->code => [$k->name_ar, $k->name_en]])->all();
    }

    /**
     * @param  array<string, array{0: string, 1: string|null}>|null  $names  the kinds' names, loaded once for a list
     * @return array<string, mixed>
     */
    public static function row(CustodyItem $i, ?array $names = null): array
    {
        [$ar, $en] = ($names ?? self::names())[$i->kind] ?? [null, null];

        return [
            'id' => $i->id, 'employee_id' => $i->employee_id, 'kind' => $i->kind, 'kind_name_ar' => $ar, 'kind_name_en' => $en,
            'description' => $i->description, 'identifier' => $i->identifier, 'amount' => $i->amount,
            'handed_on' => $i->handed_on->format('Y-m-d'), 'returned_on' => $i->returned_on?->format('Y-m-d'), 'return_note' => $i->return_note,
            'note' => $i->note, 'version' => $i->version,
        ];
    }
}
