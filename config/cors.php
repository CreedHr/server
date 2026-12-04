<?php

/*
| CORS for the standalone React SPA (client/). The SPA authenticates with Sanctum
| bearer tokens (Authorization header), so no cookies/credentials are needed.
| Set FRONTEND_URLS to a comma-separated list, e.g.
|   FRONTEND_URLS=http://localhost:5199,https://app.careercreed.com
*/

return [
    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'FRONTEND_URLS',
        'http://localhost:5199,http://127.0.0.1:5199,http://localhost:5173,http://127.0.0.1:5173'
    ))))),

    // Native apps send no Origin; this only opens the local dev ports used by the web builds
    // of the SPA and the Expo app (localhost:8081/8082/19006, any local port).
    'allowed_origins_patterns' => [
        '#^http://(localhost|127\.0\.0\.1|10\.0\.2\.2)(:\d+)?$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 3600,

    'supports_credentials' => false,
];
