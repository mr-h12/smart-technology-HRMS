<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Attendance\Application\EffectiveDays;
use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Settings\Application\BusinessRules;
use App\Modules\Sites\Domain\LeaveCode;
use App\Modules\Sites\Infrastructure\Eloquent\Site;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Localization\ArabicFormDate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use stdClass;

/**
 * One employee's attendance in one payroll period, as the attendance screen shows it: the day's site or day type, the times, and the
 * late and overtime minutes (E1, #170). Never signed, no money, and any period state. Issued by AttendanceSheetController through
 * PdfExports::create(); the snapshot is taken at the time of printing, so an open period prints what it holds at that moment.
 */
final class AttendanceSheetPdf implements PdfDocument
{
    private const TITLE = 'كشف حضور وانصراف';

    /** The Arabic name of each day type the sheet prints. */
    public const DAY_TYPES = [
        'friday' => 'إجازة الجمعة', 'saturday' => 'إجازة السبت', 'official_holiday' => 'إجازة رسمية', 'sick' => 'إجازة مرضية', 'rest' => 'راحة',
        'absent' => 'غياب', 'other' => 'أخرى', 'annual' => 'إجازة اعتيادية', 'casual' => 'إجازة عارضة', 'unpaid' => 'إجازة بدون أجر',
        'missing' => 'غير مسجل', 'future' => 'لم يأتِ بعد', 'not_employed' => 'خارج فترة العمل', 'present' => 'حضور',
    ];

    public function __construct(private readonly EmployeeRoster $roster, private readonly EffectiveDays $days, private readonly BusinessRules $rules) {}

    public function rules(): array
    {
        return [];
    }

    public function normalise(array $fields): array
    {
        return $fields;
    }

    /**
     * @param  array<string, mixed>  $fields  {group, period_start}: the controller's validated route values
     *
     * @throws ModelNotFoundException when the employee holds the group's type on no day of the period, as PayrollSheet::employee()
     */
    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
    {
        $p = Period::startingAt(EmployeeType::from((string) $fields['group']), (string) $fields['period_start']);
        $employee = $this->roster->find($subjectId, true) ?? throw new ModelNotFoundException;
        if (array_filter($p->days(), fn (string $date) => Employment::typeOn($employee, $date) === $p->group) === []) {
            throw new ModelNotFoundException;
        }
        $settings = $this->rules->all();
        $today = EffectiveDays::today();
        // The same minutes the attendance screen shows (attendance-sheet-rows.tsx): an engineer's or day laborer's stored minutes (an old
        // day with none stored, the server's hint); the others' hints. Minutes, never money.
        $stores = $p->group === EmployeeType::Engineer || $p->group === EmployeeType::DayLaborer;
        $sites = Site::withTrashed()->pluck('name_ar', 'id')->all();
        $rows = [];
        $totals = ['worked' => 0, 'absent' => 0, 'late' => 0, 'ot' => 0];
        foreach ($this->days->forPeriod($p, [$employee])[$subjectId] as $date => $day) {
            $row = ['date' => $date, 'weekday' => ArabicFormDate::format($date)['weekday'], 'kind' => 'state', 'value' => $day['state'],
                'in' => null, 'out' => null, 'late' => null, 'ot' => null];
            if ($day['leave_code'] !== null) {
                [$row['kind'], $row['value']] = ['leave', $day['leave_code']];
            } elseif ($day['state'] === 'stored') {
                [$row['kind'], $row['value']] = ['work', $day['site_id'] === null ? null : ($sites[$day['site_id']] ?? null)];
                $hints = $this->days->hints($p->group, $employee, $day, $settings);
                $row['in'] = $day['in_time'];
                $row['out'] = $day['out_time'];
                $row['late'] = $stores && $day['late_minutes'] !== null ? (int) $day['late_minutes'] : (int) ($hints['late_minutes'] ?? 0);
                $row['ot'] = $stores ? (int) ($day['ot_minutes'] ?? 0) : (int) ($hints['ot_minutes'] ?? 0);
            }
            if ($date <= $today) {   // the screen's summary counts the days up to today
                $totals['worked'] += $row['kind'] === 'work' ? 1 : 0;
                $totals['absent'] += $day['leave_code'] === LeaveCode::Absent->value ? 1 : 0;
            }
            $totals['late'] += (int) $row['late'];
            $totals['ot'] += (int) $row['ot'];
            $rows[] = $row;
        }

        return [$subjectId, [
            'name_ar' => $employee['name_ar'], 'name_en' => $employee['name_en'], 'code' => (string) $employee['code'], 'department' => $employee['department'],
            'group' => $p->group->value, 'period_start' => $p->start, 'period_end' => $p->end,
            'printed_at' => Carbon::now('Africa/Cairo')->format('Y-m-d H:i'),
            'days' => $rows, 'totals' => $totals,
        ]];
    }

    public function subjectColumn(): string
    {
        return 'employee_id';
    }

    public function view(array $snapshot): array
    {
        return ['pdf.attendance-sheet', ['title' => self::TITLE, 'dayTypes' => self::DAY_TYPES]];
    }

    /** Never signed. */
    public function approval(stdClass $export, Authenticatable $actor, bool $lock): ?string
    {
        throw new ConcurrencyConflict;
    }

    /** Never signed. */
    public function signable(Builder $exports, Authenticatable $actor): Builder
    {
        return $exports->whereRaw('false');
    }
}
