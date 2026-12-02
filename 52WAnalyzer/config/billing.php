<?php

/**
 * Subscription billing. Plans and prices live in config/plans.php.
 *
 * Payments go through Razorpay Standard Checkout: the server creates the order, the customer pays in
 * Razorpay's window, and the plan is activated only after the payment signature is verified (and again
 * by Razorpay's signed webhook if the browser closes). Razorpay settles the money to the bank account
 * linked in your Razorpay dashboard on its normal settlement cycle.
 *
 * The keys are normally entered in Admin > Payments (stored encrypted); these .env values are a fallback.
 */
return [
    'razorpay' => [
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
        'api_url' => 'https://api.razorpay.com/v1',
        'timeout_seconds' => 20,
    ],

    // Days before a plan ends on which a renewal reminder email is sent.
    'reminder_days' => [7, 1],

    // Seller details printed on receipts / tax invoices. A GSTIN is needed for a valid GST tax invoice.
    'seller' => [
        'name' => env('BILLING_SELLER_NAME', 'InvestingIQ'),
        'address' => env('BILLING_SELLER_ADDRESS'),
        'gstin' => env('BILLING_SELLER_GSTIN'),
        'email' => env('BILLING_SELLER_EMAIL'),
        // GST service code (SAC) for the subscription, as advised by your accountant.
        'sac_code' => env('BILLING_SAC_CODE'),
    ],

    // Invoice numbers: PREFIX/26-27/00001, consecutive within each Indian financial year (April to March).
    'invoice_prefix' => env('BILLING_INVOICE_PREFIX', 'IQ'),
];
