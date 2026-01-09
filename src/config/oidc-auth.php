<?php

return [

    /*
    |--------------------------------------------------------------------------
    | IAM Server Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for connecting to the Keycloak-compatible IAM server.
    | These settings are used for OAuth2/OIDC authentication.
    |
    */

    'base_url' => env('OIDC_BASE_URL', env('IAM_BASE_URL', 'http://localhost:8000')),

    'realm' => env('OIDC_REALM', env('IAM_REALM', 'master')),

    'client_id' => env('OIDC_CLIENT_ID', env('IAM_CLIENT_ID')),

    'client_secret' => env('OIDC_CLIENT_SECRET', env('IAM_CLIENT_SECRET')),

    'redirect_uri' => env('OIDC_REDIRECT_URI', env('IAM_REDIRECT_URI', '/oidc/callback')),

    'post_logout_redirect_uri' => env('OIDC_POST_LOGOUT_REDIRECT_URI', env('IAM_POST_LOGOUT_REDIRECT_URI', '/')),

    'scope' => env('OIDC_SCOPE', env('IAM_SCOPE', 'openid profile email')),

    /*
    |--------------------------------------------------------------------------
    | Token Validation
    |--------------------------------------------------------------------------
    |
    | Settings for validating tokens from the IAM server.
    |
    */

    'validate_issuer' => env('OIDC_VALIDATE_ISSUER', env('IAM_VALIDATE_ISSUER', true)),

    'validate_audience' => env('OIDC_VALIDATE_AUDIENCE', env('IAM_VALIDATE_AUDIENCE', true)),

    'cache_discovery' => env('OIDC_CACHE_DISCOVERY', env('IAM_CACHE_DISCOVERY', true)),

    'cache_discovery_ttl' => env('OIDC_CACHE_DISCOVERY_TTL', env('IAM_CACHE_DISCOVERY_TTL', 3600)),

    /*
    |--------------------------------------------------------------------------
    | Package Configuration
    |--------------------------------------------------------------------------
    |
    | Settings specific to this package.
    |
    */

    // Enable/disable package routes
    'enable_routes' => env('OIDC_ENABLE_ROUTES', true),

    // Route prefix for OIDC endpoints
    'route_prefix' => env('OIDC_ROUTE_PREFIX', 'oidc'),

    // Middleware to apply to OIDC routes
    'middleware' => env('OIDC_MIDDLEWARE', 'web') ? explode(',', env('OIDC_MIDDLEWARE', 'web')) : ['web'],

    // User model class
    'user_model' => env('OIDC_USER_MODEL', \App\Models\User::class),

    // Redirect route after successful login
    'redirect_after_login' => env('OIDC_REDIRECT_AFTER_LOGIN', 'dashboard'),

    // Redirect route after logout
    'redirect_after_logout' => env('OIDC_REDIRECT_AFTER_LOGOUT', '/'),

    // Field name in users table for OIDC subject identifier
    'oidc_sub_field' => env('OIDC_SUB_FIELD', 'oidc_sub'),

];