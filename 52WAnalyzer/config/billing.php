<?php

/**
 * Subscription billing switches.
 */
return [
    /*
    | Sandbox payments activate a plan from the details the browser posts, with no real charge.
    | They exist only to try the checkout screens on a developer machine. NEVER enable in production:
    | anyone could give themselves any plan for free. Real payments will replace this.
    */
    'sandbox_payments' => (bool) env('BILLING_SANDBOX_PAYMENTS', false),
];
