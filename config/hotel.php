<?php

return [
    'api_url' => rtrim(env('HOTEL_API_URL', env('API_URL', '')), '/'),
    'api_key' => env('HOTEL_API_KEY', env('API_KEY', '')),

    /*
    | Hotel-time resource constraints from the brief.
    */
    'cleaners' => 2,
    'clean_minutes' => 30,
    'clean_deadline_hours' => 4,

    'repairers' => 1,
    'repair_minutes' => 45,
    'repair_deadline_hours' => 2,

    'message_reply_hours' => 2,
    'urgent_message_reply_minutes' => 30,
    'arrival_wait_minutes' => 30,

    /*
    | Hotel day window (hotel clock).
    */
    'day_start' => '06:00',
    'day_end' => '22:00',

    /*
    | Polling interval in real seconds while a day is running.
    */
    'poll_seconds' => (float) env('HOTEL_POLL_SECONDS', 2),
];
