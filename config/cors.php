<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_filter(array_map(
        'trim',
        explode(',', env('CORS_ALLOWED_ORIGINS', 'http://127.0.0.1:5173,http://localhost:5173,http://127.0.0.1:8100,http://localhost:8100,http://127.0.0.1:5174,http://localhost:5174,http://127.0.0.1:8201,http://localhost:8201,http://127.0.0.1:8202,http://localhost:8202,http://127.0.0.1:8203,http://localhost:8203,http://10.20.10.70:5173,http://10.20.10.70:5174,http://10.20.10.70:5175,http://10.20.10.70:5177',))
    )),

    'allowed_origins_patterns' => [
        '#^http://(127\.0\.0\.1|localhost):82\d{2}$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Disposition'],

    'max_age' => 0,

    'supports_credentials' => false,
];
