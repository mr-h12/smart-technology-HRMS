<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\AttendanceFixtures;
use Tests\RendersHrForms;
use Tests\TestCase;

/** The approved leave and certificate HTML, byte for byte: a shell or component edit for the other forms must not reach them. */
final class HrHtmlIdentityTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;
    use RendersHrForms;

    /** The smoke's female values (tests/Smoke/render-hr-form.php DEFAULTS). */
    private const EMPLOYEE = ['name_ar' => 'سارة مثال للاختبار', 'gender' => 'female', 'department' => 'اختبار'];

    private const JOB_TITLE = 'مهندسة اختبار';

    /**
     * The leave and certificate HTML as approved; a shell edit must not change it. The leave hash changed once on purpose (owner,
     * 2026-12-14): its three rows the system fills (job title, department, notification method) no longer print dots after the value.
     */
    private const LEAVE_SHA256 = '30a436a78a35efafeef72f753a213c80a2ca1518ed3f87558bdf133a0f64462f';

    private const CERTIFICATE_SHA256 = 'a5cc2359721010a837f1339c87b72d0e9687c937b70e6bb0aec327ccfaafbce9';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
    }

    public function test_the_leave_female_html_is_unchanged(): void
    {
        $this->cairo('2026-11-17 12:00');
        $this->signIn('hr');
        $employee = $this->employee('office', '2022-01-01', [...self::EMPLOYEE, 'national_id' => '12345678901234']);
        $request = $this->postJson('/api/v1/leave/requests', ['employee_id' => $employee, 'kind' => 'annual',
            'from_date' => '2026-11-23', 'to_date' => '2026-11-23', 'note' => 'سبب تجريبي'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/leave/requests/{$request}/approve", ['version' => (int) DB::table('leave_requests')->where('id', $request)->value('version')])->assertOk();
        $id = $this->generate('leave_request', $request, ['job_title' => self::JOB_TITLE, 'notification_method' => 'الهاتف',
            'manager_opinion' => 'رأي تجريبي', 'substitute' => 'بديل تجريبي']);

        $this->assertSame(self::LEAVE_SHA256, hash('sha256', $this->html($id)));
    }

    public function test_the_certificate_female_html_is_unchanged(): void
    {
        $this->cairo('2026-11-18 12:00');
        $this->signIn('hr');
        $employee = $this->employee('office', '2022-01-01', [...self::EMPLOYEE, 'national_id' => '68014522315405']);
        $id = $this->generate('experience_certificate', $employee, ['job_title' => self::JOB_TITLE]);

        $this->assertSame(self::CERTIFICATE_SHA256, hash('sha256', $this->html($id)));
    }

    /** @param  array<string, string>  $fields */
    private function generate(string $type, string $subject, array $fields): string
    {
        return $this->postJson('/api/v1/hr-form-exports', ['type' => $type, 'subject_id' => $subject, 'idempotency_key' => (string) Str::uuid7(),
            'fields' => $fields])->assertAccepted()->json('data.id');
    }
}
