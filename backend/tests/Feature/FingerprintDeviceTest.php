<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\FingerprintDevices;
use App\Modules\Attendance\Application\PullFingerprints;
use App\Modules\Attendance\Domain\Contracts\PunchSourceInterface;
use App\Modules\Attendance\Domain\Punch;
use App\Modules\Attendance\Infrastructure\Eloquent\FingerprintDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The fingerprint device link (device link spec, 2026-11-29) with a fake device. Names are fake placeholders. */
class FingerprintDeviceTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private FakeDevice $device;

    private string $sara;

    private string $hadi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-10-05 12:00');
        $this->leaveTypes();
        $this->device = new FakeDevice;
        $this->app->instance(PunchSourceInterface::class, $this->device);
        $this->sara = $this->employee('office', '2026-01-01', ['fingerprint_name' => 'Sara Nabil']);
        $this->hadi = $this->employee('office', '2026-01-01', ['fingerprint_name' => 'HadiSalem']);
        FingerprintDevice::query()->update(['enabled' => true, 'host' => '192.0.2.10']);
    }

    public function test_a_pull_stores_punches_writes_new_days_and_a_repeat_adds_nothing(): void
    {
        $this->device->punches = [$this->p(7, 'SaraNabil', '2026-10-04', '08:55:10'), $this->p(7, 'SaraNabil', '2026-10-04', '17:02:00'), $this->p(9, 'Guest01', '2026-10-04', '09:00:00')];

        $this->assertSame(['stored' => 3, 'written' => 1, 'refreshed' => 0, 'waiting' => 0, 'unmatched' => 1], $this->pull());
        $this->assertSame(['fingerprint', '08:55:00', '17:02:00'], $this->day($this->sara, '2026-10-04'));
        $this->assertSame(['stored' => 0, 'written' => 0, 'refreshed' => 0, 'waiting' => 0, 'unmatched' => 0], $this->pull());
        $this->assertSame(3, DB::table('fingerprint_punches')->count());
    }

    public function test_a_later_punch_refreshes_the_day_it_wrote(): void
    {
        $this->device->punches = [$this->p(7, 'SaraNabil', '2026-10-04', '08:55:00')];
        $this->pull();
        $this->assertSame(['fingerprint', '08:55:00', null], $this->day($this->sara, '2026-10-04'));

        $this->device->punches[] = $this->p(7, 'SaraNabil', '2026-10-04', '17:10:00');
        $this->assertSame(1, $this->pull()['refreshed']);
        $this->assertSame(['fingerprint', '08:55:00', '17:10:00'], $this->day($this->sara, '2026-10-04'));
    }

    public function test_a_day_hr_typed_waits_hr_is_told_once_and_can_replace_or_keep_it(): void
    {
        $this->signIn('hr');
        $this->putDay($this->sara, '2026-10-04', ['version' => null, 'site_id' => null, 'in_time' => '09:00', 'out_time' => '17:00'])->assertOk();
        $this->putDay($this->hadi, '2026-10-04', ['version' => null, 'site_id' => null, 'in_time' => '09:00', 'out_time' => '17:00'])->assertOk();
        $this->device->punches = [
            $this->p(7, 'SaraNabil', '2026-10-04', '09:20:00'), $this->p(7, 'SaraNabil', '2026-10-04', '17:10:00'),
            $this->p(11, 'HadiSalem', '2026-10-04', '08:50:00'), $this->p(11, 'HadiSalem', '2026-10-04', '17:05:00'),
        ];

        $this->assertSame(2, $this->pull()['waiting']);
        $this->assertSame(['entered', '09:00:00', '17:00:00'], $this->day($this->sara, '2026-10-04'), 'never written without HR');
        $notices = DB::table('notifications')->where('type', 'fingerprint_days_waiting')->get();
        $this->assertCount(1, $notices);
        $this->assertSame(['count' => 2], json_decode((string) $notices[0]->data, true));

        $waiting = $this->getJson('/api/v1/attendance/fingerprint-device/waiting')->assertOk()->json('data.days');
        $this->assertSame(['conflict', 'conflict'], array_column($waiting, 'status'));

        $this->postJson('/api/v1/attendance/fingerprint-device/waiting', [
            'replace' => [['employee_id' => $this->sara, 'date' => '2026-10-04', 'version' => 1]],
            'keep' => [['employee_id' => $this->hadi, 'date' => '2026-10-04', 'version' => 1]],
        ])->assertOk()->assertJsonPath('data.replaced', 1)->assertJsonPath('data.kept', 1)->assertJsonPath('data.errors', []);
        $this->assertSame(['fingerprint', '09:20:00', '17:10:00'], $this->day($this->sara, '2026-10-04'));
        $this->assertSame(['entered', '09:00:00', '17:00:00'], $this->day($this->hadi, '2026-10-04'));
        $this->assertSame([], $this->getJson('/api/v1/attendance/fingerprint-device/waiting')->json('data.days'));

        // a newer punch for the kept day brings it back
        $this->device->punches[] = $this->p(11, 'HadiSalem', '2026-10-04', '17:30:00');
        $this->assertSame(1, $this->pull()['waiting']);
        $this->assertSame([$this->hadi], array_column(array_column($this->getJson('/api/v1/attendance/fingerprint-device/waiting')->json('data.days'), 'employee'), 'id'));
    }

    public function test_a_failed_pull_is_counted_and_told_once_after_an_hour(): void
    {
        $hr = $this->makeUser('hr');
        $this->device->fail = true;
        for ($i = 1; $i <= 3; $i++) {
            $this->assertNull($this->pull());
        }
        $this->assertSame(0, DB::table('notifications')->where('type', 'fingerprint_device_down')->count(), 'not before an hour');
        for ($i = 4; $i <= 6; $i++) {
            $this->assertNull($this->pull());
        }
        $d = FingerprintDevices::device();
        $this->assertSame([6, 'device_unreachable', true], [$d->failures, $d->last_error, $d->failure_notified]);
        $this->assertSame(DB::table('notifications')->where('type', 'fingerprint_device_down')->distinct()->count('user_id'), DB::table('notifications')->where('type', 'fingerprint_device_down')->count(), 'one notice per person');
        $this->assertSame(1, DB::table('notifications')->where(['type' => 'fingerprint_device_down', 'user_id' => $hr->id])->count());

        $this->device->fail = false;
        $this->pull();
        $d->refresh();
        $this->assertSame([0, null, false], [$d->failures, $d->last_error, $d->failure_notified]);
    }

    public function test_the_link_off_reads_nothing_and_the_button_queues_a_pull(): void
    {
        FingerprintDevice::query()->update(['enabled' => false]);
        $this->assertNull($this->pull());
        $this->assertSame(0, $this->device->reads);

        Queue::fake();
        $this->signIn('hr');
        $this->postJson('/api/v1/attendance/fingerprint-device/pull')->assertOk()->assertJsonPath('data.enabled', false);
        Queue::assertPushed(PullFingerprints::class);
        $this->getJson('/api/v1/attendance/fingerprint-device')->assertOk()->assertJsonMissingPath('data.host');
    }

    public function test_only_the_developer_sets_the_device_and_the_key_is_never_shown_or_logged(): void
    {
        $this->signIn('hr');
        $this->getJson('/api/v1/attendance/fingerprint-device/settings')->assertForbidden();

        $this->signIn('developer');
        $v = $this->getJson('/api/v1/attendance/fingerprint-device/settings')->assertOk()->json('data.version');
        $this->putJson('/api/v1/attendance/fingerprint-device/settings', ['enabled' => true, 'host' => '192.0.2.20', 'port' => 4370, 'comm_key' => 123456, 'version' => $v])
            ->assertOk()->assertJsonPath('data.comm_key_set', true)->assertJsonMissingPath('data.comm_key');
        $this->assertSame('123456', FingerprintDevices::device()->comm_key);
        $this->assertStringNotContainsString('123456', (string) DB::table('fingerprint_devices')->value('comm_key'), 'encrypted at rest');
        $this->assertStringNotContainsString('123456', DB::table('audit_log')->where('entity_type', 'fingerprint_devices')->get()->toJson());
        $this->putJson('/api/v1/attendance/fingerprint-device/settings', ['enabled' => true, 'host' => '192.0.2.20', 'port' => 4370, 'version' => $v])->assertStatus(409);
        $this->putJson('/api/v1/attendance/fingerprint-device/settings', ['enabled' => true, 'host' => 'bad host;rm', 'port' => 4370, 'version' => $v + 1])->assertStatus(422);
    }

    public function test_own_scope_cannot_reach_the_link(): void
    {
        $this->actingAs($this->userWith('own', 'own'), 'api');
        $this->getJson('/api/v1/attendance/fingerprint-device')->assertForbidden();
        $this->postJson('/api/v1/attendance/fingerprint-device/pull')->assertForbidden();
    }

    /** @return array<string, int>|null */
    private function pull(): ?array
    {
        return app(FingerprintDevices::class)->pull();
    }

    private function p(int $id, string $name, string $date, string $time): Punch
    {
        return new Punch($id, $name, $date, $time);
    }

    /** @return array{?string, ?string, ?string} */
    private function day(string $employeeId, string $date): array
    {
        $d = DB::table('attendance_days')->where(['employee_id' => $employeeId, 'date' => $date])->whereNull('deleted_at')->first();

        return [$d?->source, $d?->in_time, $d?->out_time];
    }
}

/** A device that answers with what the test put in it. */
final class FakeDevice implements PunchSourceInterface
{
    /** @var list<Punch> */
    public array $punches = [];

    public bool $fail = false;

    public int $reads = 0;

    public function read(string $host, int $port, int $commKey): array
    {
        $this->reads++;
        if ($this->fail) {
            throw new RuntimeException('device_unreachable: test');
        }

        return ['punches' => $this->punches, 'skipped' => 0, 'device_time' => '2026-10-05 12:00:00'];
    }
}
