<?php

declare(strict_types=1);

namespace App\Modules\Licence\Presentation;

use App\Modules\Licence\Application\ServerLicence;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/** Open to anyone: the sign-in page shows the notice too. */
final class LicenceController
{
    public function show(Request $request, ServerLicence $licence): JsonResponse
    {
        return ApiEnvelope::single($request, Arr::only($licence->status(), ['state', 'server_code', 'locks_at']));
    }
}
