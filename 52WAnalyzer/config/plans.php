<?php

/**
 * Subscription packages: the one place prices, report allowances and the feature comparison live. The
 * pricing page, the home page, checkout and the admin dashboard all read from here. Prices are in
 * rupees and exclude GST.
 *
 * SEBI: every plan sells data, analytics, tools and education. None sells recommendations, tips,
 * trade setups or target prices (that needs Research Analyst registration; see config/compliance.php),
 * and none includes raw data downloads.
 */
return [
    'trial_days' => 7,

    'gst_rate' => 0.18,

    // Company analysis reports a user may open in a calendar month. Re-opening one already opened that
    // month is free; the count resets on the 1st.
    'company_reports' => [
        'trial' => 3,
        'STARTER' => 5,
        'PRO' => 10,
        'ELITE' => 30,
    ],

    'plans' => [
        'STARTER' => [
            'name' => 'Starter',
            'tagline' => 'Daily market data and fund holdings at a glance',
            'monthly' => 500,
            'annual' => 4999,
            'annual_monthly_equivalent' => 417,
            'popular' => false,
            'highlights' => [
                'Daily 52-week highs, Volume Gainers and Re-Emergence',
                'MF Trends: what funds changed over the last 3 months',
                '5 company analysis reports a month',
                'Portfolio, watchlists, 360° stock view and risk calculator',
            ],
        ],
        'PRO' => [
            'name' => 'Investor',
            'tagline' => 'Deeper screening, fund-flow tracking and more company reports',
            'monthly' => 1000,
            'annual' => 9999,
            'annual_monthly_equivalent' => 833,
            'popular' => true,
            'highlights' => [
                'Everything in Starter',
                'Breakout Scanner with trend, volume and liquidity data',
                'Full 12-month MF Trends and the Fund Flow Tracker',
                '10 company analysis reports a month',
            ],
        ],
        'ELITE' => [
            'name' => 'Elite',
            'tagline' => 'Every tool, the deepest fund-flow analysis and the most reports',
            'monthly' => 2000,
            'annual' => 19999,
            'annual_monthly_equivalent' => 1667,
            'popular' => false,
            'highlights' => [
                'Everything in Investor',
                'Fund-house baskets, accumulation streaks and sector drill-downs',
                '30 company analysis reports a month',
                'Strategy simulator, most Simulation Lab credits, priority support',
            ],
        ],
    ],

    /*
     * The comparison on the pricing page: [label, Starter, Investor, Elite]. true / false shows a tick or
     * a cross; a string is shown after the label ("Company analysis reports: 5 a month").
     */
    'features' => [
        ['Daily 52-week high list (Momentum Dashboard)', true, true, true],
        ['Volume Gainers', true, true, true],
        ['Date Matrix', '7 days', '60 days', '60 days'],
        ['Re-Emergence', '5 sessions', '5 / 10 / 15 sessions', '5 / 10 / 15 sessions'],
        ['MF Trends: fund holding changes', 'last 3 months', '12 months, all filters', '12 months, all filters'],
        ['MF Trends: fund-house, scheme, holding-change and market-cap filters', false, true, true],
        ['Fund Flow Tracker: unusual activity, new entries & exits, sector shifts', false, true, true],
        ['Fund Flow Tracker: fund-house baskets, accumulation streaks, ownership breadth, sector drill-downs', false, false, true],
        ['Breakout Scanner (trend, volume & liquidity data)', false, true, true],
        ['Company analysis reports (financials, forensic checks, annual reports and calls)', '5 a month', '10 a month', '30 a month'],
        ['Portfolio manager, watchlists and 360° stock view', true, true, true],
        ['Risk & position-size calculator', true, true, true],
        ['Trade journal', '50 entries', 'unlimited', 'unlimited'],
        ['Strategy simulator (six models on past data)', false, false, true],
        ['Priority support', false, false, true],
    ],
];
