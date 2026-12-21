<?php

declare(strict_types=1);

namespace App\Modules\Reminders\Application;

use App\Modules\Employees\Application\EmployeeDates;
use App\Modules\Reminders\Domain\CalendarDays;
use App\Modules\Reminders\Domain\ReminderType;
use App\Modules\Settings\Application\BusinessRules;

/**
 * The reminder rule (calculations §11, spec 2026-11-26-date-reminders-design.md): reminder date = event date − the type's lead days,
 * and an event is due on T when reminder date ≤ T ≤ event date. Probation end = hire date + probation_days. Only employees not
 * archived on T count.
 *
 * A row: {type, employee_id, event_date, reminder_date, days_left, document_id: ?string, kind: ?string}, sorted by event date.
 */
final class DateReminders
{
    public function __construct(private readonly EmployeeDates $dates, private readonly BusinessRules $rules) {}

    /** @return list<array{type: string, employee_id: string, event_date: string, reminder_date: string, days_left: int, document_id: ?string, kind: ?string}> */
    public function due(string $today): array
    {
        $rows = [];
        foreach (ReminderType::cases() as $type) {
            $lead = $this->lead($type);
            foreach ($this->events($type, $today, CalendarDays::add($today, $lead), $today) as $event) {
                $rows[] = $this->row($type, $event, $lead, $today);
            }
        }

        return self::sorted($rows);
    }

    /**
     * Events already past whose employee is still employed on $today; probation ends are left out (ReminderType::listsOverdue).
     *
     * @return list<array{type: string, employee_id: string, event_date: string, reminder_date: string, days_left: int, document_id: ?string, kind: ?string}>
     */
    public function overdue(string $today): array
    {
        $rows = [];
        foreach (ReminderType::cases() as $type) {
            if (! $type->listsOverdue()) {
                continue;
            }
            $lead = $this->lead($type);
            foreach ($this->events($type, null, CalendarDays::add($today, -1), $today) as $event) {
                $rows[] = $this->row($type, $event, $lead, $today);
            }
        }

        return self::sorted($rows);
    }

    /** @return list<array{employee_id: string, date: string, document_id?: string, kind?: string}> event dates in [$from, $to] */
    private function events(ReminderType $type, ?string $from, string $to, string $on): array
    {
        if ($type !== ReminderType::ProbationEnd) {
            return $type === ReminderType::ContractEnd
                ? $this->dates->contractEnds($from, $to, $on)
                : $this->dates->documentExpiries($from, $to, $on);
        }
        $days = $this->int('probation_days');
        $hires = $this->dates->hireDates($from === null ? null : CalendarDays::add($from, -$days), CalendarDays::add($to, -$days), $on);

        return array_map(fn (array $h) => [...$h, 'date' => CalendarDays::add($h['date'], $days)], $hires);
    }

    /**
     * @param  array{employee_id: string, date: string, document_id?: string, kind?: string}  $event
     * @return array{type: string, employee_id: string, event_date: string, reminder_date: string, days_left: int, document_id: ?string, kind: ?string}
     */
    private function row(ReminderType $type, array $event, int $lead, string $today): array
    {
        return [
            'type' => $type->value,
            'employee_id' => $event['employee_id'],
            'event_date' => $event['date'],
            'reminder_date' => CalendarDays::add($event['date'], -$lead),
            'days_left' => CalendarDays::between($today, $event['date']),
            'document_id' => $event['document_id'] ?? null,
            'kind' => $event['kind'] ?? null,
        ];
    }

    private function lead(ReminderType $type): int
    {
        return $this->int($type->leadDaysSetting());
    }

    private function int(string $key): int
    {
        return (int) ($this->rules->all()[$key] ?? throw new \RuntimeException("Setting {$key} is missing."));
    }

    /**
     * @template T of array{event_date: string}
     *
     * @param  list<T>  $rows
     * @return list<T>
     */
    private static function sorted(array $rows): array
    {
        usort($rows, fn (array $a, array $b) => $a['event_date'] <=> $b['event_date']);   // stable: same-date rows keep their type order

        return $rows;
    }
}
