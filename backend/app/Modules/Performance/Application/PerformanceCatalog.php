<?php

declare(strict_types=1);

namespace App\Modules\Performance\Application;

use App\Modules\Performance\Infrastructure\Eloquent\PerformanceCriterion;
use App\Modules\Performance\Infrastructure\Eloquent\PerformanceCycle;
use App\Modules\Performance\Infrastructure\Eloquent\PerformanceReview;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * HR's criteria and half-year cycles (owner, 2026-12-15). A criterion is deactivated, never deleted; a closed cycle refuses every
 * review write until HR reopens it.
 */
final class PerformanceCatalog
{
    /** @return list<array<string, mixed>> active first, by sort */
    public function criteria(): array
    {
        return array_values(PerformanceCriterion::query()->orderByDesc('active')->orderBy('sort')->orderBy('id')->get()
            ->map(fn (PerformanceCriterion $c) => self::criterion($c))->all());
    }

    /**
     * @param  array<string, mixed>  $data  name_ar, name_en, sort
     * @return array<string, mixed>
     */
    public function addCriterion(array $data): array
    {
        $sort = $data['sort'] ?? ((int) PerformanceCriterion::max('sort')) + 1;

        return self::criterion(PerformanceCriterion::create([...$data, 'sort' => $sort, 'active' => true, 'version' => 1]));
    }

    /**
     * @param  array<string, mixed>  $data  a subset of name_ar, name_en, sort, active
     * @return array<string, mixed>
     */
    public function changeCriterion(string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($id, $version, $data): array {
            /** @var PerformanceCriterion $c */
            $c = self::locked(PerformanceCriterion::class, $id, $version);
            $c->fill([...$data, 'version' => $version + 1])->save();

            return self::criterion($c);
        });
    }

    /** @return list<array<string, mixed>> newest first, each with its reviews counted by status */
    public function cycles(): array
    {
        $counts = PerformanceReview::query()->groupBy('cycle_id')
            ->selectRaw("cycle_id, count(*) filter (where status = 'approved') as approved, count(*) filter (where status = 'submitted') as submitted")
            ->get()->keyBy('cycle_id');

        return array_values(PerformanceCycle::query()->orderByDesc('year')->orderByDesc('half')->get()
            ->map(fn (PerformanceCycle $c) => self::cycle($c, $counts->get($c->getKey())))->all());
    }

    /** @return array<string, mixed> */
    public function openCycle(int $year, int $half): array
    {
        return DB::transaction(function () use ($year, $half): array {
            if (PerformanceCycle::where(['year' => $year, 'half' => $half])->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['half' => __('performance.cycle_exists')]);
            }

            return self::cycle(PerformanceCycle::create(['year' => $year, 'half' => $half, 'status' => 'open', 'version' => 1]), null);
        });
    }

    /** @return array<string, mixed> */
    public function setCycleStatus(string $id, int $version, string $status): array
    {
        return DB::transaction(function () use ($id, $version, $status): array {
            /** @var PerformanceCycle $c */
            $c = self::locked(PerformanceCycle::class, $id, $version);
            $c->fill(['status' => $status, 'version' => $version + 1])->save();

            return self::cycle($c, null);
        });
    }

    /** @return array{string, string} [start, end] of a cycle, Y-m-d */
    public static function dates(PerformanceCycle $c): array
    {
        return $c->half === 1 ? ["{$c->year}-01-01", "{$c->year}-06-30"] : ["{$c->year}-07-01", "{$c->year}-12-31"];
    }

    /** The date that decides who is rated and whom a site manager reaches: the cycle's end, or today in Cairo while it runs. */
    public static function referenceDate(PerformanceCycle $c): string
    {
        return min(self::dates($c)[1], now('Africa/Cairo')->toDateString());
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private static function locked(string $class, string $id, int $version): Model
    {
        $m = $class::query()->lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
        if ($m->getAttribute('version') !== $version) {
            throw new ConcurrencyConflict;
        }

        return $m;
    }

    /** @return array<string, mixed> */
    private static function criterion(PerformanceCriterion $c): array
    {
        return ['id' => $c->id, 'name_ar' => $c->name_ar, 'name_en' => $c->name_en, 'sort' => $c->sort, 'active' => $c->active, 'version' => $c->version];
    }

    /** @return array<string, mixed> */
    private static function cycle(PerformanceCycle $c, ?Model $counts): array
    {
        [$start, $end] = self::dates($c);

        return [
            'id' => $c->id, 'year' => $c->year, 'half' => $c->half, 'start' => $start, 'end' => $end, 'status' => $c->status,
            'approved' => (int) ($counts?->getAttribute('approved') ?? 0), 'submitted' => (int) ($counts?->getAttribute('submitted') ?? 0), 'version' => $c->version,
        ];
    }
}
