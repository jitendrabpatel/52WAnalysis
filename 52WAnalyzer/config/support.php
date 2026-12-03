<?php

/**
 * Customer complaint and feedback handling (Contact Us page and Admin > Support Desk).
 */
return [
    /*
    | Addresses that receive every new Contact Us request and every customer follow-up, as a
    | comma-separated list in .env. Used until an admin saves addresses in Admin > Support Desk,
    | which then take over. Customers' acknowledgement emails also use the first address as Reply-To.
    */
    'notification_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('SUPPORT_NOTIFICATION_EMAILS', ''))))),
];
