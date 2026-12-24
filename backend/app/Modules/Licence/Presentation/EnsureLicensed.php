<?php

declare(strict_types=1);

namespace App\Modules\Licence\Presentation;

use App\Modules\Licence\Application\ServerLicence;
use App\Support\Http\ApiEnvelope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Refuses every API call, the sign-in included, on a server whose grace days without a licence are over. Runs before the session is read. */
final class EnsureLicensed
{
    public function __construct(private readonly ServerLicence $licence) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        return $this->licence->status()['state'] === 'locked'
            ? ApiEnvelope::error($request, 423, 'licence_required', __('errors.licence_required'))
            : $next($request);
    }
}
