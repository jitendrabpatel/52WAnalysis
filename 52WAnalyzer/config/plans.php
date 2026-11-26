<?php

/**
 * Subscription packages: the one place prices and headline benefits live. The pricing page, the home
 * page and checkout all read from here. Prices are in rupees and exclude GST.
 */
return [
    'trial_days' => 7,

    'gst_rate' => 0.18,

    'plans' => [
        'STARTER' => [
            'name' => 'Starter Trader',
            'tagline' => 'Market signals, fund insights and portfolio essentials',
            'monthly' => 999,
            'annual' => 7999,
            'annual_monthly_equivalent' => 666,
            'popular' => false,
            'highlights' => [
                'Daily 52-week-high stocks and Volume Gainers',
                'Mutual-fund holdings and trend analyser',
                'Portfolio manager with the 360° analyser (40 stocks tracked)',
                'Risk and position-size calculator, trade journal',
            ],
        ],
        'PRO' => [
            'name' => 'Pro Swing Trader',
            'tagline' => 'Historical research, fund analysis and active investing tools',
            'monthly' => 2499,
            'annual' => 19999,
            'annual_monthly_equivalent' => 1666,
            'popular' => true,
            'highlights' => [
                'Everything in Starter',
                '360° analyser tracks 60 stocks every day',
                'Trading engine: candidates, avoid list and 23 pattern scanners',
                'Historical downloads, 10 and 15 session re-emergence',
            ],
        ],
        'ELITE' => [
            'name' => 'Elite Algo Trader',
            'tagline' => 'The full toolkit, including simulations and live data triggers',
            'monthly' => 4999,
            'annual' => 39999,
            'annual_monthly_equivalent' => 3333,
            'popular' => false,
            'highlights' => [
                'Everything in Pro',
                '360° analyser tracks 80 stocks every day',
                'Six-model strategy simulator and Simulation Lab credits',
                'Intraday updates, batch journal ingestion, priority support',
            ],
        ],
    ],
];
