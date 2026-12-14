<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application;

use App\Modules\Employees\Application\EmployeeReach;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Identity\Application\Rbac\AuthorizeAction;
use App\Modules\Identity\Domain\Rbac\Scope;
use App\Modules\Notifications\Domain\NotificationTypes;
use App\Modules\Notifications\Infrastructure\Eloquent\Notification;
use App\Support\Http\Paginates;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The signed-in user's own notifications; another user's id is a 404, never a 403. Only the known types are listed. A row whose data names an employee carries
 * that employee's code and names, read now (the stored data holds ids only, §9), when the reader may view that employee today:
 * employee.view at `all`, or `own` with the employee in reach; else `employee` is null.
 */
final class NotificationInbox
{
    use Paginates;

    public function __construct(private readonly EmployeeRoster $roster, private readonly AuthorizeAction $authorize) {}

    /** Newest arrival first (created_at): `date` is the dedupe key and, for a late alert or a future reminder, not when it arrived.
     *
     * @return array{data: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int, has_next_page: bool, has_previous_page: bool}, unread_count: int} unread_count: all the reader's unread known rows, whatever the filters */
    public function list(Authenticatable $reader, int $perPage, bool $unreadOnly = false, ?string $type = null): array
    {
        $query = $this->mine($reader)->when($unreadOnly, fn ($q) => $q->whereNull('read_at'))->when($type !== null, fn ($q) => $q->where('type', $type));
        $page = $this->page($query->orderByDesc('created_at')->orderByDesc('id'), $perPage);

        return [...$page, 'data' => $this->named($page['data'], $reader), 'unread_count' => $this->mine($reader)->whereNull('read_at')->count()];
    }

    /** @return int how many rows it marked read (the reader's own unread known rows) */
    public function markAllRead(Authenticatable $reader): int
    {
        // row by row, not a bulk update: each change writes its audit entry, as the single mark does
        // ponytail: unbounded, one save + audit row per unread row in a single transaction; fine for hundreds, chunk (chunkById) past a few thousand
        $marked = 0;
        DB::transaction(function () use ($reader, &$marked): void {
            foreach ($this->mine($reader)->whereNull('read_at')->lockForUpdate()->get() as $n) {
                $n->read_at = now();
                $n->save();
                $marked++;
            }
        });

        return $marked;
    }

    /** @return Builder<Notification> */
    private function mine(Authenticatable $reader): Builder
    {
        return Notification::where('user_id', $reader->getAuthIdentifier())->whereIn('type', NotificationTypes::KNOWN);
    }

    /** @return array<string, mixed> the row; a second call keeps the first read_at */
    public function markRead(Authenticatable $reader, string $id): array
    {
        $n = Notification::where('user_id', $reader->getAuthIdentifier())->findOrFail($id);
        if ($n->read_at === null) {
            $n->read_at = now();
            $n->save();
        }

        return $this->named([$this->row($n)], $reader)[0];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>> each row with `employee` ({id, code, name_ar, name_en}, or null)
     */
    private function named(array $rows, Authenticatable $reader): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (array $r) => $r['data']['employee_id'] ?? null, $rows))));
        $view = $this->authorize->decide($reader, 'employee.view');
        if ($ids !== [] && ! $view->allows(Scope::All)) {
            $ids = $view->allows(Scope::Own)
                ? array_values(EmployeeReach::ids((string) $reader->getAuthIdentifier(), now('Africa/Cairo')->toDateString())->whereKey($ids)->pluck('id')->map(fn (mixed $id) => (string) $id)->all())
                : [];
        }
        $names = $this->roster->names($ids);

        return array_map(fn (array $r) => [...$r, 'employee' => $names[$r['data']['employee_id'] ?? ''] ?? null], $rows);
    }

    /** @return array<string, mixed> */
    private function row(Model $m): array
    {
        return array_intersect_key($m->toArray(), array_flip(['id', 'type', 'date', 'ref', 'data', 'read_at']));
    }
}
