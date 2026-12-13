<?php

return [
    'ready_job_age' => [
        'degraded_seconds' => env('QUEUE_HEALTH_READY_JOB_AGE_DEGRADED_SECONDS', 300),
        'unhealthy_seconds' => env('QUEUE_HEALTH_READY_JOB_AGE_UNHEALTHY_SECONDS', 900),
    ],
    'ready_job_count' => [
        'degraded' => env('QUEUE_HEALTH_READY_JOB_COUNT_DEGRADED', 100),
        'unhealthy' => env('QUEUE_HEALTH_READY_JOB_COUNT_UNHEALTHY', 500),
    ],
];
