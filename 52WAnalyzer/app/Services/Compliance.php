<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The single place that decides what SEBI's rules allow the app to show (see config/compliance.php).
 *
 * Analytics mode: users get data and tools only; recommendations, ratings, target prices, trade plans
 * on current stocks and track records are for the admin (internal) and for education examples on data
 * older than three months. Registered mode: recommendations go to onboarded clients, with disclosures,
 * and each one is logged permanently.
 */
class Compliance
{
    public const HOLDINGS_SETTING = 'compliance.ra_holdings';

    public function isRegistered(): bool
    {
        return config('compliance.mode') === 'registered' && filled(config('compliance.research_analyst.registration_number'));
    }

    /**
     * Whether recommendations (ratings, targets, trade plans, track records) may be shown to this user now.
     * In registered mode a client must first complete onboarding; see needsOnboarding().
     */
    public function mayShowRecommendations(?User $user): bool
    {
        if ($user?->isAdmin()) {
            return true;
        }

        return $this->isRegistered() && $user !== null && ! $this->needsOnboarding($user);
    }

    /**
     * True when the admin sees recommendations that users of this mode do not (shown marked "internal").
     */
    public function isInternalView(?User $user): bool
    {
        return (bool) $user?->isAdmin() && ! $this->isRegistered();
    }

    public function needsOnboarding(?User $user): bool
    {
        if (! $this->isRegistered() || $user === null || $user->isAdmin()) {
            return false;
        }

        return ! DB::table('client_agreements')
            ->where('user_id', $user->id)
            ->where('terms_version', config('compliance.client_terms_version'))
            ->exists();
    }

    /**
     * SEBI's education safe harbour: examples may use market data at least three months old.
     */
    public function isEducationDate(string $date): bool
    {
        return Carbon::parse($date)->lte(now()->subDays((int) config('compliance.education_data_age_days', 90))->endOfDay());
    }

    /**
     * Symbols the Research Analyst (or associates) hold, which must be disclosed with any recommendation on them.
     *
     * @return array<int, string>
     */
    public function heldSymbols(): array
    {
        return array_values(array_filter((array) AppSetting::get(self::HOLDINGS_SETTING, [])));
    }

    /**
     * @param  array<int, string>  $symbols
     */
    public function setHeldSymbols(array $symbols): void
    {
        $clean = array_values(array_unique(array_filter(array_map(fn (string $symbol): string => strtoupper(trim($symbol)), $symbols))));
        AppSetting::set(self::HOLDINGS_SETTING, $clean, 'Stocks the Research Analyst holds, disclosed with recommendations on them');
    }

    /**
     * The Research Analyst disclosures as plain text lines (for the Word report; the page uses the
     * compliance.ra-disclosure component with the same content).
     *
     * @param  array<int, string>  $symbols
     * @return array<int, string>
     */
    public function disclosureLines(array $symbols): array
    {
        $ra = config('compliance.research_analyst');
        $held = array_values(array_intersect(array_map('strtoupper', $symbols), $this->heldSymbols()));

        return array_values(array_filter([
            trim(implode(' · ', array_filter([$ra['name'], 'SEBI Registered Research Analyst', 'Reg. No. '.$ra['registration_number'], $ra['bse_enlistment_number'] ? 'BSE Enlistment No. '.$ra['bse_enlistment_number'] : null, $ra['registration_valid_until'] ? 'Valid until '.$ra['registration_valid_until'] : null]))),
            $ra['address'] ?: null,
            'Compliance officer: '.implode(' · ', array_filter([$ra['compliance_officer']['name'], $ra['compliance_officer']['email'], $ra['compliance_officer']['phone']])).($ra['grievance_email'] ? ' · Grievances: '.$ra['grievance_email'] : ''),
            'Not resolved? Complain on SEBI SCORES ('.config('compliance.scores_url').') or through online dispute resolution ('.config('compliance.odr_url').').',
            'Holdings: '.($held === [] ? 'the Research Analyst and associates hold no position in the securities covered.' : 'the Research Analyst or associates hold a position in '.implode(', ', $held).'.'),
            'Use of AI: parts of this research are prepared with AI tools (language models and rule-based calculations) and reviewed under the Research Analyst’s responsibility. Past performance is not indicative of future results.',
            config('compliance.standard_disclaimer'),
        ]));
    }

    /**
     * Keep a permanent record of a recommendation shown to clients (registered mode only). The same
     * recommendation (kind, stock, reference such as the signal date) is recorded once.
     *
     * @param  array<string, mixed>  $payload
     */
    public function logRecommendation(string $kind, int $stockId, string $reference, array $payload): void
    {
        if (! $this->isRegistered()) {
            return;
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        DB::table('recommendation_logs')->insertOrIgnore([
            'kind' => $kind,
            'stock_id' => $stockId,
            'reference' => $reference,
            'payload' => $json,
            'content_hash' => hash('sha256', $kind.'|'.$stockId.'|'.$reference.'|'.$json),
            'ra_registration_number' => (string) config('compliance.research_analyst.registration_number'),
            'published_at' => now(),
        ]);
    }
}
