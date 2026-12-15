<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Domain;

/**
 * A candidate's stage (recruitment, owner 2026-12-15): applied → interview → offered → accepted → hired, forward only, applied may skip
 * the interview; rejected «مرفوض منّا» or declined «اعتذر» from any open stage, with a reason; a closed candidate reopens at applied.
 * Hired goes through «تعيين» only, from accepted.
 */
enum CandidateStatus: string
{
    case Applied = 'applied';
    case Interview = 'interview';
    case Offered = 'offered';
    case Accepted = 'accepted';
    case Hired = 'hired';
    case Rejected = 'rejected';
    case Declined = 'declined';

    /**
     * The stages a move (not «تعيين») may reach from this one.
     *
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::Applied => [self::Interview, self::Offered, self::Rejected, self::Declined],
            self::Interview => [self::Offered, self::Rejected, self::Declined],
            self::Offered => [self::Accepted, self::Rejected, self::Declined],
            self::Accepted => [self::Rejected, self::Declined],
            self::Rejected, self::Declined => [self::Applied],
            self::Hired => [],
        };
    }

    public function closed(): bool
    {
        return $this === self::Rejected || $this === self::Declined;
    }

    /** From the offer on, the offer fields (salary, start date, reply-by) are kept and the «خطاب قبول توظيف» prints. */
    public function hasOffer(): bool
    {
        return in_array($this, [self::Offered, self::Accepted, self::Hired], true);
    }
}
