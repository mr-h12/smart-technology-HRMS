<?php

declare(strict_types=1);

namespace App\Modules\Custody\Application;

use App\Modules\Custody\Domain\BuiltInCustodyKind;
use App\Modules\Custody\Domain\CustodyStatus;
use App\Modules\Custody\Infrastructure\Eloquent\CustodyItem;
use App\Modules\Custody\Infrastructure\Eloquent\CustodyKindRow;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The custody register (عهدة, Release 3 item 5): HR records each item handed to an employee and the day it was closed. An open item
 * (held, or in repair) keeps the clearance (إخلاء طرف) from being issued. An item closes as returned, lost or retired (assets, design
 * 2026-12-16), after the employee left too; a wrong entry is removed (soft-deleted, the audit log keeps it).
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
     * Every item across employees, archived ones too, for «العهد» (design 2026-12-16-assets): open ones first, then the newest.
     *
     * @param  array{kind?: string|null, status?: string|null, q?: string|null, page?: int|null, per_page?: int|null}  $filters
     * @return array{rows: list<array<string, mixed>>, page: LengthAwarePaginator<int, CustodyItem>, counts: array<string, int>}
     */
    public function all(array $filters): array
    {
        $query = CustodyItem::query()->join('employees', 'employees.id', '=', 'custody_items.employee_id')
            ->when($filters['kind'] ?? null, fn ($q, string $kind) => $q->where('custody_items.kind', $kind))
            ->when($filters['q'] ?? null, function ($q, string $text): void {
                $like = '%'.addcslashes($text, '%_\\').'%';
                $q->where(fn ($w) => $w->where('custody_items.description', 'ilike', $like)->orWhere('custody_items.identifier', 'ilike', $like)
                    ->orWhere('employees.name_ar', 'ilike', $like)->orWhere('employees.name_en', 'ilike', $like)
                    ->orWhereRaw('employees.code::text = ?', [$text]));
            });
        $counts = array_fill_keys(array_map(fn (CustodyStatus $s) => $s->value, CustodyStatus::cases()), 0);
        foreach ((clone $query)->selectRaw('custody_items.status as status, count(*) as n')->groupBy('custody_items.status')->pluck('n', 'status') as $status => $n) {
            $counts[(string) $status] = (int) $n;
        }
        $page = $query->when($filters['status'] ?? null, fn ($q, string $status) => $q->where('custody_items.status', $status))
            ->select('custody_items.*', 'employees.code as employee_code', 'employees.name_ar as employee_name_ar', 'employees.name_en as employee_name_en')
            ->orderByRaw('custody_items.returned_on is not null')->orderByDesc('custody_items.handed_on')->orderByDesc('custody_items.id')
            ->paginate((int) ($filters['per_page'] ?? 25), page: (int) ($filters['page'] ?? 1));
        $names = self::names();
        $rows = array_values(array_map(fn (CustodyItem $i) => [...self::row($i, $names), 'employee' => [
            'id' => $i->employee_id, 'code' => $i->getAttribute('employee_code'), 'name_ar' => $i->getAttribute('employee_name_ar'), 'name_en' => $i->getAttribute('employee_name_en'),
        ]], $page->items()));

        return ['rows' => $rows, 'page' => $page, 'counts' => $counts];
    }

    /**
     * @param  array{kind: string, description: string, identifier?: string|null, handed_on: string, note?: string|null}  $data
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
                'handed_on' => $data['handed_on'], 'note' => $data['note'] ?? null, 'status' => CustodyStatus::Held->value, 'version' => 1,
            ]);
            self::assertDetails($item);
            $item->save();

            return self::row($item->refresh());
        });
    }

    /**
     * Corrects an item's details; a returned item keeps its return.
     *
     * @param  array{kind?: string, description?: string, identifier?: string|null, handed_on?: string, note?: string|null}  $data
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
            self::assertDetails($item);
            $item->version = $version + 1;
            $item->save();

            return self::row($item->refresh());
        });
    }

    /**
     * Closes an open item: returned, lost or retired, on a date. A lost or retired item needs HR's note (owner 2026-12-16).
     *
     * @return array<string, mixed>
     */
    public function close(string $employeeId, string $id, int $version, CustodyStatus $status, string $closedOn, ?string $note): array
    {
        if ($status->open()) {
            throw ValidationException::withMessages(['status' => __('validation.in', ['attribute' => 'status'])]);
        }
        if ($status->needsNote() && ($note === null || trim($note) === '')) {
            throw ValidationException::withMessages(['return_note' => __('custody.note_required')]);
        }

        return DB::transaction(function () use ($employeeId, $id, $version, $status, $closedOn, $note): array {
            $item = $this->locked($employeeId, $id, $version);
            if ($item->returned_on !== null) {
                throw new ConcurrencyConflict;
            }
            if ($closedOn < $item->handed_on->format('Y-m-d')) {
                throw ValidationException::withMessages(['returned_on' => __('custody.returned_before_handed')]);
            }
            $item->fill(['status' => $status->value, 'returned_on' => $closedOn, 'return_note' => $note, 'version' => $version + 1])->save();

            return self::row($item);
        });
    }

    /**
     * Sends an open item to repair, or takes it back from repair; it stays on the employee either way.
     *
     * @return array<string, mixed>
     */
    public function repair(string $employeeId, string $id, int $version, bool $inRepair): array
    {
        return DB::transaction(function () use ($employeeId, $id, $version, $inRepair): array {
            $item = $this->locked($employeeId, $id, $version);
            $from = $inRepair ? CustodyStatus::Held : CustodyStatus::InRepair;
            if ($item->status !== $from->value) {
                throw new ConcurrencyConflict;
            }
            $item->fill(['status' => ($inRepair ? CustodyStatus::InRepair : CustodyStatus::Held)->value, 'version' => $version + 1])->save();

            return self::row($item);
        });
    }

    /**
     * Reopens an item closed by mistake, as held.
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
            $item->fill(['status' => CustodyStatus::Held->value, 'returned_on' => null, 'return_note' => null, 'version' => $version + 1])->save();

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

    /** A mobile line needs its number. */
    private static function assertDetails(CustodyItem $item): void
    {
        if ($item->kind === BuiltInCustodyKind::MobileLine->value && ($item->identifier === null || $item->identifier === '')) {
            throw ValidationException::withMessages(['identifier' => __('custody.line_number_required')]);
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
            'description' => $i->description, 'identifier' => $i->identifier,
            'handed_on' => $i->handed_on->format('Y-m-d'), 'status' => $i->status, 'returned_on' => $i->returned_on?->format('Y-m-d'), 'return_note' => $i->return_note,
            'note' => $i->note, 'version' => $i->version,
        ];
    }
}
