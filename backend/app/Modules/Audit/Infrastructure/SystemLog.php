<?php

declare(strict_types=1);

namespace App\Modules\Audit\Infrastructure;

use App\Http\Middleware\AddRequestId;
use App\Http\Middleware\RecordRequest;
use App\Modules\Audit\Domain\LogMasker;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** The one writer of request_log and error_log rows. Never throws: logging must not break the request it logs. */
final class SystemLog
{
    public static function request(Request $request, Response $response): void
    {
        try {
            $status = $response->getStatusCode();
            $requestId = $request->attributes->get(AddRequestId::ATTRIBUTE);
            $startedAt = $request->attributes->get(RecordRequest::STARTED_AT);
            $duration = $request->attributes->get(RecordRequest::DURATION_MS);
            $userAgent = $request->userAgent();
            $query = $request->query->all();
            $route = $request->route();

            $row = [
                'id' => (string) Str::uuid7(),
                // Not masked or cut: it links the row to error_log and the X-Request-Id header.
                'request_id' => is_string($requestId) ? $requestId : (string) Str::uuid(),
                // hasUser(), never $request->user(): the bearer resolver would touch or delete the session.
                'user_id' => Auth::hasUser() ? Auth::id() : null,
                'method' => self::cut($request->getMethod(), 10),
                'path' => self::cut($request->path(), 2048),
                'route' => $route instanceof Route ? self::cut($route->uri(), 255) : null,
                'query' => $query === [] ? null : LogMasker::encode($query),
                'status' => $status,
                'duration_ms' => is_int($duration) ? $duration : 0,   // the column is NOT NULL; 0 = unknown
                'ip_address' => $request->ip(),
                'user_agent' => $userAgent === null ? null : self::cut($userAgent, 512),
                'request_body' => $status >= 400 ? self::requestBody($request) : null,
                'response_body' => $status >= 400 && $status < 500 ? self::responseBody($response) : null,
                'occurred_at' => is_float($startedAt) ? Carbon::createFromTimestamp($startedAt) : now(),
            ];

            // A savepoint inside an open transaction: a failed insert rolls back only itself.
            DB::transaction(fn () => DB::table('request_log')->insert($row));
        } catch (Throwable $e) {
            // Only the class: the message may quote the row. Never to error_log (no loop).
            Log::warning('system_log.request_failed', ['class' => $e::class]);
        }
    }

    /** A reported exception, with no data values: a database error keeps its SQLSTATE, constraint and SQL, never the driver text. */
    public static function error(Throwable $e): void
    {
        try {
            $db = self::databaseError($e);
            $sqlstate = $db === null ? null : self::sqlstate($db);
            $requestId = app()->bound('request') ? app('request')->attributes->get(AddRequestId::ATTRIBUTE) : null;
            $row = [
                'id' => (string) Str::uuid7(),
                'request_id' => is_string($requestId) ? $requestId : null,
                'user_id' => Auth::hasUser() ? Auth::id() : null,
                'class' => self::cut($e::class, 255),
                'message' => self::message($e),
                'file' => self::cut($e->getFile(), 1024),
                'line' => $e->getLine(),
                'trace' => self::trace($e),
                'sqlstate' => $sqlstate,
                'occurred_at' => now(),
            ];

            DB::transaction(fn () => DB::table('error_log')->insert($row));
        } catch (Throwable $failure) {
            // Only the class, as in request(); never back to error_log (no loop).
            Log::warning('system_log.error_failed', ['class' => $failure::class]);
        }
    }

    /**
     * Laravel's own log line for a database error, in place of the default one: the driver text there quotes the refused row
     * (`DETAIL: Failing row contains (…)`), names and national IDs included. False for any other exception: the default line stays.
     */
    public static function databaseErrorLine(Throwable $e): bool
    {
        if (self::databaseError($e) === null) {
            return false;
        }
        $requestId = app()->bound('request') ? app('request')->attributes->get(AddRequestId::ATTRIBUTE) : null;
        Log::error('database_error', [
            'class' => $e::class, 'message' => self::message($e), 'at' => $e->getFile().':'.$e->getLine(),
            'request_id' => is_string($requestId) ? $requestId : null, 'trace' => self::trace($e),
        ]);

        return true;
    }

    /** What a log may say about an exception: masked, and for a database error its SQLSTATE, constraint and SQL, never the driver text. */
    public static function message(Throwable $e): string
    {
        $db = self::databaseError($e);
        if ($db === null) {
            return LogMasker::text($e->getMessage());
        }
        // Line 1 only: the DETAIL line quotes the failing row, whose values may contain `constraint "…"`.
        $firstLine = explode("\n", (string) (($db->errorInfo ?? [])[2] ?? ''), 2)[0];
        $constraint = preg_match('/constraint "([^"]+)"/', $firstLine, $m) === 1 ? ", constraint {$m[1]}" : '';
        $sql = $db instanceof QueryException ? "\n".$db->getSql() : '';

        return LogMasker::text('SQLSTATE '.(self::sqlstate($db) ?? 'unknown').$constraint.$sql);
    }

    /** The database error in the exception's chain, null when there is none. */
    private static function databaseError(Throwable $e): ?PDOException
    {
        for ($link = $e; $link !== null; $link = $link->getPrevious()) {
            if ($link instanceof PDOException) {   // a QueryException is one
                return $link;
            }
        }

        return null;
    }

    private static function sqlstate(PDOException $db): ?string
    {
        $state = ($db->errorInfo ?? [])[0] ?? null;
        $code = (string) $db->getCode();

        return is_string($state) ? $state : (strlen($code) === 5 ? $code : null);
    }

    /** Frames as "#i file(line): class->function()", never their arguments. */
    private static function trace(Throwable $e): string
    {
        $lines = [];
        foreach ($e->getTrace() as $i => $frame) {
            $where = isset($frame['file']) ? $frame['file'].'('.($frame['line'] ?? '?').')' : '[internal function]';
            $lines[] = "#{$i} {$where}: ".($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'].'()';
        }

        return LogMasker::text(implode("\n", $lines));
    }

    private static function cut(string $text, int $length): string
    {
        return mb_substr(LogMasker::text($text), 0, $length);
    }

    private static function requestBody(Request $request): ?string
    {
        // The body alone: input() merges the query in. Not getInputSource(): for a GET it is the query.
        $body = ($request->isJson() ? $request->json()->all() : $request->request->all()) + self::files($request->allFiles());

        return $body === [] ? null : LogMasker::encode($body);
    }

    /**
     * Uploaded files keep only their name and size.
     *
     * @param  array<mixed>  $files
     * @return array<mixed>
     */
    private static function files(array $files): array
    {
        return array_map(fn (mixed $f) => match (true) {
            $f instanceof UploadedFile => ['name' => LogMasker::text($f->getClientOriginalName()), 'size' => $f->getSize()],
            is_array($f) => self::files($f),
            default => null,
        }, $files);
    }

    private static function responseBody(Response $response): ?string
    {
        $content = $response->getContent();
        $decoded = is_string($content) ? json_decode($content, true) : null;

        return is_array($decoded) ? LogMasker::encode($decoded) : null;
    }
}
