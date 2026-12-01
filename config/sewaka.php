<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Lokasi addon (padanan addons_path Odoo)
    |--------------------------------------------------------------------------
    | Setiap subfolder yang berisi addon.json dianggap sebuah addon.
    */
    'addons_paths' => array_filter(explode(',', (string) env('SEWAKA_ADDONS_PATHS', base_path('addons')))),

    /*
    | File cache daftar addon terpasang. Dibangun ulang setiap operasi addon.
    */
    'addons_cache' => (static function (): string {
        $path = (string) env('SEWAKA_ADDONS_CACHE', 'bootstrap/cache/sewaka-addons.php');

        return str_starts_with($path, '/') ? $path : base_path($path);
    })(),

    /*
    | Upload zip addon dari browser. Wajib false di produksi (keputusan K27).
    */
    'addon_upload' => (bool) env('SEWAKA_ADDON_UPLOAD', false),

    /*
    | Versi Core yang dipakai untuk mencocokkan field "sewaka" di addon.json.
    */
    'core_version' => '1.0.0',

    'outbox' => [
        'batch_size' => 100,
        'max_attempts' => 10,
        // detik: 10 dtk, 30 dtk, 2 mnt, 10 mnt, 1 jam, 6 jam, ...
        'backoff' => [10, 30, 120, 600, 3600, 21600],
        'retention_days' => 30,
    ],

    'idempotency' => [
        'ttl_hours' => 24,
        'lock_seconds' => 60,
    ],

    'numbering' => [
        'default_pattern' => '{HOTEL}-{DOC}-{YYYY}{MM}-{SEQ:5}',
        'default_reset' => 'monthly', // monthly | yearly | never
    ],

    'auth' => [
        'invitation_ttl_hours' => 72,
        'password_min_length' => 12,
        // Cek kata sandi bocor (HIBP, k-anonymity). Butuh akses internet keluar (keputusan K15).
        'check_breached_passwords' => (bool) env('SEWAKA_CHECK_BREACHED_PASSWORDS', false),
        'lockout' => ['account_attempts' => 5, 'ip_attempts' => 20, 'decay_seconds' => 900, 'lock_seconds' => 900],
        'mfa_token_ttl_seconds' => 300,
        'token_ttl_days' => 30,
        'step_up_minutes' => 15,
        'recovery_codes' => 10,
    ],
];
