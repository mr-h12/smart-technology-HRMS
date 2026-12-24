<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * PostgreSQL reads an upper-case UUID as the same record, but PHP code that keys rows by id does not: the id would reach the record
 * past the checks made on its rows. So every value that is exactly a UUID (route, query and body, at any depth) reads in lower case,
 * as the database writes it. Text that only contains one, and passwords, are not touched.
 */
final class LowercaseUuids
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        if ($route instanceof Route) {
            foreach (self::walk($route->parameters()) as $name => $value) {
                $route->setParameter((string) $name, $value);
            }
        }
        $request->query->replace(self::walk($request->query->all()));
        $body = $request->isJson() ? $request->json() : $request->request;
        $body->replace(self::walk($body->all()));

        return $next($request);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function walk(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::walk($value);
            } elseif (is_string($value) && preg_match(self::UUID, $value) === 1 && ! str_contains(strtolower((string) $key), 'password')) {
                $data[$key] = strtolower($value);
            }
        }

        return $data;
    }
}
