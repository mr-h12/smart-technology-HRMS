<?php

return [
    'refusal' => [
        'leave_day_laborer' => 'Day laborers have no leave balance and cannot request leave.',
        'leave_overlap' => 'Another leave request of this employee covers some of these days.',
        'leave_no_days' => 'No day in this range counts as leave: weekly offs and official holidays are not counted.',
        'leave_crosses_year' => 'A leave request cannot cross December 31. File one request for each year.',
        'leave_too_long' => 'A leave request covers at most :max days.',
        'site_not_in_reach' => 'This employee is not in your reach on some of these dates.',
        'leave_days_blocked' => 'Requested days that already hold a work day or are in a locked period: :count.',
        'leave_days_replaced' => 'Requested days that already hold another leave type: :count. Tick "Replace these days", or change the day\'s type in attendance first.',
        'leave_cancel_blocked' => 'Leave days holding a note or an advance: :count. Change them in attendance first.',
        'leave_employee_has_open_requests' => 'This employee has open leave requests: :count. Cancel or decide them first.',
        'leave_year_before_first' => 'No carry-over or leave cash-out before :year.',
        'leave_year_closed' => 'The year-end balance of :year is closed. Reopen it with a reason first.',
        'leave_year_pending_cashouts' => 'Carry-overs and cash-outs waiting for the CEO: :count. Close the year once they are decided.',
        'leave_decision_locked' => 'This employee\'s carry-over or cash-out is approved, so the choice cannot change.',
        'leave_cashout_not_eligible' => 'A cash-out needs at least :years full years of service on December 31.',
        'leave_cashout_no_days' => 'This employee has no remaining balance to pay out.',
        'leave_cashout_no_day_value' => 'The leave day value for this employee\'s type is not set in the business rules.',
        'leave_cashout_own_request' => 'The person who asked for a carry-over or cash-out cannot approve it.',
        'leave_year_days_over_balance' => 'The days are more than the remaining balance (:max).',
        'leave_annual_short_notice' => 'Annual leave is requested at least :days days before it starts, and the casual balance is not enough to file it as casual.',
        'leave_sick_needs_document' => 'A sick leave cannot be approved before its medical document is uploaded.',
        'leave_document_not_sick' => 'A medical document goes on a sick leave request only.',
        'leave_document_type' => 'The medical document is a PDF or a picture (JPG, PNG or WebP).',
    ],
];
