<?php

return [

    // Notifikasi push portal anggota (Web Push, tanpa Firebase). Kosong = nonaktif. Buat kunci: php artisan push:vapid
    'webpush' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', env('APP_URL')),
    ],

    // Notifikasi realtime app Android (Firebase). Isi: base64 berkas private key. Kosong = app memeriksa berkala.
    'fcm' => ['credentials' => env('FCM_CREDENTIALS_BASE64')],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    // Login dengan Google (opsional, aktif bila client id & secret diisi). Hanya untuk akun yang sudah ada.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        // Batasi ke satu domain Google Workspace (mis. kampus.ac.id). Kosong = semua akun Google.
        'allowed_domain' => env('GOOGLE_ALLOWED_DOMAIN'),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
