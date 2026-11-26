<?php

namespace App\Services\Insights;

use App\Exceptions\InsightSourceException;
use App\Models\Stock;
use App\Models\StockEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Runs the whole scan for a set of stocks: exchange filings (NSE and BSE),
 * large deals, news from Google, the Indian business press and Yahoo Finance,
 * sentiment scoring of anything new, then a fresh 360 report per stock.
 *
 * Every source is independent: if one is down the rest still complete, and
 * the result lists exactly which sources answered so the user can see it.
 */
class InsightRefresher
{
    public function __construct(
        private readonly DealImporter $deals,
        private readonly AnnouncementFeedImporter $announcements,
        private readonly NewsImporter $news,
        private readonly EventClassifier $classifier,
        private readonly StockInsightService $insights,
    ) {}

    /**
     * @param  Collection<int, Stock>  $stocks
     * @param  callable(string, int, int): void|null  $progress  receives (stage, done, total)
     * @return array{
     *     stocks: int,
     *     new_headlines: int,
     *     new_filings: int,
     *     classified_by_model: int,
     *     classified_by_rules: int,
     *     warnings: list<string>,
     *     sources: list<array{key: string, label: string, ok: bool, items: int, note: ?string}>
     * }
     */
    public function refresh(Collection $stocks, ?callable $progress = null): array
    {
        $progress ??= static fn (string $stage, int $done, int $total) => null;
        $warnings = [];
        $sources = [];
        $total = $stocks->count();

        $progress('Reading NSE and BSE filings', 0, $total);
        $feeds = $this->announcements->import();
        $newFilings = 0;
        foreach (['nse' => 'NSE announcements', 'bse' => 'BSE announcements'] as $key => $label) {
            $sources[] = ['key' => $key, 'label' => $label] + $feeds[$key];
            $newFilings += $feeds[$key]['items'];
            if (! $feeds[$key]['ok']) {
                $warnings[] = "{$label}: {$feeds[$key]['note']}";
            }
        }

        $progress('Reading bulk and block deals', 0, $total);
        $dealStatus = ['key' => 'deals', 'label' => 'NSE bulk & block deals', 'ok' => true, 'items' => 0, 'note' => null];
        if (! Cache::has('insights.deals.fetched')) {
            try {
                $dealStatus['items'] = $this->deals->import()['events'];
                Cache::put('insights.deals.fetched', true, now()->addHours(4));
            } catch (InsightSourceException $exception) {
                $dealStatus['ok'] = false;
                $dealStatus['note'] = $exception->getMessage();
                $warnings[] = $exception->getMessage();
            }
        } else {
            $dealStatus['note'] = 'Already collected today.';
        }
        $sources[] = $dealStatus;

        $progress('Collecting news', 0, $total);
        $newHeadlines = 0;
        $newsLabels = ['google' => 'Google News', 'press' => 'Moneycontrol, Economic Times, Business Standard, Mint', 'yahoo' => 'Yahoo Finance', 'sector' => 'Sector news'];
        try {
            $imported = $this->news->importFor($stocks);
            $newHeadlines = $imported['stock_headlines'] + $imported['sector_headlines'];
            foreach ($newsLabels as $key => $label) {
                $source = $imported['sources'][$key];
                $failedAll = $source['requests'] > 0 && $source['failed'] === $source['requests'];
                $sources[] = [
                    'key' => $key,
                    'label' => $label,
                    'ok' => ! $failedAll,
                    'items' => $source['items'],
                    'note' => $source['failed'] > 0 ? "{$source['failed']} of {$source['requests']} lookups failed." : null,
                ];
            }
            if ($imported['failed'] > 0) {
                $warnings[] = "Some news lookups failed ({$imported['failed']}); older headlines are shown for those.";
            }
        } catch (\Throwable) {
            $warnings[] = 'The news sources are not responding right now.';
            foreach ($newsLabels as $key => $label) {
                $sources[] = ['key' => $key, 'label' => $label, 'ok' => false, 'items' => 0, 'note' => 'Not reachable.'];
            }
        }

        $progress('Scoring sentiment', 0, $total);
        $sectors = $stocks->pluck('sector')->filter()->unique()->all();
        $pending = StockEvent::query()
            ->with('stock:id,company_name,symbol')
            ->whereNull('sentiment')
            ->where(function ($query) use ($stocks, $sectors): void {
                $query->whereIn('stock_id', $stocks->pluck('id'))->orWhereIn('sector', $sectors);
            })
            // News older than the scoring window (14 days) is not worth the model's time.
            ->whereDate('event_date', '>=', now()->subDays(14))
            ->get();
        $classified = $this->classifier->classify($pending);
        if ($classified['llm_error'] !== null) {
            $warnings[] = $classified['llm_error'].' Keyword rules were used instead.';
        }
        $sources[] = [
            'key' => 'ai',
            'label' => 'AI sentiment scoring',
            'ok' => $classified['llm_error'] === null,
            'items' => $classified['llm'],
            'note' => $classified['llm_error'] !== null ? 'Keyword rules were used for some items.' : null,
        ];

        $done = 0;
        foreach ($stocks as $stock) {
            $this->insights->refresh($stock);
            $progress('Building reports', ++$done, $total);
        }

        return [
            'stocks' => $total,
            'new_headlines' => $newHeadlines,
            'new_filings' => $newFilings,
            'classified_by_model' => $classified['llm'],
            'classified_by_rules' => $classified['rules'],
            'warnings' => $warnings,
            'sources' => $sources,
        ];
    }
}
