<?php

namespace Tests\Feature;

use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** How far before its start an arrival still belongs to a night shift: an HR setting seeded at 240 (owner, 2026-12-06, client question 28). */
class NightShiftSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_migration_seeds_240_and_the_cached_map_carries_it(): void
    {
        BusinessRules::forgetCache();
        app(BusinessRules::class)->all();   // warm the forever cache first

        $this->assertSame('240', app(BusinessRules::class)->all()['night_shift_window_minutes']);
        $this->assertSame('240', DB::table('settings')->where('key', 'night_shift_window_minutes')->value('value'));
    }

    public function test_put_accepts_the_edges_and_arabic_digits(): void
    {
        $this->signIn('hr');

        foreach (['0', '240', '699', '700', '719', '720'] as $ok) {
            $this->putJson('/api/v1/settings', ['night_shift_window_minutes' => $ok])->assertOk()->assertJsonPath('data.night_shift_window_minutes', $ok);
        }
        $this->putJson('/api/v1/settings', ['night_shift_window_minutes' => '٣٠٠'])->assertOk()->assertJsonPath('data.night_shift_window_minutes', '300');
    }

    public function test_put_refuses_out_of_range_text_and_blank_and_writes_nothing(): void
    {
        $this->signIn('hr');

        foreach (['-1', '721', '1000', '1.5', 'abc', ''] as $bad) {
            $this->putJson('/api/v1/settings', ['night_shift_window_minutes' => $bad])->assertUnprocessable();
        }
        $this->assertSame('240', DB::table('settings')->where('key', 'night_shift_window_minutes')->value('value'));
    }

    public function test_site_manager_403_hr_200(): void
    {
        $this->signIn('manager');
        $this->putJson('/api/v1/settings', ['night_shift_window_minutes' => '300'])->assertForbidden();
        $this->signIn('hr');
        $this->putJson('/api/v1/settings', ['night_shift_window_minutes' => '300'])->assertOk();
    }
}
