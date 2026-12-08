<?php

return [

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

    'maptiler' => [
        'key' => env('MAPTILER_KEY'),
        'style' => env('MAPTILER_STYLE', 'openstreetmap'),
    ],

    'heigit' => [
        // HeiGIT openrouteservice (https://openrouteservice.org)
        'key' => env('HEIGIT_ORS_KEY'),
        'base_url' => env('HEIGIT_ORS_URL', 'https://api.heigit.org/openrouteservice'),
        // rute:warmup berhenti kalau sisa kuota harian HeiGIT tinggal segini (sisanya untuk pengunjung)
        'warmup_sisakan' => (int) env('RUTE_WARMUP_SISAKAN', 200),
    ],

    'geoapify' => [
        // Geoapify: peta (map tiles) + hitung rute (Routing API) dalam satu key
        // https://myprojects.geoapify.com
        'key' => env('GEOAPIFY_KEY'),
        'map_style' => env('GEOAPIFY_MAP_STYLE', 'osm-carto'),
        // Jatah kredit harian paket Geoapify (gratis: 3.000). Geoapify tidak mengirim sisa kuota,
        // jadi geoapify:warmup menghitung sendiri pemakaiannya dari angka ini.
        'kredit_harian' => (int) env('GEOAPIFY_KREDIT_HARIAN', 3000),
        // geoapify:warmup berhenti kalau perkiraan sisa kredit hari ini tinggal segini (untuk pengunjung)
        'warmup_sisakan' => (int) env('GEOAPIFY_WARMUP_SISAKAN', 200),
    ],

    'stadia' => [
        // RISET Stadia Maps: peta (raster tiles) + hitung rute (Valhalla) dalam satu key
        // https://client.stadiamaps.com
        'key' => env('STADIA_KEY'),
        'map_style' => env('STADIA_MAP_STYLE', 'osm_bright'),
        // Jatah kredit per BULAN (gratis 200.000). 1 rute = 20 kredit, 1 tile peta = 1 kredit.
        'kredit_bulanan' => (int) env('STADIA_KREDIT_BULANAN', 200000),
        // Cache rute di Redis. DEFAULT MATI: syarat layanan Stadia melarang cache di server
        // (lihat docs/konsep-stadia.md). Nyalakan HANYA setelah ada izin tertulis dari Stadia.
        'cache' => (bool) env('STADIA_CACHE', false),
        // stadia:warmup berhenti kalau perkiraan sisa kredit BULAN INI tinggal segini (untuk tile peta & pengunjung)
        'warmup_sisakan' => (int) env('STADIA_WARMUP_SISAKAN', 30000),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
