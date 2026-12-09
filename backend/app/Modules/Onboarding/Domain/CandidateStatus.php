<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Domain;

/** Where a candidate's offer stands: offered, accepted or declined by the candidate, and hired once HR added them as an employee. */
enum CandidateStatus: string
{
    case Offered = 'offered';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Hired = 'hired';
}
