<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Domain;

/** HR's decision at the end of the probation: keep the employee, extend the probation to a date, or end the employment. */
enum ProbationOutcome: string
{
    case Confirmed = 'confirmed';
    case Extended = 'extended';
    case Ended = 'ended';
}
