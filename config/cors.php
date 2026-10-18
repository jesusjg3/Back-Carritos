<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | El panel administrativo es una aplicación web independiente de la API.
    | La autenticación usa el header Authorization (JWT), por lo que no se
    | requieren credenciales de cookie.
    |
    */

    'paths' => ['api/*', 'broadcasting/auth'],

    'allowed_methods' => ['*'],

    // Se puede restringir en cada entorno con CORS_ALLOWED_ORIGINS, separado
    // por comas. '*' permite la configuración local sin bloquear el preflight.
    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', env('CORS_ALLOWED_ORIGINS', '*'))
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,
];
