<?php

namespace Tests\Feature;

use App\Modules\Licence\Infrastructure\ServerIdentity;
use App\Modules\Licence\Presentation\EnsureLicensed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\SignsLicences;
use Tests\TestCase;

/** The server version's licence (owner, 2026-12-24): 14 days with a notice on a server that has none, then nobody gets in. */
class ServerLicenceTest extends TestCase
{
    use RefreshDatabase;
    use SignsLicences;

    private const START = '2027-01-03 08:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::START);
        config(['licence.required' => true, 'licence.public_key' => $this->publicKey(), 'licence.text' => '', 'licence.machine_id_file' => '/nonexistent']);
    }

    private function code(): string
    {
        return app(ServerIdentity::class)->code();
    }

    public function test_a_copy_that_is_not_a_server_asks_for_no_licence(): void
    {
        config(['licence.required' => false]);
        $this->travel(400)->days();
        $this->signIn('hr');

        $this->getJson('/api/v1/employees')->assertOk();
        $this->getJson('/api/v1/licence')->assertOk()->assertJsonPath('data', ['state' => 'not_required', 'server_code' => null, 'locks_at' => null]);
        $this->assertDatabaseCount('licence_gaps', 0);
    }

    public function test_no_server_is_asked_before_the_vendor_has_a_key(): void
    {
        config(['licence.public_key' => null]);

        $this->getJson('/api/v1/licence')->assertJsonPath('data.state', 'not_required');
    }

    public function test_a_server_without_a_licence_works_for_14_days_and_says_so(): void
    {
        $this->getJson('/api/v1/licence')->assertOk()
            ->assertJsonPath('data.state', 'grace')
            ->assertJsonPath('data.server_code', $this->code())
            ->assertJsonPath('data.locks_at', '2027-01-17T08:00:00+00:00');
        $this->assertMatchesRegularExpression('/^([0-9A-F]{4}-){3}[0-9A-F]{4}$/', $this->code());

        $this->travelTo('2027-01-17 07:59:59');
        $this->signIn('hr');
        $this->getJson('/api/v1/employees')->assertOk();

        $this->assertDatabaseCount('licence_gaps', 1);
        $this->assertDatabaseHas('audit_log', ['entity_type' => 'licence_gaps', 'event' => 'CREATED', 'user_id' => null]);
    }

    public function test_after_14_days_nobody_gets_in_and_nothing_is_lost(): void
    {
        $user = $this->makeUser('hr');
        $this->getJson('/api/v1/licence')->assertJsonPath('data.state', 'grace');
        $this->travelTo('2027-01-17 08:00:00');

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'secret123'], ['Accept-Language' => 'ar'])
            ->assertStatus(423)->assertJsonPath('error.code', 'licence_required')
            ->assertJsonPath('error.message', 'توقف العمل على النظام: هذه النسخة غير مرخصة على هذا الخادم. كل البيانات محفوظة كما هي.');
        $this->actingAs($user, 'api');
        $this->getJson('/api/v1/employees', ['Accept-Language' => 'en'])->assertStatus(423)
            ->assertJsonPath('error.message', 'The system has stopped: this copy is not licensed on this server. All data is kept as it is.');
        $this->getJson('/api/v1/health')->assertOk();
        $this->getJson('/api/v1/licence')->assertOk()->assertJsonPath('data.state', 'locked')->assertJsonPath('data.server_code', $this->code());
        $this->assertDatabaseHas('users', ['id' => $user->id, 'is_active' => true]);
    }

    public function test_every_call_but_the_health_and_the_licence_can_be_refused(): void
    {
        $this->getJson('/api/v1/health')->assertOk(); // the first request hands the router its middleware groups
        $open = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/') && ! in_array(EnsureLicensed::class, Route::gatherRouteMiddleware($route), true)) {
                $open[] = $route->uri();
            }
        }

        $this->assertSame(['api/v1/health', 'api/v1/licence'], $open);
    }

    public function test_the_licence_of_this_server_opens_it_at_once(): void
    {
        $this->signIn('hr');
        $this->getJson('/api/v1/employees')->assertOk();
        $this->travel(30)->days();
        $this->getJson('/api/v1/employees')->assertStatus(423);

        config(['licence.text' => $this->licence($this->code())]);

        $this->getJson('/api/v1/employees')->assertOk();
        $this->getJson('/api/v1/licence')->assertJsonPath('data', ['state' => 'valid', 'server_code' => $this->code(), 'locks_at' => null]);
        $this->assertSame(1, DB::table('licence_gaps')->whereNotNull('deleted_at')->count());
        $this->assertDatabaseHas('audit_log', ['entity_type' => 'licence_gaps', 'event' => 'DELETED']);
    }

    /** The settings file may be put back from an old copy, a year after the installation: that must not lock the company out the same minute. */
    public function test_a_licence_lost_later_gets_14_new_days(): void
    {
        $this->getJson('/api/v1/licence')->assertJsonPath('data.state', 'grace');
        config(['licence.text' => $this->licence($this->code())]);
        $this->getJson('/api/v1/licence')->assertJsonPath('data.state', 'valid');

        $this->travelTo('2028-02-01 08:00:00');
        config(['licence.text' => '']);

        $this->getJson('/api/v1/licence')->assertJsonPath('data.state', 'grace')->assertJsonPath('data.locks_at', '2028-02-15T08:00:00+00:00');
    }

    public function test_a_licence_for_another_server_or_from_another_key_is_no_licence(): void
    {
        foreach ([$this->licence('0000-0000-0000-0000'), $this->licence($this->code(), key: 'x'), substr($this->licence($this->code()), 0, -4), 'anything'] as $text) {
            config(['licence.text' => $text]);
            $this->getJson('/api/v1/licence')->assertJsonPath('data.state', 'grace');
        }
        $this->assertDatabaseCount('licence_gaps', 1);
    }

    public function test_a_copy_on_another_machine_needs_its_own_licence(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'machine');
        config(['licence.machine_id_file' => $file]);
        file_put_contents($file, "11111111111111111111111111111111\n");
        $first = $this->code();
        config(['licence.text' => $this->licence($first)]);
        $this->getJson('/api/v1/licence')->assertJsonPath('data.state', 'valid');

        file_put_contents($file, "22222222222222222222222222222222\n");
        $this->travel(6)->minutes(); // past the cached answer

        $this->assertNotSame($first, $this->code());
        $this->getJson('/api/v1/licence')->assertJsonPath('data.state', 'grace');
        $this->assertStringNotContainsStringIgnoringCase('1111', $first.$this->code());
        unlink($file);
    }

    public function test_the_command_shows_the_code_and_tries_a_licence_before_it_is_installed(): void
    {
        $code = $this->code();
        $this->artisan('licence:check')->expectsOutput("Server code: {$code}")
            ->expectsOutput('Licence: NONE for this server. Everyone is locked out on 2027-01-17 10:00 (Cairo).')->assertSuccessful();

        $this->artisan('licence:check', ['text' => 'nonsense'])->expectsOutputToContain('not a licence from the vendor')->assertFailed();
        $this->artisan('licence:check', ['text' => $this->licence('0000-0000-0000-0000')])->expectsOutputToContain("is for the server 0000-0000-0000-0000, and this server is {$code}")->assertFailed();
        $this->artisan('licence:check', ['text' => $this->licence($code)])->expectsOutput('This licence is for this server.')->assertSuccessful();

        config(['licence.text' => $this->licence($code)]);
        $this->artisan('licence:check')->expectsOutput('Licence: valid, for Smart Technology')->assertSuccessful();
        config(['licence.required' => false]);
        $this->artisan('licence:check')->expectsOutput('Licence: this copy asks for none.')->assertSuccessful();
        $this->artisan('licence:check', ['text' => $this->licence($code)])->expectsOutput('Refused: this copy asks for no licence.')->assertFailed();
    }
}
