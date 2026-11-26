<?php

/**
 * Overrides for laravel/passkeys (fingerprint, face or screen-lock sign-in). The relying party and
 * allowed origin follow APP_URL, so passkeys created on one domain only work on that domain.
 */
return [
    'redirect' => '/dashboard',

    /*
    | Adding or removing a passkey needs the person to be signed in. A password confirmation step is
    | not used because accounts created with Google or a code have no password they know.
    */
    'management_middleware' => [],
];
