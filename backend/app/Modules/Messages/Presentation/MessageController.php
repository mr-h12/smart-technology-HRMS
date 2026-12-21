<?php

declare(strict_types=1);

namespace App\Modules\Messages\Presentation;

use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Domain\Rbac\AuthorizationRefused;
use App\Modules\Identity\Presentation\RequestScope;
use App\Modules\Messages\Application\EmployeeMessages;
use App\Modules\Messages\Application\PayslipMessages;
use App\Modules\Messages\Domain\MessageKind;
use App\Support\Http\ApiEnvelope;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** HR's messages to employees: logged on the file and opened in WhatsApp through wa.me; the CEO reads the log. */
final class MessageController
{
    public function __construct(private readonly EmployeeMessages $messages, private readonly PayslipMessages $payslips) {}

    public function index(Request $request, string $employee): JsonResponse
    {
        return ApiEnvelope::single($request, ['items' => $this->messages->forEmployee($employee)]);
    }

    public function store(Request $request, string $employee): JsonResponse
    {
        $data = $request->validate(self::rules());

        return ApiEnvelope::single($request, $this->messages->send($employee, (string) $data['kind'], (string) $data['body']), 201);
    }

    public function group(Request $request): JsonResponse
    {
        // roles are data: a group send names any employees, so a holder below `all` scope (a site manager) is refused
        if (RequestScope::ownerId($request) !== null) {
            throw AuthorizationRefused::of('message.send');
        }
        $data = $request->validate([
            ...self::rules(),
            'employee_ids' => ['required', 'array', 'min:1', 'max:'.EmployeeMessages::MAX_GROUP],
            'employee_ids.*' => ['required', 'uuid', 'distinct'],
        ]);
        /** @var list<string> $ids */
        $ids = array_values($data['employee_ids']);

        return ApiEnvelope::single($request, $this->messages->sendGroup($ids, (string) $data['kind'], (string) $data['body']), 201);
    }

    /** The approved periods whose payslips can be sent. */
    public function payslipPeriods(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, ['items' => $this->payslips->periods()]);
    }

    /** One payslip message per employee of an approved period (owner 2026-12-16): HR only, so a holder below `all` scope on either permission is refused. */
    public function payslips(Request $request): JsonResponse
    {
        return $this->payslipSend($request, ['message.send', 'payroll.view'],
            fn (EmployeeType $group, string $start, string $key) => $this->payslips->send($group, $start, $key, (string) ($request->user()?->getAuthIdentifier() ?? throw new AuthenticationException)));
    }

    /** Payslips by email with the PDF (owner 2026-12-16): HR only, like the WhatsApp send, and the payslip issue permission. */
    public function payslipEmails(Request $request): JsonResponse
    {
        return $this->payslipSend($request, ['message.send', 'payroll.view', 'hr_forms.generate'],
            fn (EmployeeType $group, string $start, string $key) => $this->payslips->email($group, $start, $key, $request->user() ?? throw new AuthenticationException));
    }

    /**
     * @param  non-empty-list<string>  $abilities  every permission of the route, each needed at `all` scope
     * @param  callable(EmployeeType, string, string): array<string, mixed>  $send
     */
    private function payslipSend(Request $request, array $abilities, callable $send): JsonResponse
    {
        if (RequestScope::narrowestOwnerId($request, ...$abilities) !== null) {
            throw AuthorizationRefused::of($abilities[0]);
        }
        $data = $request->validate([
            'group' => ['required', Rule::enum(EmployeeType::class)], 'period_start' => ['required', 'date_format:Y-m-d'], 'idempotency_key' => ['required', 'uuid'],
        ]);
        try {
            $result = $send(EmployeeType::from((string) $data['group']), (string) $data['period_start'], (string) $data['idempotency_key']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['period_start' => __('messages.payslip_not_approved')]);
        }

        return ApiEnvelope::single($request, $result, 201);
    }

    /** @return array<string, list<mixed>> */
    private static function rules(): array
    {
        return ['kind' => ['required', Rule::enum(MessageKind::class)->except(MessageKind::Payslip)], 'body' => ['required', 'string', 'min:2', 'max:'.EmployeeMessages::MAX_BODY]];
    }
}
