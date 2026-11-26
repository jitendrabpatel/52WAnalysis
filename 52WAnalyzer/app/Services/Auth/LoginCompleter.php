<?php

namespace App\Services\Auth;

use App\Models\LoginEvent;
use App\Models\User;
use App\Services\Insights\DailyPortfolioScan;
use App\Services\SystemSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Everything that happens once somebody has proved who they are, whichever way they did it
 * (password, email or SMS code, Google or a passkey), so every route into the app behaves the same.
 */
class LoginCompleter
{
    public function __construct(
        private readonly SystemSyncService $sync,
        private readonly DailyPortfolioScan $scan,
    ) {}

    /**
     * Sign the user in and send them on. JSON callers (passkeys) get the address to go to.
     */
    public function complete(Request $request, User $user, string $method, bool $remember = false, bool $alreadySignedIn = false): Response
    {
        if (! $alreadySignedIn) {
            Auth::login($user, $remember);
            $request->session()->regenerate();
        }

        $user->forceFill(['last_login_at' => now()])->save();
        LoginEvent::query()->create([
            'user_id' => $user->id,
            'method' => $method,
            'successful' => true,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
        ]);

        $syncMessage = '';
        if ($this->sync->needsDailySyncToday()) {
            $result = $this->sync->executeGlobalSync('AUTO_FIRST_LOGIN', $user->id);
            if (! empty($result['success'])) {
                $syncMessage = ' • ⚡ Fresh NSE market data automatically synchronized for today!';
            }
        }

        $needsPhone = $this->needsPhoneVerification($user);
        $message = $needsPhone
            ? "Welcome, {$user->name}! Verify your mobile number to start your free trial."
            : "Welcome back, {$user->name}! Active Plan: ".($user->getTierBadge()['name'] ?? 'Free').$syncMessage;

        $target = $needsPhone ? route('phone.verify') : redirect()->intended(route('dashboard'))->getTargetUrl();
        $request->session()->flash('success', $message);

        $response = $request->wantsJson()
            ? new JsonResponse(['redirect' => $target])
            : new RedirectResponse($target);

        // Once a day, scan the stocks this user tracks (runs after the page is sent).
        if ($this->scan->startIfDue($user)) {
            $this->scan->closeConnection($response);
        }

        return $response;
    }

    /**
     * The free trial is a once-per-person gift, so it only starts after a mobile number is verified.
     */
    public function needsPhoneVerification(User $user): bool
    {
        return $user->phone_verified_at === null && $user->trial_ends_at === null && ! $user->isStarter() && ! $user->isAdmin();
    }
}
