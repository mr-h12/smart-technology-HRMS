<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Success and error response shapes; every response carries meta.request_id. */
final class ApiEnvelope
{
    /** Mirrors App\Http\Middleware\AddRequestId::ATTRIBUTE (kept as a string so modules need not import it). */
    public const REQUEST_ATTRIBUTE = 'request_id';

    /**
     * @param  array<mixed>  $data
     * @param  array<string, mixed>  $meta  merged under request_id, never over it
     */
    public static function single(Request $request, array $data, int $status = 200, array $meta = []): JsonResponse
    {
        return new JsonResponse(
            ['data' => $data, 'meta' => [...$meta, 'request_id' => self::requestId($request)]],
            $status,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $data
     * @param  array{page: int, per_page: int, total: int, total_pages: int, has_next_page: bool, has_previous_page: bool}  $pagination
     * @param  array<string, mixed>  $meta  more meta keys beside pagination (e.g. the inbox's unread_count)
     */
    public static function collection(Request $request, array $data, array $pagination, array $meta = []): JsonResponse
    {
        return new JsonResponse([
            'data' => $data,
            'meta' => [...$meta, 'pagination' => $pagination, 'request_id' => self::requestId($request)],
        ]);
    }

    /**
     * @param  list<array{field?: string, code: string, message: string}>  $details
     * @param  array<string, mixed>  $extra  more keys of the error object (e.g. leave_days_blocked's `dates`)
     */
    public static function error(Request $request, int $status, string $code, string $message, array $details = [], array $extra = []): JsonResponse
    {
        $error = [...$extra, 'code' => $code, 'message' => $message];

        if ($details !== []) {
            $error['details'] = $details;
        }

        return new JsonResponse(
            ['error' => $error, 'meta' => ['request_id' => self::requestId($request)]],
            $status,
        );
    }

    private static function requestId(Request $request): ?string
    {
        $id = $request->attributes->get(self::REQUEST_ATTRIBUTE);

        return is_string($id) ? $id : null;
    }
}
