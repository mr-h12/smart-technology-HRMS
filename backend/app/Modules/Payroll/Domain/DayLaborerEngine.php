<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Domain;

use App\Modules\Attendance\Domain\DayRules;

/** A day laborer's line for one half-month period: calculations §4, lateness §0a. */
final class DayLaborerEngine
{
    /**
     * @param  list<DayInput>  $days
     * @param  array{bonus?: numeric-string|null, leave_cashout?: numeric-string|null, deduction?: numeric-string|null, advances?: numeric-string|null}  $entry  HR's inputs for the period and the advances the ledger deducts in it; blank = 0
     */
    public static function compute(array $days, Rates $r, array $entry): Line
    {
        $dayMinutes = Money::mul($r->dayHours, '60');   // the daily wage's minute divisor, 480 = 8 × 60
        $sum = self::parts(null);
        $dayLines = [];
        foreach ($days as $d) {
            [$parts, $flags] = self::day($d, $r, $dayMinutes);
            foreach ($parts as $c => $amount) {
                $sum[$c] = Money::add($sum[$c], $amount);
            }
            $dayCost = Money::sub(Money::sum($parts['wages'], $parts['allowance'], $parts['transport'], $parts['overtime']), $parts['lateness']);
            $dayLines[] = new DayLine($d->date, $d->siteId, array_map(Money::round6(...), $parts), Money::round6($dayCost), $flags);
        }

        // §4: net = Σ wage + Σ allowance + Σ transport + Σ OT + bonuses + leave cash-out − Σ lateness − advances − deductions (Line::net).
        return Line::computed([
            Component::Wages->value => $sum['wages'],
            Component::Allowance->value => $sum['allowance'],
            Component::Transport->value => $sum['transport'],
            Component::Overtime->value => $sum['overtime'],
            Component::Bonus->value => $entry['bonus'] ?? '0',
            // a leave cash-out of someone who became a day laborer (owner, 2026-12-18; calculations §7)
            Component::LeaveCashout->value => $entry['leave_cashout'] ?? '0',
            Component::Lateness->value => $sum['lateness'],
            Component::Advances->value => $entry['advances'] ?? '0',
            Component::Deduction->value => $entry['deduction'] ?? '0',
        ], $dayLines);
    }

    /**
     * Only a worked day earns (an open day too, without overtime: it has no departure yet). Leave, missing, future and
     * not-employed days earn nothing, as a day laborer has no paid leave (§4); the day's advance is deducted whatever the day.
     *
     * @param  numeric-string  $dayMinutes
     * @return array{array<string, numeric-string>, list<string>}
     */
    private static function day(DayInput $d, Rates $r, string $dayMinutes): array
    {
        if ($d->state !== 'work' && $d->state !== 'open') {
            return [self::parts($d->advance), $d->state === 'missing' ? ['missing'] : []];
        }

        $flags = $d->state === 'open' ? ['open_day'] : [];
        if ($d->wage === null) {
            $flags[] = 'no_wage';
        }
        // R25: leaving early is shown to HR, never deducted; read on the shift's timeline (§2c). An approved early-leave permission takes
        // its minutes out of the flag. A day with a departure and no arrival counts the departure as the arrival.
        if ($d->out !== null && $d->scheduledIn !== null && $d->scheduledOut !== null) {
            $early = DayRules::beforePermission(
                DayRules::shiftMinutes($d->scheduledIn, $d->scheduledOut, $d->in ?? $d->out, $d->out, $r->nightWindow)['early'], $d->scheduledOut, $d->leavePermittedFrom, $d->scheduledIn,
            );
            if ($early > 0) {
                $flags[] = 'early_departure:'.$early;
            }
        }

        $wage = $d->wage ?? '0';
        $ot = $d->state === 'open' ? 0 : $d->otMinutes;
        $chargeableLate = max(0, DayRules::afterPermission($d->lateMinutes, $d->scheduledIn, $d->permittedUntil) - $r->grace);

        return [[
            ...self::parts($d->advance),
            'wages' => $wage,
            'allowance' => $d->allowance,
            // A day laborer's day stores no transport portion (DayRules::FIELDS), so a worked day pays the fare in full (§4).
            'transport' => $d->fare,
            'overtime' => Money::div(Money::mul(Money::mul((string) $ot, $wage), $r->overtime), $dayMinutes),
            'lateness' => Money::div(Money::mul(Money::mul((string) $chargeableLate, $wage), $r->multiplier), $dayMinutes),
        ], $flags];
    }

    /**
     * A day's parts, keyed by Component value; zero but for the advance.
     *
     * @param  numeric-string|null  $advance
     * @return array{wages: numeric-string, allowance: numeric-string, transport: numeric-string, overtime: numeric-string, lateness: numeric-string, advances: numeric-string}
     */
    private static function parts(?string $advance): array
    {
        return ['wages' => '0', 'allowance' => '0', 'transport' => '0', 'overtime' => '0', 'lateness' => '0', 'advances' => $advance ?? '0'];
    }
}
