<?php

return [
    'site_cost' => [
        'title' => 'Site labor cost',
        'matrix' => 'Sites × people',
        'month' => ':month — all groups',
        'period' => ':group — :start to :end',
        'included' => 'Included: :group :start to :end (:state)',
        'left_out' => 'Left out (not closed): :group :start to :end',
        'site' => 'Site',
        'days' => 'Days',
        'people' => 'People',
        'cost' => 'Cost',
        'person' => 'Name',
        'printed' => 'Printed',
        'empty' => 'No closed site cost in this choice.',
        'total' => 'Total',
        'unrecorded' => 'Unrecorded days',
        'unallocated' => 'Not allocated to a site',
        'group' => ['engineer' => 'Engineers', 'permanent_worker' => 'Permanent workers', 'day_laborer' => 'Day laborers'],
        'state' => ['open' => 'open', 'closed' => 'closed', 'approved' => 'approved'],
    ],
    'dashboard' => [
        'future_month' => 'A month that has not started cannot be shown.',
    ],
];
