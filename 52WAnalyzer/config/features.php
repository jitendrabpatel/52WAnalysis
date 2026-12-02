<?php

/**
 * Catalog of switchable features. Admins change who can use each one from
 * Admin Panel > Feature Access; the "default" below only applies until an
 * admin overrides it.
 *
 * default levels: public (everyone), auth (any signed-in user), starter,
 * pro, elite (that plan and above; trials count as Pro), admin (admins only).
 *
 * To add a feature: add an entry here, protect its routes with
 * `->middleware('feature:your_key')` and (optionally) give its entry in
 * config/modules.php a matching 'feature' key. No other code changes.
 */
return [
    'catalog' => [
        'risk_calculator' => [
            'label' => 'Risk & Position Calculator',
            'description' => 'Position sizing and risk-reward calculator.',
            'group' => 'Market tools',
            'default' => 'public',
            'requires_login' => false,
        ],
        'momentum_dashboard' => [
            'label' => 'Momentum Dashboard',
            'description' => 'Daily 52-week-high list and momentum overview.',
            'group' => 'Market tools',
            'default' => 'starter',
        ],
        'volume_gainers' => [
            'label' => 'Volume Gainers',
            'description' => 'Volume-spurt hub with confidence mix.',
            'group' => 'Market tools',
            'default' => 'starter',
        ],
        'date_matrix' => [
            'label' => 'Date Matrix (7 days)',
            'description' => 'Calendar matrix of 52W-high and volume signals, 7-day lookback.',
            'group' => 'Market tools',
            'default' => 'starter',
        ],
        'date_matrix_extended' => [
            'label' => 'Date Matrix: up to 60 days',
            'description' => 'Extends the matrix lookback beyond 7 days.',
            'group' => 'Market tools',
            'default' => 'pro',
        ],
        're_emergence' => [
            'label' => 'Re-Emergence (5 sessions)',
            'description' => 'Stocks returning after 5+ quiet sessions.',
            'group' => 'Market tools',
            'default' => 'starter',
        ],
        're_emergence_extended' => [
            'label' => 'Re-Emergence: 10 / 15 sessions',
            'description' => 'Longer re-emergence gaps. Raw data downloads are not part of any plan.',
            'group' => 'Market tools',
            'default' => 'pro',
        ],
        'trading_engine' => [
            'label' => 'Breakout Scanner',
            'description' => 'Breakout screener with trend, volume and liquidity data, risk flags and chart patterns.',
            'group' => 'Research',
            'default' => 'pro',
        ],
        'strategy_simulator' => [
            'label' => 'Strategy Simulator',
            'description' => 'Six-model preset leaderboard and journal forward-testing.',
            'group' => 'Research',
            'default' => 'elite',
        ],
        'simulation_lab' => [
            'label' => 'Simulation Lab & Credits',
            'description' => 'Pay-per-run custom backtests funded by credits, plus the credits page.',
            'group' => 'Research',
            'default' => 'starter',
        ],
        'mutual_funds' => [
            'label' => 'MF Trends',
            'description' => 'Monthly mutual-fund holding changes. Elite only; if opened to another plan here, that plan sees the last three months without the advanced filters.',
            'group' => 'Funds',
            'default' => 'elite',
        ],
        'mutual_funds_full' => [
            'label' => 'MF Trends: 12 months and all filters',
            'description' => 'Up to 12 months of holding changes, plus fund-house, scheme, holding-change, market-cap and buying/selling filters.',
            'group' => 'Funds',
            'default' => 'elite',
        ],
        'fund_flow_signals' => [
            'label' => 'Fund Flow Tracker',
            'description' => 'Unusual buying and selling by funds, new entries and complete exits, sector shifts, and which schemes moved.',
            'group' => 'Funds',
            'default' => 'elite',
        ],
        'fund_flow_signals_advanced' => [
            'label' => 'Fund Flow Tracker: advanced views',
            'description' => 'Fund-house baskets, accumulation streaks, ownership breadth, sector drill-downs, passive funds and new listings.',
            'group' => 'Funds',
            'default' => 'elite',
        ],
        'portfolio' => [
            'label' => 'Portfolio Manager',
            'description' => 'Manual and CSV portfolio tracking.',
            'group' => 'Portfolio',
            'default' => 'auth',
        ],
        'watchlists' => [
            'label' => 'Watchlists',
            'description' => 'Personal stock watchlists.',
            'group' => 'Portfolio',
            'default' => 'auth',
        ],
        'portfolio_insights' => [
            'label' => '360° portfolio analyser',
            'description' => 'Trend, fund-house activity, large deals and news sentiment for tracked holdings, with a full report per stock. How many stocks are tracked depends on the plan (config/insights.php).',
            'group' => 'Portfolio',
            'default' => 'auth',
        ],
        'research_reports' => [
            'label' => 'Company analysis reports',
            'description' => '20-section company analysis per stock (financials, forensic checks, annual reports and calls, technicals), with a Word download. How many a month depends on the plan (config/plans.php).',
            'group' => 'Research',
            'default' => 'starter',
        ],
        'broker_sync' => [
            'label' => 'Broker portfolio sync',
            'description' => 'Connect a broker through its own secure login page and import holdings automatically. On hold for clients for now: admins only.',
            'group' => 'Portfolio',
            'default' => 'admin',
        ],
        'trade_journal' => [
            'label' => 'Trade Journal (50 logs)',
            'description' => 'Log and review trades, capped at 50 entries.',
            'group' => 'Portfolio',
            'default' => 'starter',
        ],
        'trade_journal_unlimited' => [
            'label' => 'Trade Journal: unlimited logs',
            'description' => 'Removes the 50-entry cap.',
            'group' => 'Portfolio',
            'default' => 'pro',
        ],
        'live_data_triggers' => [
            'label' => 'Live data updates & scraper triggers',
            'description' => 'Run NSE syncs, snapshots and cumulative intraday updates.',
            'group' => 'Data',
            'default' => 'elite',
        ],
    ],
];
