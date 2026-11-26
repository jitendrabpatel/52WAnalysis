<?php

use App\Services\Brokers\AngelOneProvider;
use App\Services\Brokers\DhanProvider;
use App\Services\Brokers\FyersProvider;
use App\Services\Brokers\UpstoxProvider;
use App\Services\Brokers\ZerodhaKiteProvider;

/**
 * Broker integrations. Each provider needs an API app registered by YOU with
 * the broker (developer console); users then log in on the broker's own site
 * and this app only receives a short-lived token. Users' broker passwords are
 * never seen or stored.
 *
 * Register this redirect URL with each broker (also shown to admins on the
 * Portfolio page):  {APP_URL}/brokers/{provider}/callback
 */
return [
    /*
    | Public base URL used to build the redirect URL registered with brokers.
    | Leave empty to use APP_URL. Must match the registered URL exactly.
    */
    'redirect_base_url' => env('BROKER_REDIRECT_BASE_URL'),

    'providers' => [
        'zerodha' => [
            'label' => 'Zerodha (Kite Connect)',
            'class' => ZerodhaKiteProvider::class,
            'api_key' => env('ZERODHA_API_KEY'),
            'api_secret' => env('ZERODHA_API_SECRET'),
            'console_url' => 'https://developers.kite.trade/apps',
            'login_hint' => 'You will log in with your Kite user ID, password and 2-factor code.',
            'env_keys' => ['ZERODHA_API_KEY', 'ZERODHA_API_SECRET'],
        ],
        'upstox' => [
            'label' => 'Upstox',
            'class' => UpstoxProvider::class,
            'client_id' => env('UPSTOX_CLIENT_ID'),
            'client_secret' => env('UPSTOX_CLIENT_SECRET'),
            'console_url' => 'https://account.upstox.com/developer/apps',
            'login_hint' => 'You will log in with your Upstox mobile number and PIN or OTP.',
            'env_keys' => ['UPSTOX_CLIENT_ID', 'UPSTOX_CLIENT_SECRET'],
        ],
        'fyers' => [
            'label' => 'Fyers',
            'class' => FyersProvider::class,
            'app_id' => env('FYERS_APP_ID'),
            'app_secret' => env('FYERS_APP_SECRET'),
            // The documentation names the calls but not their URLs; override if Fyers moves them.
            'api_url' => env('FYERS_API_URL', 'https://api-t1.fyers.in/api/v3'),
            'console_url' => 'https://myapi.fyers.in/dashboard',
            'login_hint' => 'You will log in with your Fyers client ID, PIN and 2-factor code.',
            'env_keys' => ['FYERS_APP_ID', 'FYERS_APP_SECRET'],
        ],
        'angelone' => [
            'label' => 'Angel One (SmartAPI)',
            'class' => AngelOneProvider::class,
            'api_key' => env('ANGELONE_API_KEY'),
            // Publisher Login and the API host; override if Angel One moves them.
            'login_url' => env('ANGELONE_LOGIN_URL', 'https://smartapi.angelone.in/publisher-login'),
            'api_url' => env('ANGELONE_API_URL', 'https://apiconnect.angelone.in'),
            // Angel One requires these headers on every call; use this server's public IP.
            'client_local_ip' => env('ANGELONE_CLIENT_LOCAL_IP', '127.0.0.1'),
            'client_public_ip' => env('ANGELONE_CLIENT_PUBLIC_IP', '127.0.0.1'),
            'mac_address' => env('ANGELONE_MAC_ADDRESS', '00:00:00:00:00:00'),
            // Administrator-only sign-in to the owner's own account (no redirect): client code, PIN and TOTP secret.
            'direct' => [
                'api_key' => env('ANGELONE_DIRECT_API_KEY'),
                'client_code' => env('ANGELONE_CLIENT_CODE'),
                'pin' => env('ANGELONE_PIN'),
                'totp_secret' => env('ANGELONE_TOTP_SECRET'),
            ],
            'console_url' => 'https://smartapi.angelone.in/apps',
            'login_hint' => 'You will log in with your Angel One client code, PIN and TOTP.',
            'env_keys' => ['ANGELONE_API_KEY'],
        ],
        'dhan' => [
            'label' => 'Dhan',
            'class' => DhanProvider::class,
            'partner_id' => env('DHAN_PARTNER_ID'),
            'partner_secret' => env('DHAN_PARTNER_SECRET'),
            'console_url' => 'https://dhanhq.co/trading-apis',
            'login_hint' => 'You will log in with your Dhan client ID, PIN and OTP.',
            'env_keys' => ['DHAN_PARTNER_ID', 'DHAN_PARTNER_SECRET'],
            'admin_note' => 'Dhan lets only approved partners connect other people\'s accounts: apply for partner access first, then register the redirect URL with them.',
        ],
    ],

    'http' => [
        'timeout_seconds' => 20,
    ],

    /*
    | Minutes a started login stays valid before its state token is rejected.
    */
    'login_state_ttl_minutes' => 10,
];
