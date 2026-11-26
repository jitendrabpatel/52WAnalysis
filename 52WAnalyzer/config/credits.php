<?php

/**
 * Simulation Lab credit economics. Every number a product owner may want to
 * tune lives here; nothing about pricing is hard-coded elsewhere.
 */
return [
    /*
    | Credits granted automatically, once per calendar month, by subscription tier.
    */
    'monthly_allowance' => [
        'STARTER' => 10,
        'PRO' => 40,
        'ELITE' => 150,
    ],

    /*
    | One-time credits for users on an active free trial.
    */
    'trial_grant' => 3,

    /*
    | Cost of one simulation run, in credits.
    */
    'cost' => [
        'base' => 2,
        'window' => [
            // Sessions in the tested date range => extra credits (highest matching row applies).
            ['over_sessions' => 30, 'credits' => 1],
            ['over_sessions' => 60, 'credits' => 2],
        ],
        'confluence_universe' => 1,
        'volume_filter' => 1,
        'reemergence_filter' => 1,
        'trailing_stop' => 1,
        // Optimizer sweeps: extra credits per started group of this many combinations.
        'sweep_combinations_per_credit' => 2,
    ],

    /*
    | Purchasable packs. The server always prices from this list, never from client input.
    */
    'packs' => [
        'starter-25' => ['credits' => 25, 'price' => 199, 'label' => 'Trial Pack'],
        'trader-100' => ['credits' => 100, 'price' => 699, 'label' => 'Trader Pack'],
        'quant-300' => ['credits' => 300, 'price' => 1799, 'label' => 'Quant Pack'],
    ],

    /*
    | Pretend-payments are only for local development and tests. Production must
    | stay false until a real gateway verifies payments before credits are issued.
    */
    'sandbox_payments' => (bool) env('CREDITS_SANDBOX_PAYMENTS', false),

    'limits' => [
        'max_sweep_combinations' => 20,
        'max_values_per_sweep_axis' => 4,
        'max_stored_trades' => 500,
    ],
];
