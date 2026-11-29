<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Terms of use: the full text, and recording each visitor's acceptance or refusal. Acceptance lasts
 * for the current visit (session) and signed-in user; everyone is asked again on their next visit.
 */
class TermsController extends Controller
{
    public const SESSION_KEY = 'terms_consent';

    public function show(): View
    {
        return view('terms', ['terms' => config('terms')]);
    }

    public function accept(Request $request): RedirectResponse
    {
        $request->validate(['agree' => ['accepted']], ['agree.accepted' => 'Please tick the box to confirm you have read and agree to the terms.']);
        $this->log($request, 'accepted');
        $request->session()->put(self::SESSION_KEY, self::marker($request->user()?->id));

        return redirect()->to($this->safeReturnUrl($request));
    }

    public function decline(Request $request): RedirectResponse
    {
        $this->log($request, 'declined');
        $request->session()->forget(self::SESSION_KEY);

        if (Auth::check()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()->route('home')->with('terms_declined', true);
    }

    /**
     * Whether this visit still needs to accept the current terms.
     */
    public static function needsConsent(Request $request): bool
    {
        return $request->hasSession() && $request->session()->get(self::SESSION_KEY) !== self::marker($request->user()?->id);
    }

    /**
     * @return array{version: string, user_id: int|null}
     */
    private static function marker(?int $userId): array
    {
        return ['version' => (string) config('terms.version'), 'user_id' => $userId];
    }

    private function log(Request $request, string $decision): void
    {
        DB::table('consent_logs')->insert([
            'user_id' => $request->user()?->id,
            'terms_version' => (string) config('terms.version'),
            'decision' => $decision,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            'session_hash' => hash('sha256', $request->session()->getId()),
            'created_at' => now(),
        ]);
    }

    /**
     * Back to the page the visitor was on, but only within this site.
     */
    private function safeReturnUrl(Request $request): string
    {
        $return = (string) $request->input('return', '');
        $isLocalPath = str_starts_with($return, '/') && ! str_starts_with($return, '//') && ! str_contains($return, '\\');
        $isSameSite = in_array(parse_url($return, PHP_URL_SCHEME), ['http', 'https'], true) && parse_url($return, PHP_URL_HOST) === $request->getHost();

        return $isLocalPath || $isSameSite ? $return : route('home');
    }
}
