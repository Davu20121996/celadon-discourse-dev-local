<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Mock mode
    |--------------------------------------------------------------------------
    |
    | Mock mode lets the demo run without Zalo credentials. It is explicit,
    | disabled by default and refused in production (see AppServiceProvider).
    | Mock identities must never be used for real downstream SSO.
    |
    */

    'mock_mode' => (bool) env('BRIDGE_MOCK_MODE', false),

    'zalo' => [
        // Each channel has its own scope. A shared Zalo app can use one internal account.
        'web_app_scope' => env('ZALO_WEB_APP_SCOPE', 'zalo-web'),
        'miniapp_app_scope' => env('ZALO_MINIAPP_APP_SCOPE', 'zalo-miniapp'),
    ],

    'oauth' => [
        // How long an in-flight authorization transaction stays valid.
        'transaction_ttl' => (int) env('OAUTH_TRANSACTION_TTL', 600),
        // Allowed return paths after login. Never accept arbitrary URLs.
        'allowed_redirects' => ['/me', '/auth/discourse', '/auth/glpi'],
    ],

    'discourse' => [
        'secret' => env('DISCOURSE_CONNECT_SECRET'),
        'callback' => env('DISCOURSE_CONNECT_CALLBACK'),
        'require_authentik' => (bool) env('DISCOURSE_CONNECT_REQUIRE_AUTHENTIK', true),
        'provision_via_api' => env('DISCOURSE_MINIAPP_MODE', 'sso') === 'api',
        'use_native_oidc' => env('DISCOURSE_MINIAPP_MODE', 'sso') === 'oidc',
        'use_miniapp_zalo_session' => env('DISCOURSE_MINIAPP_MODE', 'sso') === 'zalo',
    ],

    'authentik' => [
        'client_id' => env('AUTHENTIK_OAUTH_CLIENT_ID'),
        'client_secret' => env('AUTHENTIK_OAUTH_CLIENT_SECRET'),
        'redirect_uri' => env('AUTHENTIK_OAUTH_REDIRECT_URI'),
        'private_key' => env('AUTHENTIK_OAUTH_PRIVATE_KEY'),
    ],

];
