<?php

/*
 * SEBI compliance mode.
 *
 * "analytics": InvestingIQ is a data, screening and education platform that is not registered with
 * SEBI. Users never see recommendations, ratings, target prices, trade plans on current stocks or
 * track records; worked examples with trade plans use only data older than education_data_age_days.
 * The admin still sees everything, marked internal.
 *
 * "registered": the operator is a SEBI-registered Research Analyst. Recommendations are shown with
 * the mandatory disclosures, every one is kept in a permanent log, and clients complete KYC and
 * accept the terms before seeing them. Registered mode only takes effect once the registration
 * number is filled in.
 */
return [
    'mode' => env('COMPLIANCE_MODE', 'analytics'),

    // SEBI's education safe harbour: examples may use market data at least three months old.
    'education_data_age_days' => 90,

    'research_analyst' => [
        'name' => env('RA_NAME'),
        'registration_number' => env('RA_REGISTRATION_NUMBER'),
        'bse_enlistment_number' => env('RA_BSE_ENLISTMENT_NUMBER'),
        'registration_valid_until' => env('RA_REGISTRATION_VALID_UNTIL'),
        'address' => env('RA_ADDRESS'),
        'compliance_officer' => [
            'name' => env('RA_COMPLIANCE_OFFICER_NAME'),
            'email' => env('RA_COMPLIANCE_OFFICER_EMAIL'),
            'phone' => env('RA_COMPLIANCE_OFFICER_PHONE'),
        ],
        'grievance_email' => env('RA_GRIEVANCE_EMAIL'),
    ],

    'scores_url' => 'https://scores.sebi.gov.in',
    'odr_url' => 'https://smartodr.in',

    // Disclaimer text SEBI requires registered Research Analysts to show.
    'standard_disclaimer' => 'Registration granted by SEBI, enlistment with RAASB and certification from NISM in no way guarantee performance of the intermediary or provide any assurance of returns to investors. Investment in securities market are subject to market risks. Read all the related documents carefully before investing.',

    // Version of the client terms (Most Important Terms and Conditions) clients accept in registered mode.
    'client_terms_version' => '2026-11-29',
];
