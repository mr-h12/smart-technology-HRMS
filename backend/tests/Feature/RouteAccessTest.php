<?php

namespace Tests\Feature;

use App\Modules\Identity\Infrastructure\Eloquent\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Every API route, whoever adds it: signed in only, and 403 for an account whose role lacks the permission the route names. */
class RouteAccessTest extends TestCase
{
    use RefreshDatabase;

    /** Open to anyone. */
    private const PUBLIC = ['POST api/v1/auth/login', 'GET api/v1/health', 'GET api/v1/licence'];

    /** Any signed-in account, for its own session and notices. A new route here is a decision: it answers every role. */
    private const ANY_ACCOUNT = [
        'POST api/v1/auth/logout', 'GET api/v1/auth/me', 'POST api/v1/auth/view-as/end', 'GET api/v1/notifications', 'GET api/v1/notifications/pending-counts',
        'POST api/v1/notifications/read-all', 'PATCH api/v1/notifications/{notification}/read',
    ];

    public function test_every_route_names_a_permission_or_is_listed_here(): void
    {
        $open = array_keys(array_filter($this->routes(), fn (Route $r) => self::permissions($r) === []));
        sort($open);
        $listed = [...self::PUBLIC, ...self::ANY_ACCOUNT];
        sort($listed);

        $this->assertSame($listed, $open);
    }

    public function test_no_route_answers_without_signing_in(): void
    {
        $wrong = [];
        foreach ($this->routes() as $name => $route) {
            if (! in_array($name, self::PUBLIC, true)) {
                $status = $this->call(...self::request($route))->getStatusCode();
                $status === 401 || $wrong[] = "{$name}: {$status}";
            }
        }

        $this->assertSame([], $wrong);
    }

    #[DataProvider('roles')]
    public function test_a_role_is_refused_every_route_it_holds_no_permission_for(?string $slug): void
    {
        $user = $slug === null ? $this->holderOf() : $this->makeUser($slug);
        $held = Role::findOrFail($user->role_id)->permissions->map(fn ($p) => "{$p->resource}.{$p->action}")->unique()->all();
        $this->actingAs($user, 'api');
        $wrong = [];
        $checked = 0;
        foreach ($this->routes() as $name => $route) {
            $lacks = array_filter(self::permissions($route), fn (string $any) => array_intersect(explode(',', $any), $held) === []);
            if ($lacks !== []) {
                $checked++;
                $status = $this->call(...self::request($route))->getStatusCode();
                $status === 403 || $wrong[] = "{$name}: {$status}";
            }
        }

        $this->assertSame([], $wrong);
        $this->assertGreaterThan(0, $checked);
    }

    /** @return array<string, array{string|null}> */
    public static function roles(): array
    {
        return ['no permission at all' => [null], 'site manager' => ['manager'], 'CEO' => ['ceo'], 'HR' => ['hr']];
    }

    /** @return array<string, Route> "METHOD uri" → route */
    private function routes(): array
    {
        $routes = [];
        foreach (Routes::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/')) {
                $routes["{$route->methods()[0]} {$route->uri()}"] = $route;
            }
        }

        return $routes;
    }

    /** @return list<string> what each `permission:` middleware of the route asks for: one ability, or several comma-separated ones of which any will do */
    private static function permissions(Route $route): array
    {
        $names = array_filter($route->gatherMiddleware(), fn (mixed $m) => is_string($m) && str_starts_with($m, 'permission:'));

        return array_values(array_map(fn (string $m) => substr($m, strlen('permission:')), $names));
    }

    /** @return array{string, string, array<string, mixed>, array<string, mixed>, array<string, mixed>, array<string, string>} */
    private static function request(Route $route): array
    {
        $values = ['year' => '2027', 'type' => 'engineer', 'date' => '2026-12-20', 'action' => 'approve'];   // parameters whose route accepts no id
        $uri = preg_replace_callback('/\{([^}]+)\}/', fn (array $m) => $values[$m[1]] ?? (string) Str::uuid7(), $route->uri());

        return [$route->methods()[0], '/'.$uri, [], [], [], ['HTTP_ACCEPT' => 'application/json']];
    }
}
