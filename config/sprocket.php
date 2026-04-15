<?php

return [
    'queue' => env('SPROCKET_QUEUE', 'default'),

    'connection' => env('SPROCKET_QUEUE_CONNECTION'),

    'retries' => [
        'max_attempts' => 3,
        'backoff' => [10, 60, 300],
    ],
];
