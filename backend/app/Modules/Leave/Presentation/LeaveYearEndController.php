<?php

declare(strict_types=1);

namespace App\Modules\Leave\Presentation;

use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Leave\Application\LeaveYearEnds;
use App\Modules\Leave\Domain\YearEndChoice;
use App\Support\Http\ApiEnvelope;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** «رصيد آخر السنة»: HR's year-end choices (leave_year_end.manage) and the CEO's cash-out decisions (leave_year_end.approve). */
final class LeaveYearEndController
{
    private const YEAR = ['required', 'integer', 'between:2000,2100'];

    public function __construct(private readonly LeaveYearEnds $yearEnds) {}

    public function status(Request $request, string $year): JsonResponse
    {
        return ApiEnvelope::single($request, $this->yearEnds->status(self::year($year)));
    }

    public function employees(Request $request, string $year): JsonResponse
    {
        $v = $request->validate([
            'type' => ['sometimes', Rule::enum(EmployeeType::class)->only(EmployeeType::monthly())],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'pending' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $list = $this->yearEnds->list(self::year($year), $v['type'] ?? null, $v['q'] ?? null, (bool) ($v['pending'] ?? false), (int) ($v['per_page'] ?? 20), (int) ($v['page'] ?? 1));

        return ApiEnvelope::collection($request, $list['data'], $list['pagination']);
    }

    public function decide(Request $request, string $year): JsonResponse
    {
        $v = $request->validate([
            'decisions' => ['required', 'array', 'min:1', 'max:100'],
            'decisions.*.employee_id' => ['required', 'uuid', 'distinct'],
            'decisions.*.choice' => ['required', Rule::enum(YearEndChoice::class)],
            'decisions.*.version' => ['present', 'nullable', 'integer', 'min:1'],
            // the days to carry or pay out; none = the whole remaining balance (owner, 2026-12-14)
            'decisions.*.days' => ['sometimes', 'nullable', 'integer', 'between:1,366', 'prohibited_if:decisions.*.choice,none'],
        ]);
        $items = array_map(fn (array $d) => [
            'employee_id' => (string) $d['employee_id'], 'choice' => (string) $d['choice'],
            'days' => isset($d['days']) ? (int) $d['days'] : null, 'version' => isset($d['version']) ? (int) $d['version'] : null,
        ], $v['decisions']);

        return ApiEnvelope::single($request, ['decisions' => $this->yearEnds->decide(self::year($year), array_values($items), self::user($request))]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);

        return ApiEnvelope::single($request, $this->yearEnds->approve($id, (int) $v['version'], self::user($request)));
    }

    public function refuse(Request $request, string $id): JsonResponse
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']]);

        return ApiEnvelope::single($request, $this->yearEnds->refuse($id, (int) $v['version'], (string) $v['reason'], self::user($request)));
    }

    public function close(Request $request, string $year): JsonResponse
    {
        $v = $request->validate(['version' => ['present', 'nullable', 'integer', 'min:1']]);

        return ApiEnvelope::single($request, $this->yearEnds->close(self::year($year), isset($v['version']) ? (int) $v['version'] : null, self::user($request)));
    }

    public function reopen(Request $request, string $year): JsonResponse
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']]);

        return ApiEnvelope::single($request, $this->yearEnds->reopen(self::year($year), (int) $v['version'], (string) $v['reason'], self::user($request)));
    }

    private static function year(string $year): int
    {
        Validator::make(['year' => $year], ['year' => self::YEAR])->validate();

        return (int) $year;
    }

    private static function user(Request $request): Authenticatable
    {
        return $request->user() ?? throw new AuthenticationException;
    }
}
