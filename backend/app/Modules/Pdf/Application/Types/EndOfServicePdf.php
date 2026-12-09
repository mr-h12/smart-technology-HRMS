<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Offboarding\Application\Offboardings;
use App\Modules\Offboarding\Domain\EndOfServiceBonus;
use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Localization\ArabicFormDate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * The company's «مكافأة نهاية الخدمة» (docs/templates/مكافأة نهاية الخدمة.docx), only once HR settled the case's bonus figure: the
 * service from the hire date to the last day, the last total wage and the bonus. The paper's working (half a month per full year)
 * prints only when HR kept the suggested figure; an edited figure prints alone. HR types the job title.
 */
final class EndOfServicePdf implements PdfDocument
{
    public const LIMITS = ['job_title' => 80];

    public function rules(): array
    {
        return ['job_title' => ['required', 'string', 'max:'.self::LIMITS['job_title']], 'paper_decision_date' => ['missing']];
    }

    public function normalise(array $fields): array
    {
        return $fields;
    }

    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
    {
        [$case, $employeeId, $employee] = OffboardingCase::load($subjectId, fn (stdClass $c) => $c->eos_amount !== null);
        $lastDay = (string) $case->last_day;
        $hire = substr((string) Employee::query()->withTrashed()->whereKey($employeeId)->value('hire_date'), 0, 10);
        $service = EndOfServiceBonus::service($hire, $lastDay);
        $wage = Offboardings::lastMonthlyWage($employeeId, $lastDay);
        $suggested = $wage === null ? null : EndOfServiceBonus::suggest($service['years'], $service['extra_days'], $wage);
        /** @var numeric-string $amount */
        $amount = (string) $case->eos_amount;

        return [$employeeId, [
            ...$employee, ...$fields,
            'offboarding_id' => $subjectId,
            'issued_on' => now('Africa/Cairo')->toDateString(),
            'hire_date' => $hire,
            'last_day' => $lastDay,
            'service' => $service,
            'last_wage' => $wage,
            'amount' => $amount,
            'suggested' => $suggested !== null && bccomp(bcround($suggested, 2), bcround($amount, 2), 2) === 0,   // HR keeps the suggestion as shown, to the piastre
        ]];
    }

    public function subjectColumn(): string
    {
        return 'snapshot->offboarding_id';
    }

    public function view(array $snapshot): array
    {
        $s = $snapshot['service'];
        $parts = array_filter([
            $s['years'] ? ($s['years'] === 1 ? 'سنة' : ($s['years'] === 2 ? 'سنتين' : $s['years'].' سنوات')) : null,
            $s['months'] ? $s['months'].' شهور' : null,
            $s['days'] ? $s['days'].' يوم' : null,
        ]);

        return ['pdf.end-of-service-bonus', [
            'title' => 'مكافأة نهاية الخدمة',
            'logo' => FilePdfAssets::asset('letterhead/logo.png', 'image/png'),
            'day' => ArabicFormDate::spaced($snapshot['issued_on']),
            'from' => ArabicFormDate::format($snapshot['hire_date'])['date'],
            'to' => ArabicFormDate::format($snapshot['last_day'])['date'],
            'length' => implode(' و', $parts) ?: 'أقل من يوم',
            'wageMonth' => substr(ArabicFormDate::format($snapshot['last_day'])['date'], 3),
            'wage' => $snapshot['last_wage'] === null ? null : bcround($snapshot['last_wage'], 2),
            'calc' => $snapshot['suggested'] && $snapshot['last_wage'] !== null
                ? ((int) ($s['extra_days'] ?? 0) > 0 ? '('.$s['years'].' + '.$s['extra_days'].' ÷ 365)' : (string) $s['years'])
                    .' × '.bcround(bcdiv($snapshot['last_wage'], '2', 6), 2).' = '.bcround($snapshot['amount'], 2) : null,
            'amount' => bcround($snapshot['amount'], 2),
        ]];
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
