<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Domain;

/** Audit event names Payroll writes explicitly (PayrollPeriod and PayrollSnapshot are not Audited models). */
final class PayrollAuditEvents
{
    public const CLOSED = 'PAYROLL_PERIOD_CLOSED';

    public const WITHDRAWN = 'PAYROLL_PERIOD_WITHDRAWN';

    public const APPROVED = 'PAYROLL_PERIOD_APPROVED';

    public const REFUSED = 'PAYROLL_PERIOD_REFUSED';

    public const REOPENED = 'PAYROLL_PERIOD_REOPENED';

    public const PAYMENT_RECORDED = 'PAYROLL_PAYMENT_RECORDED';

    public const PAYMENT_CANCELLED = 'PAYROLL_PAYMENT_CANCELLED';
}
