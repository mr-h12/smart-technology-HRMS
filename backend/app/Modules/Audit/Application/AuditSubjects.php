<?php

declare(strict_types=1);

namespace App\Modules\Audit\Application;

use Illuminate\Support\Facades\DB;

/** Who or what each audit entry is about, by name: the employee, the site, the account. Deleted records keep their name. */
final class AuditSubjects
{
    /** Tables whose row belongs to one employee. */
    private const OF_EMPLOYEE = [
        'advance_repayments', 'attendance_days', 'attendance_requests', 'attendance_signoffs', 'custody_items', 'day_crew_changes', 'employee_advances',
        'employee_documents', 'employee_fare_overrides', 'employee_manager_assignments', 'employee_messages', 'employee_offboardings', 'employee_pay_changes',
        'employee_site_assignments', 'employee_type_changes', 'employee_wage_proposals', 'employee_warnings', 'fare_change_requests', 'fingerprint_day_keeps',
        'hr_form_exports', 'leave_requests', 'leave_year_adjustments', 'leave_year_decisions', 'missed_punch_decisions', 'payroll_entries', 'payroll_overrides',
        'payroll_payments', 'performance_reviews', 'probation_reviews', 'training_enrolments',
    ];

    /** Tables whose row has its own name, by column. */
    private const NAMED = [
        'sites' => 'name_ar', 'residences' => 'name_ar', 'roles' => 'name_ar', 'users' => 'name', 'candidates' => 'name_ar',
        'job_openings' => 'title', 'training_courses' => 'title',
    ];

    /** Tables whose row is one of a site's. */
    private const OF_SITE = ['site_allowance_rules', 'fares'];

    /**
     * Adds `subject` to each row: its name, the employee's code, and the day of an attendance row; null when the record has no name.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function name(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            if (is_string($r['entity_id'])) {
                $ids[(string) $r['entity_type']][] = $r['entity_id'];
            }
        }
        $subjects = [];
        foreach ($ids as $table => $of) {
            $subjects[$table] = self::lookup($table, array_values(array_unique($of)));
        }

        return array_map(function (array $r) use ($subjects): array {
            $subject = $subjects[$r['entity_type']][$r['entity_id'] ?? ''] ?? null;
            // A sign-in with an email no account has.
            $email = $r['entity_id'] === null && $r['entity_type'] === 'users' ? ($r['new_values']['email'] ?? null) : null;

            return [...$r, 'subject' => $subject ?? (is_string($email) ? ['name' => $email, 'code' => null, 'date' => null] : null)];
        }, $rows);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{name: string, code: string|null, date: string|null}>
     */
    private static function lookup(string $table, array $ids): array
    {
        $employee = 'e.name_ar as name, e.code';
        $query = match (true) {
            $table === 'employees' => DB::table('employees as e')->selectRaw("e.id, {$employee}, null as date"),
            in_array($table, self::OF_EMPLOYEE, true) => DB::table("{$table} as e0")->join('employees as e', 'e.id', '=', 'e0.employee_id')
                ->selectRaw("e0.id, {$employee}, ".($table === 'attendance_days' ? 'e0.date' : 'null').' as date'),
            $table === 'advance_installments' => DB::table('advance_installments as e0')->join('employee_advances as a', 'a.id', '=', 'e0.advance_id')
                ->join('employees as e', 'e.id', '=', 'a.employee_id')->selectRaw("e0.id, {$employee}, null as date"),
            in_array($table, self::OF_SITE, true) => DB::table("{$table} as e0")->join('sites as s', 's.id', '=', 'e0.site_id')
                ->selectRaw('e0.id, s.name_ar as name, null as code, null as date'),
            isset(self::NAMED[$table]) => DB::table("{$table} as e0")->selectRaw('e0.id, e0.'.self::NAMED[$table].' as name, null as code, null as date'),
            default => null,
        };
        $key = $table === 'employees' ? 'e.id' : 'e0.id';

        return $query === null ? [] : $query->whereIn($key, $ids)->get()
            ->mapWithKeys(fn (object $r) => [(string) $r->id => [
                'name' => (string) $r->name, 'code' => $r->code === null ? null : (string) $r->code, 'date' => $r->date === null ? null : (string) $r->date,
            ]])->all();
    }
}
