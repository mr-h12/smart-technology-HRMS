<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Presentation;

use App\Modules\Notifications\Application\NotificationInbox;
use App\Modules\Notifications\Application\PendingCounts;
use App\Modules\Notifications\Domain\NotificationCategories;
use App\Modules\Notifications\Domain\NotificationTypes;
use App\Support\Http\ApiEnvelope;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Auth only, no permission: every account reads and marks only its own rows. */
final class NotificationController
{
    public function __construct(private readonly NotificationInbox $inbox, private readonly PendingCounts $pending) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'unread' => ['sometimes', 'nullable', 'boolean'],
            'type' => ['sometimes', 'nullable', 'string', Rule::in(NotificationTypes::KNOWN)],
            'tabs' => ['sometimes', 'nullable', 'boolean'],
            'category' => ['sometimes', 'nullable', 'string', Rule::in(NotificationCategories::names())],
        ]);
        $category = $data['category'] ?? null;
        $page = $this->inbox->list(self::reader($request), (int) ($data['per_page'] ?? 20), (bool) ($data['unread'] ?? false), $data['type'] ?? null, (bool) ($data['tabs'] ?? false) || $category !== null, $category);

        return ApiEnvelope::collection($request, $page['data'], $page['pagination'], ['unread_count' => $page['unread_count'], ...(isset($page['counts']) ? ['counts' => $page['counts']] : [])]);
    }

    /** Live counts of the requests waiting on this account's decision; a kind it cannot decide is absent, not 0. */
    public function pending(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, $this->pending->for(self::reader($request)));
    }

    public function readAll(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, ['marked' => $this->inbox->markAllRead(self::reader($request))]);
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        return ApiEnvelope::single($request, $this->inbox->markRead(self::reader($request), $notification));
    }

    private static function reader(Request $request): Authenticatable
    {
        return $request->user() ?? throw new AuthenticationException;
    }
}
