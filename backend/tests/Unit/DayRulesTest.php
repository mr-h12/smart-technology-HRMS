<?php

namespace Tests\Unit;

use App\Modules\Attendance\Domain\DayRules;
use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\OffDays;
use App\Modules\Employees\Domain\EmployeeType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DayRulesTest extends TestCase
{
    private const WORK = ['kind' => 'work', 'outside_alexandria' => true, 'active' => true];

    private const LEAVE = ['kind' => 'leave', 'outside_alexandria' => false, 'active' => true];

    public function test_each_type_accepts_its_fields_and_rejects_the_others(): void
    {
        $this->assertSame([], DayRules::violations(EmployeeType::Engineer, self::WORK, ['in_time' => '08:00', 'out_time' => '17:00', 'late_minutes' => 10, 'ot_minutes' => 60, 'outside_minutes' => 30, 'advance_amount' => '500', 'note' => 'n']));
        $this->assertSame([['field' => 'transport', 'code' => 'field_not_allowed']], DayRules::violations(EmployeeType::Engineer, self::WORK, ['transport' => 'full']));
        $this->assertSame([], DayRules::violations(EmployeeType::DayLaborer, self::WORK, ['in_time' => '08:00', 'out_time' => '17:00', 'ot_minutes' => 60, 'late_minutes' => 0, 'advance_amount' => '100', 'note' => 'n']));
        $this->assertSame([['field' => 'scheduled_in', 'code' => 'field_not_allowed']], DayRules::violations(EmployeeType::DayLaborer, self::WORK, ['scheduled_in' => '08:00']));
        $this->assertSame([['field' => 'late_minutes', 'code' => 'field_not_allowed']], DayRules::violations(EmployeeType::PermanentWorker, self::WORK, ['late_minutes' => 5]));
        $this->assertSame([['field' => 'advance_amount', 'code' => 'field_not_allowed']], DayRules::violations(EmployeeType::Office, null, ['advance_amount' => '1']));
        $this->assertSame([['field' => 'site_id', 'code' => 'site_not_allowed']], DayRules::violations(EmployeeType::Office, self::WORK, []));
        $this->assertSame([], DayRules::violations(EmployeeType::Office, null, ['in_time' => '09:40', 'out_time' => '17:00']));
        $this->assertSame([['field' => 'site_id', 'code' => 'site_required']], DayRules::violations(EmployeeType::Engineer, null, []));
        $this->assertSame([['field' => 'site_id', 'code' => 'site_inactive']], DayRules::violations(EmployeeType::Engineer, [...self::WORK, 'active' => false], []));
        $this->assertSame([['field' => 'outside_minutes', 'code' => 'field_not_allowed']], DayRules::violations(EmployeeType::Engineer, [...self::WORK, 'outside_alexandria' => false], ['outside_minutes' => 30]));
        $this->assertSame([], DayRules::violations(EmployeeType::PermanentWorker, self::WORK, ['scheduled_in' => '08:00', 'scheduled_out' => '16:00', 'in_time' => '08:00', 'out_time' => '16:00', 'outside_amount' => '75.5', 'transport' => 'half', 'advance_amount' => '200', 'note' => 'n']));
    }

    public function test_a_leave_day_rejects_times_minutes_outside_and_transport_but_allows_an_advance(): void
    {
        $this->assertSame([
            ['field' => 'scheduled_in', 'code' => 'field_not_allowed'],
            ['field' => 'in_time', 'code' => 'field_not_allowed'],
            ['field' => 'transport', 'code' => 'field_not_allowed'],
        ], DayRules::violations(EmployeeType::PermanentWorker, self::LEAVE, ['scheduled_in' => '08:00', 'in_time' => '08:00', 'transport' => 'full']));
        $this->assertSame([], DayRules::violations(EmployeeType::PermanentWorker, self::LEAVE, ['transport' => 'none', 'advance_amount' => '200', 'note' => 'n']));
        $this->assertSame([['field' => 'ot_minutes', 'code' => 'field_not_allowed']], DayRules::violations(EmployeeType::DayLaborer, self::LEAVE, ['ot_minutes' => 30]));
        $this->assertSame([], DayRules::violations(EmployeeType::Engineer, self::LEAVE, ['advance_amount' => '500']));
    }

    public function test_bounds(): void
    {
        $this->assertSame([], DayRules::violations(EmployeeType::DayLaborer, self::WORK, ['late_minutes' => 960, 'ot_minutes' => 0]));
        $this->assertSame([['field' => 'late_minutes', 'code' => 'out_of_bounds']], DayRules::violations(EmployeeType::DayLaborer, self::WORK, ['late_minutes' => 961]));
        $this->assertSame([['field' => 'ot_minutes', 'code' => 'out_of_bounds']], DayRules::violations(EmployeeType::DayLaborer, self::WORK, ['ot_minutes' => -1]));
        $this->assertSame([['field' => 'advance_amount', 'code' => 'out_of_bounds']], DayRules::violations(EmployeeType::DayLaborer, self::WORK, ['advance_amount' => '0']));
        $this->assertSame([], DayRules::violations(EmployeeType::PermanentWorker, self::WORK, ['outside_amount' => '0.000001']));
    }

    public function test_times_order(): void
    {
        $this->assertSame([['field' => 'out_time', 'code' => 'out_before_in']], DayRules::violations(EmployeeType::Engineer, self::WORK, ['in_time' => '20:00', 'out_time' => '04:00']));
        $this->assertSame([['field' => 'out_time', 'code' => 'out_before_in']], DayRules::violations(EmployeeType::DayLaborer, self::WORK, ['in_time' => '17:00', 'out_time' => '08:00']));
        $this->assertSame([], DayRules::violations(EmployeeType::PermanentWorker, self::WORK, ['in_time' => '08:00']));   // an open day
        $this->assertSame([['field' => 'in_time', 'code' => 'times_need_both']], DayRules::violations(EmployeeType::PermanentWorker, self::WORK, ['out_time' => '16:00']));
        $this->assertSame([], DayRules::violations(EmployeeType::PermanentWorker, self::WORK, ['in_time' => '20:00', 'out_time' => '04:00']));
    }

    public function test_allows_matches_the_field_rules(): void
    {
        $inside = [...self::WORK, 'outside_alexandria' => false];
        $this->assertFalse(DayRules::allows(EmployeeType::Engineer, $inside, 'outside_minutes', 30));
        $this->assertTrue(DayRules::allows(EmployeeType::Engineer, self::WORK, 'outside_minutes', 30));
        $this->assertTrue(DayRules::allows(EmployeeType::PermanentWorker, self::LEAVE, 'transport', 'none'));
        $this->assertFalse(DayRules::allows(EmployeeType::PermanentWorker, self::LEAVE, 'transport', 'full'));
        $this->assertFalse(DayRules::allows(EmployeeType::Office, null, 'note', 'n'));
        $this->assertTrue(DayRules::allows(EmployeeType::Office, null, 'in_time', '09:00'));
    }

    public function test_computed_minutes(): void
    {
        $this->assertSame(['late' => 30, 'ot' => 60], DayRules::workerMinutes('20:00', '04:00', '20:30', '05:00'));
        $this->assertSame(['late' => 0, 'ot' => 0], DayRules::workerMinutes('08:00', '16:00', '07:50', '16:00'));   // arriving early earns no overtime
        $this->assertSame(['late' => 15, 'ot' => 0], DayRules::workerMinutes('08:00', '16:00', '08:15', '15:00'));
        $this->assertSame(['late' => 0, 'ot' => 30], DayRules::workerMinutes('08:00', '15:30', '08:00', '16:00'));
        $this->assertSame(['late' => 0, 'ot' => 0], DayRules::workerMinutes('08:00', '17:00', '08:00', '17:00'));   // the default field day
        $this->assertSame(['late' => 45, 'ot' => 90], DayRules::workerMinutes('08:00', '17:00', '08:45', '18:30'));
        $this->assertSame(25, DayRules::officeLateMinutes('09:40', '09:00', 15));
        $this->assertSame(0, DayRules::officeLateMinutes('09:15', '09:00', 15));
        $this->assertSame(0, DayRules::officeLateMinutes('08:50', '09:00', 15));
    }

    /** Client question 20: overtime starts at the shift end, not after 8 hours worked; lateness never wraps midnight (question 14). */
    public function test_overtime_starts_at_the_shift_end(): void
    {
        $this->assertSame(['late' => 0, 'ot' => 90], DayRules::workerMinutes('09:00', '16:00', '09:00', '17:30'));
        $this->assertSame(['late' => 20, 'ot' => 0], DayRules::workerMinutes('09:00', '16:00', '09:20', '15:00'));
        $this->assertSame(['late' => 0, 'ot' => 60], DayRules::workerMinutes('22:00', '06:00', '22:00', '07:00'));
        $this->assertSame(['late' => 0, 'ot' => 0, 'early' => 0], DayRules::shiftMinutes('00:00', '08:00', '23:50', '08:00', 240));   // was 1430 / 1440 (question 28)
    }

    /** Spec §3.3: the owner's four cases, the day shifts and Worker-7/17, at W = 240 (late / ot / early). The TypeScript port reads the same table. */
    #[DataProvider('vectors')]
    public function test_shift_minutes_vectors(string $sIn, string $sOut, string $in, string $out, int $late, int $ot, int $early): void
    {
        $this->assertSame(['late' => $late, 'ot' => $ot, 'early' => $early], DayRules::shiftMinutes($sIn, $sOut, $in, $out, 240));
    }

    /** @return array<string, array{string, string, string, string, int, int, int}> */
    public static function vectors(): array
    {
        return [
            'case 1: 00:00-08:00, in 23:50' => ['00:00', '08:00', '23:50', '08:00', 0, 0, 0],
            'case 2: 20:00-04:00, in 00:30 out 05:00' => ['20:00', '04:00', '00:30', '05:00', 270, 60, 0],
            'case 3: 23:50-08:00, in 00:10' => ['23:50', '08:00', '00:10', '08:00', 20, 0, 0],
            'case 4: 23:50-08:00, on time' => ['23:50', '08:00', '23:50', '08:00', 0, 0, 0],
            '07:00-15:00 in the evening before' => ['07:00', '15:00', '23:30', '15:00', 990, 1440, 0],
            '06:00-14:00 late 20' => ['06:00', '14:00', '06:20', '14:00', 20, 0, 0],
            '16:00-00:00 in 00:00 (half-open window)' => ['16:00', '00:00', '00:00', '00:00', 0, 0, 1440],
            '16:00-00:00 out 00:30' => ['16:00', '00:00', '16:00', '00:30', 0, 30, 0],
            'Worker-7/17 06:00-03:00' => ['06:00', '03:00', '06:00', '03:00', 0, 0, 0],
            '08:00-17:00 late 20' => ['08:00', '17:00', '08:20', '17:00', 20, 0, 0],
            '08:00-17:00 in 17:30' => ['08:00', '17:00', '17:30', '18:00', 570, 60, 0],
            '08:00-17:00 in 21:00' => ['08:00', '17:00', '21:00', '23:00', 780, 360, 0],
            '08:00-17:00 in 03:00' => ['08:00', '17:00', '03:00', '11:00', 0, 0, 360],
            'L = 0 (08:00-08:00)' => ['08:00', '08:00', '08:10', '17:00', 10, 540, 0],
        ];
    }

    public function test_is_night_shift(): void
    {
        foreach ([['00:00', '08:00'], ['20:00', '04:00'], ['03:00', '11:00'], ['23:50', '08:00'], ['06:00', '03:00']] as [$a, $b]) {
            $this->assertTrue(DayRules::isNightShift($a, $b, 240), "$a-$b");
        }
        foreach ([['08:00', '16:00'], ['07:00', '15:00'], ['06:00', '14:00'], ['07:00', '16:00'], ['04:00', '12:00'], ['16:00', '00:00'], ['08:00', '08:00']] as [$a, $b]) {
            $this->assertFalse(DayRules::isNightShift($a, $b, 240), "$a-$b");
        }
    }

    public function test_window_zero_and_720(): void
    {
        // W = 0: only a shift that ends after midnight is a night shift; an arrival before the start is not taken for it.
        $this->assertSame(['late' => 1430, 'ot' => 1440, 'early' => 0], DayRules::shiftMinutes('00:00', '08:00', '23:50', '08:00', 0));
        $this->assertSame(['late' => 270, 'ot' => 60, 'early' => 0], DayRules::shiftMinutes('20:00', '04:00', '00:30', '05:00', 0));
        $this->assertFalse(DayRules::isNightShift('00:00', '08:00', 0));
        $this->assertTrue(DayRules::isNightShift('20:00', '04:00', 0));
        // W = 720: an arrival up to half the gap before the start belongs to the shift.
        $this->assertTrue(DayRules::isNightShift('07:00', '15:00', 720));
        $this->assertSame(['late' => 0, 'ot' => 0, 'early' => 0], DayRules::shiftMinutes('07:00', '15:00', '23:30', '15:00', 720));
    }

    /** The proof of "bit-identical by construction": every non-night shift on a 30-minute grid, in and out on an hour grid, against the old formulas. */
    public function test_non_night_shift_identical_to_today(): void
    {
        $hm = fn (int $m) => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        $end = fn (string $a, string $b) => DayRules::endMinutes($a, $b);
        $checked = 0;
        for ($s = 0; $s < 1440; $s += 30) {
            for ($e = 0; $e < 1440; $e += 30) {
                if (DayRules::isNightShift($hm($s), $hm($e), 240)) {
                    continue;
                }
                for ($i = 0; $i < 1440; $i += 60) {
                    for ($o = 0; $o < 1440; $o += 60) {
                        [$sIn, $sOut, $in, $out] = [$hm($s), $hm($e), $hm($i), $hm($o)];
                        $got = DayRules::shiftMinutes($sIn, $sOut, $in, $out, 240);
                        $want = ['late' => max(0, $i - $s), 'ot' => max(0, $end($in, $out) - $end($sIn, $sOut)), 'early' => max(0, $end($sIn, $sOut) - $end($in, $out))];
                        if ($got !== $want) {
                            $this->fail("$sIn-$sOut in $in out $out: ".json_encode($got).' vs '.json_encode($want));
                        }
                        $checked++;
                    }
                }
            }
        }
        $this->assertGreaterThan(500_000, $checked);
    }

    public function test_violations_engineer_out_before_in_refused_on_day_shift_allowed_on_night_shift(): void
    {
        $times = ['in_time' => '20:00', 'out_time' => '04:00'];
        $this->assertSame([['field' => 'out_time', 'code' => 'out_before_in']], DayRules::violations(EmployeeType::Engineer, self::WORK, $times, ['start' => '08:00', 'end' => '17:00'], 240));
        $this->assertSame([], DayRules::violations(EmployeeType::Engineer, self::WORK, $times, ['start' => '20:00', 'end' => '04:00'], 240));
        $this->assertSame([], DayRules::violations(EmployeeType::DayLaborer, self::WORK, ['in_time' => '23:50', 'out_time' => '08:00'], ['start' => '00:00', 'end' => '08:00'], 240));
        $this->assertSame([['field' => 'out_time', 'code' => 'out_before_in']], DayRules::violations(EmployeeType::Engineer, self::WORK, ['in_time' => '23:50', 'out_time' => '08:00'], ['start' => '00:00', 'end' => '08:00'], 0));
    }

    /** An early-leave permission is read on the shift's timeline: the shift end 00:00 is 24:00, and 04:00 after midnight is not before a 02:00 start. */
    public function test_before_permission_on_a_shift_that_crosses_midnight(): void
    {
        // 20:00-04:00, permission from 02:00, out 02:00: the 120 early minutes are covered.
        $this->assertSame(0, DayRules::beforePermission(120, '04:00', '02:00', '20:00'));
        // 20:00-04:00, permission from 23:00, out 23:00: 300 early minutes, all covered.
        $this->assertSame(0, DayRules::beforePermission(300, '04:00', '23:00', '20:00'));
        // 16:00-00:00, permission from 22:00, out 21:00: 180 early, 120 covered.
        $this->assertSame(60, DayRules::beforePermission(180, '00:00', '22:00', '16:00'));
        // A day shift is read as before.
        $this->assertSame(0, DayRules::beforePermission(60, '16:00', '15:00', '08:00'));
        $this->assertSame(60, DayRules::beforePermission(60, '16:00', '16:00', '08:00'));
    }

    public function test_off_days_and_employment(): void
    {
        $this->assertSame('friday', OffDays::leaveCodeFor('2026-10-02', ['friday'], false));
        $this->assertSame('saturday', OffDays::leaveCodeFor('2026-10-03', ['friday', 'saturday'], false));
        $this->assertSame('thursday', OffDays::leaveCodeFor('2026-10-01', ['thursday'], false));
        $this->assertNull(OffDays::leaveCodeFor('2026-10-03', ['friday'], false));
        $this->assertSame('official_holiday', OffDays::leaveCodeFor('2026-10-09', ['friday'], true));
        $e = ['hire_date' => '2026-10-10', 'termination_date' => '2026-10-20', 'types' => [['type' => 'day_laborer', 'effective_from' => '2026-10-10'], ['type' => 'engineer', 'effective_from' => '2026-10-16']], 'shifts' => []];
        $this->assertNull(Employment::typeOn($e, '2026-10-09'));
        $this->assertSame(EmployeeType::DayLaborer, Employment::typeOn($e, '2026-10-15'));
        $this->assertSame(EmployeeType::Engineer, Employment::typeOn($e, '2026-10-20'));
        $this->assertNull(Employment::typeOn($e, '2026-10-21'));
    }

    public function test_the_shift_in_force_on_a_date(): void
    {
        $e = ['hire_date' => null, 'termination_date' => null, 'types' => [], 'shifts' => [['effective_from' => '2026-10-01', 'shift_start' => '10:00', 'shift_end' => '18:00'], ['effective_from' => '2026-10-16', 'shift_start' => null, 'shift_end' => null]]];
        $this->assertSame(['start' => null, 'end' => null], Employment::shiftOn($e, '2026-09-30'));
        $this->assertSame(['start' => '10:00', 'end' => '18:00'], Employment::shiftOn($e, '2026-10-15'));
        $this->assertSame(['start' => null, 'end' => null], Employment::shiftOn($e, '2026-10-16'));
        $this->assertNull(Employment::typeOn($e, '2026-10-15'));
    }
}
