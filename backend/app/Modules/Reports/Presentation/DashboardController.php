<?php

declare(strict_types=1);

namespace App\Modules\Reports\Presentation;

use App\Modules\Reports\Application\CeoDashboard;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** «لوحة المدير العام» (`dashboard.view`): a calendar month up to the current one, optionally for one work site. */
final class DashboardController
{
    public function __construct(private readonly CeoDashboard $dashboard) {}

    public function show(Request $request): JsonResponse
    {
        $q = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'site_id' => ['nullable', 'uuid', Rule::exists('sites', 'id')->where('kind', 'work')],
        ]);
        $current = now('Africa/Cairo')->format('Y-m');
        $month = $q['month'] ?? $current;
        if ($month > $current) {
            throw ValidationException::withMessages(['month' => __('reports.dashboard.future_month')]);
        }

        return ApiEnvelope::single($request, $this->dashboard->show($month, $q['site_id'] ?? null));
    }
}
