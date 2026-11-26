<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;
use Symfony\Component\HttpFoundation\Response;

/**
 * The passkey package has already signed the user in by the time this runs; this makes a passkey
 * sign-in finish exactly like every other method (audit trail, daily data sync, portfolio scan).
 */
class PasskeyLoginResponse implements PasskeyLoginResponseContract
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        return app(LoginCompleter::class)->complete($request, $request->user(), 'passkey', alreadySignedIn: true);
    }
}
