<?php

declare(strict_types=1);

namespace App\Modules\Performance\Presentation;

use App\Modules\Identity\Application\Rbac\AuthorizeAction;
use App\Modules\Identity\Domain\Rbac\Scope;
use App\Modules\Performance\Application\PerformanceCatalog;
use App\Modules\Performance\Application\PerformanceReviews;
use App\Support\Http\ApiEnvelope;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * «تقييم الأداء» (owner, 2026-12-15): HR (`performance.manage.all`) keeps the criteria and cycles, rates anyone and decides the site
 * managers' reviews; the CEO reads (`performance.view.all`); a site manager rates the employees they reach (`performance.rate.own`).
 */
final class PerformanceController
{
    public function __construct(private readonly PerformanceCatalog $catalog, private readonly PerformanceReviews $reviews, private readonly AuthorizeAction $authorize) {}

    public function criteria(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, ['items' => $this->catalog->criteria()]);
    }

    public function addCriterion(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, $this->catalog->addCriterion(self::names($request->validate(self::criterionRules('required')))), 201);
    }

    public function changeCriterion(Request $request, string $criterion): JsonResponse
    {
        $data = $request->validate([...self::criterionRules('sometimes'), 'active' => ['sometimes', 'boolean'], 'version' => ['required', 'integer', 'min:1']]);
        $version = (int) $data['version'];
        unset($data['version']);

        return ApiEnvelope::single($request, $this->catalog->changeCriterion($criterion, $version, self::names($data)));
    }

    public function cycles(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, ['items' => $this->catalog->cycles()]);
    }

    public function openCycle(Request $request): JsonResponse
    {
        $data = $request->validate(['year' => ['required', 'integer', 'between:2026,2100'], 'half' => ['required', 'integer', Rule::in([1, 2])]]);

        return ApiEnvelope::single($request, $this->catalog->openCycle((int) $data['year'], (int) $data['half']), 201);
    }

    public function changeCycle(Request $request, string $cycle): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['open', 'closed'])], 'version' => ['required', 'integer', 'min:1']]);

        return ApiEnvelope::single($request, $this->catalog->setCycleStatus($cycle, (int) $data['version'], $data['status']));
    }

    public function roster(Request $request, string $cycle): JsonResponse
    {
        $all = $this->authorize->decide(self::user($request), 'performance.view')->allows(Scope::All);

        return ApiEnvelope::single($request, $this->reviews->roster($cycle, self::actor($request), $all));
    }

    public function save(Request $request, string $cycle, string $employee): JsonResponse
    {
        $data = $request->validate([
            'scores' => ['required', 'array', 'min:1', 'max:30'],
            'scores.*' => ['required', 'integer', 'between:1,5'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'edit_reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'version' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        $hr = $this->authorize->decide(self::user($request), 'performance.manage')->allows(Scope::All);
        $scores = array_map('intval', $data['scores']);

        return ApiEnvelope::single($request, $this->reviews->save(
            $cycle, $employee, $scores, self::text($data['note'] ?? null), isset($data['version']) ? (int) $data['version'] : null,
            self::text($data['edit_reason'] ?? null), self::actor($request), $hr,
        ));
    }

    public function submit(Request $request, string $review): JsonResponse
    {
        return ApiEnvelope::single($request, $this->reviews->submit($review, self::version($request), self::actor($request)));
    }

    public function approve(Request $request, string $review): JsonResponse
    {
        return ApiEnvelope::single($request, $this->reviews->approve($review, self::version($request), self::actor($request)));
    }

    public function sendBack(Request $request, string $review): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000'], 'version' => ['required', 'integer', 'min:1']]);
        $reason = self::text($data['reason']) ?? throw ValidationException::withMessages(['reason' => __('performance.return_reason')]);

        return ApiEnvelope::single($request, $this->reviews->sendBack($review, (int) $data['version'], $reason));
    }

    private static function version(Request $request): int
    {
        return (int) $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];
    }

    private static function user(Request $request): Authenticatable
    {
        return $request->user() ?? throw new AuthenticationException;
    }

    private static function actor(Request $request): string
    {
        return (string) self::user($request)->getAuthIdentifier();
    }

    private static function text(?string $s): ?string
    {
        $s = $s === null ? null : trim($s);

        return $s === '' ? null : $s;
    }

    /** @return array<string, list<string>> */
    private static function criterionRules(string $need): array
    {
        return ['name_ar' => [$need, 'string', 'max:80'], 'name_en' => ['sometimes', 'nullable', 'string', 'max:80'], 'sort' => ['sometimes', 'integer', 'between:0,999']];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function names(array $data): array
    {
        foreach (['name_ar', 'name_en'] as $k) {
            if (array_key_exists($k, $data) && is_string($data[$k])) {
                $data[$k] = self::text($data[$k]);
            }
        }
        if (array_key_exists('name_ar', $data) && $data['name_ar'] === null) {
            throw ValidationException::withMessages(['name_ar' => __('validation.required', ['attribute' => 'name_ar'])]);
        }

        return $data;
    }
}
