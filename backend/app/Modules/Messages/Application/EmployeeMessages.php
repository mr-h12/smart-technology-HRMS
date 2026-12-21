<?php

declare(strict_types=1);

namespace App\Modules\Messages\Application;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Messages\Domain\MessageKind;
use App\Modules\Messages\Domain\WhatsAppLink;
use App\Modules\Messages\Infrastructure\Eloquent\EmployeeMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The HR communication center (Release 3 item 3): HR writes a message, the system logs it on the employee's file and answers the
 * wa.me link that opens the chat with the text filled in. A group send logs one message per employee with a mobile number and
 * answers each link, for HR to open in turn or to paste into a WhatsApp broadcast list. «{الاسم}» in the text becomes each name.
 */
final class EmployeeMessages
{
    public const NAME = '{الاسم}';

    public const MAX_BODY = 2000;

    public const MAX_GROUP = 300;

    /** @return list<array<string, mixed>> newest first */
    public function forEmployee(string $employeeId): array
    {
        return array_values(EmployeeMessage::where('employee_id', $employeeId)->with('creator:id,name')->orderByDesc('created_at')->orderByDesc('id')->get()
            ->map(fn (EmployeeMessage $m) => self::row($m))->all());
    }

    /** @return array<string, mixed> the logged message with its wa.me link */
    public function send(string $employeeId, string $kind, string $body): array
    {
        $employee = Employee::findOrFail($employeeId, ['id', 'name_ar', 'phone']);
        if (! filled($employee->phone)) {
            throw ValidationException::withMessages(['employee_id' => __('messages.no_phone')]);
        }

        return self::sent($this->log($employee, $kind, $body, null));
    }

    /**
     * @param  list<string>  $employeeIds
     * @return array{batch_id: string, sent: list<array<string, mixed>>, skipped: list<array{id: string, name_ar: string}>}
     */
    public function sendGroup(array $employeeIds, string $kind, string $body): array
    {
        return DB::transaction(function () use ($employeeIds, $kind, $body): array {
            $batch = (string) Str::uuid7();
            $employees = Employee::whereIn('id', $employeeIds)->orderBy('code')->get(['id', 'name_ar', 'phone', 'termination_date']);
            if ($employees->count() !== count(array_unique($employeeIds))) {
                throw ValidationException::withMessages(['employee_ids' => __('messages.unknown_employee')]);
            }
            $sent = $skipped = [];
            foreach ($employees as $e) {
                if (! filled($e->phone) || Employee::isArchived($e->termination_date)) {
                    $skipped[] = ['id' => (string) $e->id, 'name_ar' => (string) $e->name_ar];

                    continue;
                }
                $sent[] = self::sent($this->log($e, $kind, $body, $batch));
            }

            return ['batch_id' => $batch, 'sent' => $sent, 'skipped' => $skipped];
        });
    }

    /**
     * Logs one prepared message per employee under one batch, each with its own text (the payslips), and answers each wa.me link.
     *
     * @param  list<array{employee: Employee, body: string}>  $messages
     * @param  string  $batch  the batch id, from the request's idempotency key
     * @return array{batch_id: string, sent: list<array<string, mixed>>}
     */
    public function logEach(array $messages, string $kind, string $batch): array
    {

        return ['batch_id' => $batch, 'sent' => array_map(fn (array $m) => self::sent($this->log($m['employee'], $kind, $m['body'], $batch)), $messages)];
    }

    /**
     * Logs one payslip email per employee under one batch, queued, and queues each send (it waits for its PDF to render).
     *
     * @param  list<array{employee: Employee, body: string, export_id: string}>  $emails
     * @return array{batch_id: string, sent: list<array<string, mixed>>}
     */
    public function logEmails(array $emails, string $batch): array
    {
        $sent = [];
        foreach ($emails as $m) {
            $e = $m['employee'];
            $row = EmployeeMessage::create([
                'employee_id' => $e->id, 'kind' => MessageKind::Payslip->value, 'channel' => 'email', 'email' => (string) $e->email,
                'body' => $m['body'], 'batch_id' => $batch, 'status' => 'queued', 'export_id' => $m['export_id'],
            ])->setRelation('employee', $e)->load('creator:id,name');
            Bus::dispatch(new SendPayslipEmail((string) $row->id));
            $sent[] = [...self::row($row), 'name_ar' => $e->name_ar];
        }

        return ['batch_id' => $batch, 'sent' => $sent];
    }

    private function log(Employee $e, string $kind, string $body, ?string $batch): EmployeeMessage
    {
        return EmployeeMessage::create([
            'employee_id' => $e->id, 'kind' => $kind, 'channel' => 'whatsapp', 'phone' => (string) $e->phone,
            'body' => str_replace(self::NAME, (string) $e->name_ar, $body), 'batch_id' => $batch,
        ])->setRelation('employee', $e)->load('creator:id,name');
    }

    /**
     * The messages of one batch as its send answered them (a replayed request gets them back).
     *
     * @return list<array<string, mixed>>
     */
    public function batch(string $batch): array
    {
        return array_values(EmployeeMessage::with(['employee:id,name_ar', 'creator:id,name'])->where('batch_id', $batch)->orderBy('id')->get()
            ->map(fn (EmployeeMessage $m) => $m->channel === 'whatsapp' ? self::sent($m) : [...self::row($m), 'name_ar' => $m->employee?->name_ar])->all());
    }

    /** @return array<string, mixed> */
    private static function sent(EmployeeMessage $m): array
    {
        return [...self::row($m), 'name_ar' => $m->employee?->name_ar, 'wa_url' => WhatsAppLink::to((string) $m->phone, (string) $m->body)];
    }

    /** @return array<string, mixed> */
    private static function row(EmployeeMessage $m): array
    {
        return [
            'id' => $m->id, 'employee_id' => $m->employee_id, 'kind' => $m->kind, 'channel' => $m->channel, 'phone' => $m->phone, 'email' => $m->email,
            'status' => $m->status, 'failure' => $m->failure, 'body' => $m->body,
            'batch_id' => $m->batch_id, 'sent_at' => Carbon::parse((string) $m->getAttribute('created_at'))->toIso8601String(), 'sent_by' => $m->creator?->name,
        ];
    }
}
