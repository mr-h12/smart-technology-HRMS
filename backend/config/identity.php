<?php

return [
    // Every try from one IP at one address, right or wrong; LoginWait adds the wait after 5 wrong passwords.
    'rate_limit' => [
        'login' => ['attempts' => 10, 'decay_minutes' => 1],
    ],
];
