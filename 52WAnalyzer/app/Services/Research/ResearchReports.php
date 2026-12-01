<?php

namespace App\Services\Research;

use App\Models\Stock;
use App\Models\User;
use App\Services\Compliance;
use Illuminate\Support\Facades\DB;

/**
 * Saves generated research reports and shows each user the version they may see: admin-only parts
 * (rating, target price, entry range, position size) are removed for everyone else, on the server,
 * so they never reach the page or the Word download.
 */
class ResearchReports
{
    /** Reports built before this version have no 'opinion' flags and are filtered more strictly. */
    public const COMPLIANCE_VERSION = 1;

    /** A report older than this is offered for regeneration. */
    public const FRESH_FOR_DAYS = 7;

    public function __construct(private readonly ResearchReportBuilder $builder) {}

    /**
     * @return array{payload: array<string, mixed>, created_at: string}|null
     */
    public function latest(Stock $stock): ?array
    {
        $row = DB::table('research_reports')->where('stock_id', $stock->id)->orderByDesc('id')->first(['payload', 'created_at']);

        return $row === null ? null : ['payload' => json_decode($row->payload, true), 'created_at' => (string) $row->created_at];
    }

    /**
     * @return array<string, mixed>
     */
    public function generate(Stock $stock, ?User $user, bool $refreshData = false): array
    {
        $payload = $this->builder->build($stock, $refreshData);
        DB::table('research_reports')->insert([
            'stock_id' => $stock->id,
            'user_id' => $user?->id,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Keep the five most recent reports per stock.
        $keep = DB::table('research_reports')->where('stock_id', $stock->id)->orderByDesc('id')->limit(5)->pluck('id');
        DB::table('research_reports')->where('stock_id', $stock->id)->whereNotIn('id', $keep)->delete();

        return $payload;
    }

    /**
     * Registered mode: record the rating and target a client is shown, once per report.
     *
     * @param  array{payload: array<string, mixed>, created_at: string}  $latest
     */
    public function recordPublication(Stock $stock, array $latest, ?User $user): void
    {
        $compliance = app(Compliance::class);
        $cover = (array) ($latest['payload']['cover'] ?? []);
        if ($user === null || $user->isAdmin() || ! $compliance->mayShowRecommendations($user) || empty($cover['rating'])) {
            return;
        }

        $compliance->logRecommendation('research_report', (int) $stock->id, substr($latest['created_at'], 0, 19), [
            'symbol' => $stock->symbol,
            'rating' => $cover['rating'],
            'target' => $cover['target'] ?? null,
            'upside_pct' => $cover['upside_pct'] ?? null,
            'price' => $cover['price'] ?? null,
            'report_generated_at' => $latest['created_at'],
        ]);
    }

    /**
     * The report as this user may see it.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function visibleTo(array $payload, ?User $user): array
    {
        $compliance = app(Compliance::class);
        $context = ['is_admin_view' => (bool) $user?->isAdmin(), 'registered' => $compliance->isRegistered()];

        if ($user?->isAdmin()) {
            return $payload + ['shows_admin' => true] + $context;
        }

        // Registered Research Analyst: onboarded clients see the recommendation, without "admin only" markers.
        if ($compliance->mayShowRecommendations($user)) {
            foreach ($payload['sections'] as &$section) {
                foreach ($section['blocks'] as &$block) {
                    unset($block['admin']);
                    if (isset($block['title'])) {
                        $block['title'] = str_replace(' (admin only)', '', (string) $block['title']);
                    }
                    if (isset($block['items']) && is_array($block['items'])) {
                        $block['items'] = array_map(fn ($item) => is_array($item) && isset($item[0]) ? [str_replace(' (admin only)', '', (string) $item[0]), ...array_slice($item, 1)] : $item, $block['items']);
                    }
                }
                unset($block);
            }
            unset($section);

            return $payload + ['shows_admin' => true] + $context;
        }

        // Analytics mode: no ratings, targets or opinions on the security (SEBI Research Analyst rules).
        $legacy = (int) ($payload['compliance_version'] ?? 0) < self::COMPLIANCE_VERSION;
        foreach ($payload['sections'] as &$section) {
            $section['blocks'] = array_values(array_filter($section['blocks'], fn (array $block): bool => ! ($block['admin'] ?? false) && ! ($block['opinion'] ?? false)));
            if ($legacy) {
                $section['blocks'] = $this->withoutLegacyOpinions($section['blocks'], (int) ($section['number'] ?? 0));
            }
        }
        unset($section);
        foreach (['rating', 'target', 'upside_pct'] as $key) {
            $payload['cover'][$key] = null;
        }

        return $payload + ['shows_admin' => false] + $context;
    }

    /**
     * Reports saved before opinion blocks were flagged: drop all AI judgement, the scenario values and the
     * thesis, and describe the technical trend instead of calling it bullish or bearish.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, array<string, mixed>>
     */
    private function withoutLegacyOpinions(array $blocks, int $sectionNumber): array
    {
        $kept = [];
        $skipNext = false;
        foreach ($blocks as $block) {
            if ($skipNext) {
                $skipNext = false;

                continue;
            }
            if (($block['type'] ?? '') === 'heading' && ($block['text'] ?? '') === 'Investment thesis') {
                $skipNext = true;

                continue;
            }
            if (($block['ai'] ?? false) || ($sectionNumber === 17 && ($block['type'] ?? '') === 'table')) {
                continue;
            }
            $kept[] = $this->describeTrend($block);
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    private function describeTrend(array $block): array
    {
        $words = ['Technical verdict: Bullish' => 'Technical trend: Uptrend', 'Technical verdict: Bearish' => 'Technical trend: Downtrend', 'Technical verdict: Neutral' => 'Technical trend: Mixed', 'Bullish' => 'Uptrend', 'Bearish' => 'Downtrend'];
        if (isset($block['title'])) {
            $block['title'] = strtr((string) $block['title'], $words);
        }
        if (isset($block['items']) && is_array($block['items'])) {
            $block['items'] = array_map(fn ($item) => is_array($item) ? array_map(fn ($value) => is_string($value) ? strtr($value, $words) : $value, $item) : $item, $block['items']);
        }
        if (isset($block['text']) && is_string($block['text'])) {
            $block['text'] = strtr($block['text'], $words);
        }

        return $block;
    }
}
