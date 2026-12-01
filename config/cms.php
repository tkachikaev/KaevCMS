<?php

return [
    'theme' => env('CMS_THEME', 'default'),
    'themes_path' => base_path('themes'),
    'account_theme' => env('CMS_ACCOUNT_THEME', 'luxury'),
    'account_themes_path' => base_path('account-themes'),
    'installed_version_marker' => storage_path('app/kaevcms/installed-version.json'),
    'modules_path' => base_path('modules'),

    // Public documentation site; admin pages link to its pages by topic (see App\Support\Documentation).
    'docs' => [
        'base_url' => 'https://tkachikaev.github.io/KaevCMS-docs',
    ],

    'updates' => [
        'maximum_upload_kilobytes' => 524288,
        // Folder for packages placed through FTP or the file manager; null = storage/app/kaevcms/updates/incoming.
        'incoming_directory' => null,
        'maximum_archive_files' => 20000,
        'maximum_uncompressed_bytes' => 1073741824,
        'vds_agent_supported' => null,
        'vds_agent_recommended' => null,
    ],

    'modules' => [
        'runtime_retry_seconds' => 60,
        'migration_lock_seconds' => 300,
        'reserved_ids' => [
            'admin',
            'api',
            'core',
            'kaevcms',
            'modules',
            'system',
        ],
    ],

    'news' => [
        'uploads_path' => env('NEWS_UPLOADS_PATH', public_path('uploads')),
    ],

    'pages' => [
        'uploads_path' => env('PAGE_UPLOADS_PATH', public_path('uploads')),
    ],

    'settings' => [
        'uploads_path' => env('SETTINGS_UPLOADS_PATH', public_path('uploads')),
    ],

    'game_assets' => [
        'uploads_path' => public_path('uploads/game-assets'),
        'item_catalog_path' => resource_path('game-items'),
        'default_item_profile' => 'interlude',
    ],

    'account_avatars' => [
        'uploads_path' => public_path('uploads/account-avatars'),
    ],

    'site_defaults' => [
        'name' => env('SITE_NAME', env('APP_NAME', 'KaevCMS')),
        'description' => env('SITE_DESCRIPTION', 'Бесплатная open-source CMS для серверов Lineage II.'),
        'timezone' => env('APP_TIMEZONE', 'Europe/Moscow'),
        'admin_email' => env('SITE_ADMIN_EMAIL', ''),
        'footer_text' => env('SITE_FOOTER_TEXT', '© 2026 KaevCMS'),
        'show_public_online' => (bool) env('SITE_SHOW_PUBLIC_ONLINE', true),
        'translations' => [
            'ru' => [
                'name' => env('SITE_NAME_RU', env('SITE_NAME', env('APP_NAME', 'KaevCMS'))),
                'description' => env('SITE_DESCRIPTION_RU', env('SITE_DESCRIPTION', 'Бесплатная open-source CMS для серверов Lineage II.')),
                'footer_text' => env('SITE_FOOTER_TEXT_RU', env('SITE_FOOTER_TEXT', '© 2026 KaevCMS')),
            ],
            'en' => [
                'name' => env('SITE_NAME_EN', env('SITE_NAME', env('APP_NAME', 'KaevCMS'))),
                'description' => env('SITE_DESCRIPTION_EN', 'Free open-source CMS for Lineage II servers.'),
                'footer_text' => env('SITE_FOOTER_TEXT_EN', env('SITE_FOOTER_TEXT', '© 2026 KaevCMS')),
            ],
        ],
    ],

    'registration' => [
        'enabled' => (bool) env('REGISTRATION_ENABLED', false),
        'email_verification_required' => (bool) env('REGISTRATION_EMAIL_VERIFICATION', true),
    ],

    'public_auth' => [
        'login_ip_per_minute' => (int) env('PUBLIC_LOGIN_IP_PER_MINUTE', 10),
        'login_identity_per_hour' => (int) env('PUBLIC_LOGIN_IDENTITY_PER_HOUR', 20),
        'registration_ip_per_minute' => (int) env('PUBLIC_REGISTRATION_IP_PER_MINUTE', 5),
        'registration_identity_per_hour' => (int) env('PUBLIC_REGISTRATION_IDENTITY_PER_HOUR', 5),
        'password_email_ip_per_minute' => (int) env('PUBLIC_PASSWORD_EMAIL_IP_PER_MINUTE', 5),
        'password_email_identity_per_hour' => (int) env('PUBLIC_PASSWORD_EMAIL_IDENTITY_PER_HOUR', 3),
        'password_reset_ip_per_minute' => (int) env('PUBLIC_PASSWORD_RESET_IP_PER_MINUTE', 5),
        'password_reset_identity_per_hour' => (int) env('PUBLIC_PASSWORD_RESET_IDENTITY_PER_HOUR', 5),
    ],

    'testing' => [
        'browser_login_limit' => (int) env('BROWSER_TEST_LOGIN_LIMIT', 0),
    ],

    'admin' => [
        'login_max_attempts' => (int) env('ADMIN_LOGIN_MAX_ATTEMPTS', 5),
        'login_decay_seconds' => (int) env('ADMIN_LOGIN_DECAY_SECONDS', 60),
        'login_ip_max_attempts_per_minute' => (int) env('ADMIN_LOGIN_IP_MAX_ATTEMPTS_PER_MINUTE', 10),
        'login_ip_max_attempts_per_hour' => (int) env('ADMIN_LOGIN_IP_MAX_ATTEMPTS_PER_HOUR', 100),
        'login_log_retention_days' => (int) env('ADMIN_LOGIN_LOG_RETENTION_DAYS', 30),
        'two_factor_max_attempts_per_minute' => (int) env('ADMIN_2FA_MAX_ATTEMPTS_PER_MINUTE', 5),
        'two_factor_max_attempts_per_hour' => (int) env('ADMIN_2FA_MAX_ATTEMPTS_PER_HOUR', 20),
    ],

    'audit' => [
        'retention_days' => (int) env('AUDIT_LOG_RETENTION_DAYS', 90),
    ],

    'admin_notifications' => [
        'retention_days' => (int) env('ADMIN_NOTIFICATION_RETENTION_DAYS', 90),
        'minimum_free_bytes' => (int) env('ADMIN_NOTIFICATION_MINIMUM_FREE_BYTES', 1073741824),
        'minimum_free_percent' => (float) env('ADMIN_NOTIFICATION_MINIMUM_FREE_PERCENT', 5),
    ],

    'queue' => [
        'mail_delivery_retention_days' => 30,
        'failed_job_retention_days' => 90,
        'heartbeat_retention_days' => 30,
    ],

    'external_database' => [
        'tls_ca_directory' => env('EXTERNAL_DB_TLS_CA_DIRECTORY', storage_path('app/database-ca')),
        'connect_timeout_seconds' => (int) env('EXTERNAL_DB_CONNECT_TIMEOUT_SECONDS', 3),
        'query_timeout_ms' => (int) env('EXTERNAL_DB_QUERY_TIMEOUT_MS', 3000),
        // Network wait for any single response; ends a stalled connection instead of the
        // mysqlnd default of 24 hours. Row-lock waits end earlier on the server side so a
        // blocked write fails cleanly before the client gives up.
        'read_timeout_seconds' => (int) env('EXTERNAL_DB_READ_TIMEOUT_SECONDS', 20),
        'lock_wait_timeout_seconds' => (int) env('EXTERNAL_DB_LOCK_WAIT_TIMEOUT_SECONDS', 10),
        'unavailable_cooldown_seconds' => (int) env('EXTERNAL_DB_UNAVAILABLE_COOLDOWN_SECONDS', 30),
        'character_limit' => (int) env('EXTERNAL_DB_CHARACTER_LIMIT', 50),
    ],

    'game_account_creation' => [
        'processing_timeout_seconds' => 300,
    ],

    'server' => [
        'name' => env('GAME_SERVER_NAME', 'L2Server x1'),
        'chronicle' => env('GAME_CHRONICLE', 'High Five'),
        'rates' => env('GAME_RATES', 'x1'),
        'mode' => env('GAME_MODE', 'PvP'),
    ],

    'server_monitor' => [
        'refresh_interval_seconds' => (int) env('SERVER_MONITOR_REFRESH_INTERVAL_SECONDS', 60),
        'lock_seconds' => (int) env('SERVER_MONITOR_LOCK_SECONDS', 300),
        'port_timeout_seconds' => (float) env('SERVER_MONITOR_PORT_TIMEOUT_SECONDS', 1.0),
        'failure_threshold' => (int) env('SERVER_MONITOR_FAILURE_THRESHOLD', 3),
        'status_stale_seconds' => (int) env('SERVER_MONITOR_STATUS_STALE_SECONDS', 180),
        'online_stale_seconds' => (int) env('SERVER_MONITOR_ONLINE_STALE_SECONDS', 300),
    ],
];
