<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'zalo' => [
        'app_id' => env('ZALO_APP_ID'),
        'app_secret' => env('ZALO_APP_SECRET'),
        'miniapp_app_secret' => env('ZALO_MINIAPP_APP_SECRET'),
        'miniapp_app_id' => env('ZALO_MINIAPP_APP_ID'),
        'miniapp_webhook_key' => env('ZALO_MINIAPP_WEBHOOK_KEY'),
        'redirect_uri' => env('ZALO_REDIRECT_URI'),

        'auth_url' => env('ZALO_AUTH_URL', 'https://oauth.zaloapp.com/v4/permission'),
        'token_url' => env('ZALO_TOKEN_URL', 'https://oauth.zaloapp.com/v4/access_token'),
        'profile_url' => env('ZALO_PROFILE_URL', 'https://graph.zalo.me/v2.0/me'),
        'phone_url' => env('ZALO_PHONE_URL', 'https://graph.zalo.me/v2.0/me/info'),

        // The verified phone is fetched separately, when the user supplies a phone token.
        'fields' => env('ZALO_PROFILE_FIELDS', 'id,name'),

        'timeout' => (int) env('ZALO_HTTP_TIMEOUT', 8),
        'connect_timeout' => (int) env('ZALO_HTTP_CONNECT_TIMEOUT', 4),
    ],

    'discourse' => [
        'internal_url' => env('DISCOURSE_INTERNAL_URL', 'http://a6a_discourse_web:80'),
        'resident_group' => env('DISCOURSE_RESIDENT_GROUP', 'cu-dan'),
        'demo_category_id' => env('DISCOURSE_DEMO_CATEGORY_ID', '0'),
        'review_category_path' => env('DISCOURSE_MINIAPP_REVIEW_CATEGORY_PATH', ''),
        'review_api_key' => env('DISCOURSE_MINIAPP_REVIEW_API_KEY', ''),
        'review_api_username' => env('DISCOURSE_MINIAPP_REVIEW_API_USERNAME', 'miniapp-review-reader'),
        'base_url' => env('FORUM_BASE_URL'),
        'api_key' => env('DISCOURSE_API_KEY'),
        'api_username' => env('DISCOURSE_API_USERNAME'),
        'zalo_client_secret' => env('DISCOURSE_ZALO_CLIENT_SECRET'),
        'provisioning_api_key' => env('DISCOURSE_PROVISION_API_KEY'),
        'resident_api_key' => env('DISCOURSE_RESIDENT_API_KEY'),
        'interactions_api_key' => env('DISCOURSE_INTERACTIONS_API_KEY'),
        'min_comment_length' => max(1, min(5000, (int) env('DISCOURSE_MIN_COMMENT_LENGTH', 20))),
    ],

    'glpi' => [
        'base_url' => env('GLPI_BASE_URL'),
        'public_base_url' => env('GLPI_PUBLIC_BASE_URL'),
        'sso_url' => env('GLPI_SSO_URL'),
        'zalo_login_url' => env('GLPI_ZALO_LOGIN_URL'),
        'handoff_key' => env('GLPI_ZALO_HANDOFF_KEY'),
        'api_version' => env('GLPI_API_VERSION', 'v1'),
        'hl_version' => env('GLPI_HL_VERSION', '3.0'),
        'hl_profile_id' => env('GLPI_HL_PROFILE_ID', ''),
        'oauth_client_id' => env('GLPI_OAUTH_CLIENT_ID'),
        'oauth_client_secret' => env('GLPI_OAUTH_CLIENT_SECRET'),
        'oauth_username' => env('GLPI_OAUTH_USERNAME'),
        'oauth_password' => env('GLPI_OAUTH_PASSWORD'),
        'user_token' => env('GLPI_USER_TOKEN'),
        'app_token' => env('GLPI_APP_TOKEN'),
    ],

    'authentik' => [
        'base_url' => env('AUTHENTIK_BASE_URL'),
        'provision_users' => (bool) env('AUTHENTIK_PROVISION_USERS', false),
        'provision_token' => env('AUTHENTIK_PROVISION_TOKEN'),
        'web' => [
            'enabled' => (bool) env('AUTHENTIK_WEB_ENABLED', false),
            'slug' => env('AUTHENTIK_WEB_SLUG', 'zalo-web'),
            'client_id' => env('AUTHENTIK_WEB_CLIENT_ID'),
            'client_secret' => env('AUTHENTIK_WEB_CLIENT_SECRET'),
            'signing_key' => env('AUTHENTIK_WEB_SIGNING_KEY'),
        ],
    ],

];
