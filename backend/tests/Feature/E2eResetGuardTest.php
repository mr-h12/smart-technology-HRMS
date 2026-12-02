<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** `e2e:reset` wipes and reseeds its database, so it must refuse any database whose name does not end in _e2e (frontend/e2e/README.md). */
class E2eResetGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_refuses_a_database_not_named_e2e_and_leaves_it_as_it_is(): void
    {
        $this->makeUser('hr');
        $users = DB::table('users')->count();

        $this->artisan('e2e:reset')->expectsOutputToContain('Refused')->assertExitCode(1);
        $this->assertSame($users, DB::table('users')->count());
    }
}
