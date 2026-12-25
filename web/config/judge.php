<?php

declare(strict_types=1);

return [
    // JSON Schemas of the PHP↔Rust messages (mounted from the repository's contracts/ in development).
    'contracts_dir' => env('CONTRACTS_DIR', '/contracts'),

    // Language ids must match judge/languages/*.toml (the runner refuses anything else).
    'languages' => [
        'cpp20-gcc' => 'C++20 (GCC 14.2)',
        'python3' => 'Python 3.13',
    ],
    'submissions_per_minute' => (int) env('SUBMISSIONS_PER_MINUTE', 6),
    // Practice submissions are refused with 503 above this consumer-group lag (submission-flow.md).
    'practice_max_lag' => (int) env('PRACTICE_MAX_LAG', 500),
    // Contest submissions are refused only far later: practice is throttled first (brief §5.3).
    'contest_max_lag' => (int) env('CONTEST_MAX_LAG', 5000),
    's3' => [
        'endpoint' => env('S3_ENDPOINT', 'http://garage:3900'),
        'region' => env('S3_REGION', 'garage'),
        'bucket' => env('S3_BUCKET', 'tarazy-tests'),
        'key_id' => env('S3_WEB_KEY_ID', ''),
        'secret' => env('S3_WEB_SECRET', ''),
    ],
];
