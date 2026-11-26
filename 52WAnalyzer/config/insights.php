<?php

/**
 * How many portfolio stocks are kept up to date (daily scan, Refresh 360° and
 * live scans) for each plan. Every plan step adds 20 stocks. Holdings beyond
 * the limit stay in the portfolio; they are simply not scanned until the user
 * upgrades or swaps which stocks they track.
 *
 * Keys are the Feature Access user categories.
 */
return [
    'tracked_stock_limits' => [
        'free' => 20,
        'trial' => 40,
        'starter' => 40,
        'pro' => 60,
        'elite' => 80,
    ],

    /*
    | Admins are never limited by plan; this only bounds how much one scan does.
    */
    'admin_tracked_stock_limit' => 200,

    /*
    | The plan to suggest when a user hits their limit.
    */
    'upgrade_path' => [
        'free' => 'STARTER',
        'trial' => 'PRO',
        'starter' => 'PRO',
        'pro' => 'ELITE',
    ],
];
