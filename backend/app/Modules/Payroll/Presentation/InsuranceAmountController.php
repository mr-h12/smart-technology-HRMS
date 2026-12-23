<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Presentation;

use App\Modules\Employees\Application\EmployeeRules;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\InsuranceAmounts;
use App\Support\Http\ApiEnvelope;
use App\Support\Money\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The monthly insurance deduction per employee type. Payroll's permissions, no `.own` scope: a site manager is 403. */
final class InsuranceAmountController
{
    public function __construct(private readonly InsuranceAmounts $amounts) {}

    public function index(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, $this->amounts->all());
    }

    public function update(Request $request, string $type): JsonResponse
    {
        $d = $request->validate(['effective_from' => ['required', 'date_format:Y-m-d'], 'amount' => ['required', 'string', EmployeeRules::MONEY]]);
        $this->amounts->set(EmployeeType::from($type), $d['effective_from'], Decimal::of($d['amount'], 'amount'));

        return $this->index($request);
    }
}
