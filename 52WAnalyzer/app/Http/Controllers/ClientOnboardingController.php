<?php

namespace App\Http\Controllers;

use App\Services\Compliance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Registered (SEBI Research Analyst) mode: client KYC and acceptance of the client terms (Most
 * Important Terms and Conditions). The PAN is stored encrypted; each acceptance is kept with time and IP.
 */
class ClientOnboardingController extends Controller
{
    public function show(Request $request, Compliance $compliance): View|RedirectResponse
    {
        if (! $compliance->isRegistered()) {
            return redirect()->route('dashboard');
        }

        return view('compliance.onboarding', [
            'return' => $this->safeReturn($request->query('return')),
            'termsVersion' => config('compliance.client_terms_version'),
            'researchAnalyst' => config('compliance.research_analyst'),
        ]);
    }

    public function store(Request $request, Compliance $compliance): RedirectResponse
    {
        abort_unless($compliance->isRegistered(), 404);

        $validated = $request->validate([
            'full_name' => ['required', 'string', 'max:120'],
            'pan' => ['required', 'string', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
            'date_of_birth' => ['required', 'date', 'before:-18 years'],
            'accept_terms' => ['accepted'],
            'acknowledge_ai' => ['accepted'],
            'return' => ['nullable', 'string', 'max:500'],
        ], [
            'pan.regex' => 'Enter a valid PAN, for example ABCDE1234F.',
            'date_of_birth.before' => 'Clients must be at least 18 years old.',
        ]);

        DB::table('client_agreements')->insert([
            'user_id' => $request->user()->id,
            'full_name' => $validated['full_name'],
            'pan' => Crypt::encryptString(strtoupper($validated['pan'])),
            'date_of_birth' => $validated['date_of_birth'],
            'terms_version' => config('compliance.client_terms_version'),
            'ai_use_acknowledged' => true,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 490, ''),
            'accepted_at' => now(),
        ]);

        return redirect($this->safeReturn($validated['return'] ?? null))->with('success', 'Thank you. Your client onboarding is complete.');
    }

    private function safeReturn(mixed $return): string
    {
        return is_string($return) && str_starts_with($return, '/') && ! str_starts_with($return, '//') ? $return : route('trading-engine.candidates');
    }
}
