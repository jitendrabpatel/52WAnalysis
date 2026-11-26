<?php

namespace App\Services\Insights;

use App\Models\Stock;
use App\Models\StockEvent;
use Carbon\Carbon;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Collects recent headlines per stock and per sector from Google News RSS.
 * Only the headline, link, publisher and time are stored (never article text),
 * and every item links back to its publisher.
 */
class NewsImporter
{
    private const FEED_URL = 'https://news.google.com/rss/search';

    private const MAX_ITEMS_PER_SUBJECT = 8;

    private const LOOKBACK_DAYS = 30;

    /**
     * Indian financial publishers searched in addition to the general query,
     * so coverage from Moneycontrol, Economic Times and others is not drowned out.
     */
    private const PRESS_SITES = ['moneycontrol.com', 'economictimes.indiatimes.com', 'business-standard.com', 'livemint.com', 'financialexpress.com'];

    private const YAHOO_FEED_URL = 'https://feeds.finance.yahoo.com/rss/2.0/headline';

    /**
     * Fetch headlines for each stock (Google News, Indian business press, Yahoo
     * Finance) and for each stock's sector. A source that fails is reported but
     * never stops the others.
     *
     * @param  iterable<Stock>  $stocks
     * @return array{stock_headlines: int, sector_headlines: int, failed: int, sources: array<string, array{items: int, failed: int, requests: int}>}
     */
    public function importFor(iterable $stocks): array
    {
        $stocks = collect($stocks)->values();
        $sectors = $stocks->pluck('sector')->filter()->unique()->values();

        $requests = [];
        foreach ($stocks as $stock) {
            $requests['google:'.$stock->id] = $this->feedUrl($this->stockQuery($stock, self::LOOKBACK_DAYS));
            $requests['press:'.$stock->id] = $this->feedUrl($this->pressQuery($stock));
            $requests['yahoo:'.$stock->id] = self::YAHOO_FEED_URL.'?'.http_build_query(['s' => $stock->symbol.'.NS', 'region' => 'IN', 'lang' => 'en-IN']);
        }
        foreach ($sectors as $sector) {
            $requests['sector:'.$sector] = $this->feedUrl('"'.$sector.'" sector India stocks when:14d');
        }

        $sources = [];
        foreach (['google', 'press', 'yahoo', 'sector'] as $type) {
            $sources[$type] = ['items' => 0, 'failed' => 0, 'requests' => 0];
        }

        foreach (array_chunk($requests, 12, true) as $chunk) {
            $responses = Http::pool(function (Pool $pool) use ($chunk) {
                foreach ($chunk as $key => $url) {
                    $pool->as($key)->timeout(15)->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; InvestingIQ/1.0)'])->get($url);
                }
            });

            foreach ($chunk as $key => $_) {
                [$type, $subject] = explode(':', $key, 2);
                $sources[$type]['requests']++;
                $response = $responses[$key] ?? null;
                if (! $response instanceof Response || ! $response->successful()) {
                    $sources[$type]['failed']++;

                    continue;
                }

                $sources[$type]['items'] += match ($type) {
                    'sector' => $this->store($response->body(), null, $subject),
                    'yahoo' => $this->store($response->body(), $stocks->firstWhere('id', (int) $subject), null, 'Yahoo Finance', false),
                    default => $this->store($response->body(), $stocks->firstWhere('id', (int) $subject), null),
                };
            }
        }

        return [
            'stock_headlines' => $sources['google']['items'] + $sources['press']['items'] + $sources['yahoo']['items'],
            'sector_headlines' => $sources['sector']['items'],
            'failed' => array_sum(array_column($sources, 'failed')),
            'sources' => $sources,
        ];
    }

    /**
     * Parse an RSS document and save the relevant new items.
     */
    public function store(string $rss, ?Stock $stock, ?string $sector, ?string $publisher = null, bool $checkRelevance = true): int
    {
        $items = $this->parse($rss);
        $cutoff = now()->subDays(self::LOOKBACK_DAYS)->startOfDay();
        $rows = [];

        foreach ($items as $item) {
            if ($item['published_at']->lt($cutoff)) {
                continue;
            }
            if ($checkRelevance && $stock !== null && ! $this->isRelevant($item['headline'], $stock)) {
                continue;
            }

            $source = $stock !== null ? StockEvent::SOURCE_NEWS : StockEvent::SOURCE_SECTOR_NEWS;
            $rows[] = [
                'stock_id' => $stock?->id,
                'sector' => $sector,
                'source' => $source,
                'category' => 'general',
                'headline' => mb_substr($item['headline'], 0, 500),
                'detail' => null,
                'url' => mb_substr($item['url'], 0, 1000),
                'publisher' => mb_substr((string) ($publisher ?? $item['publisher']), 0, 120),
                'event_date' => $item['published_at']->copy()->timezone('Asia/Kolkata')->toDateString(),
                'published_at' => $item['published_at'],
                'sentiment' => null,
                'importance' => 2,
                'sentiment_reason' => null,
                'classified_by' => null,
                'meta' => null,
                // The same article reaches us through several queries, each with its own link, so it is
                // identified by day and headline. The subject is part of the key because one story can
                // legitimately concern several stocks.
                'external_id' => sha1(($stock?->id ?? $sector).'|'.$item['published_at']->copy()->timezone('Asia/Kolkata')->toDateString().'|'.$this->normalise($item['headline'])),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        // Collapse repeats inside this batch, then keep the newest few.
        $rows = array_slice(array_values(array_column($rows, null, 'external_id')), 0, self::MAX_ITEMS_PER_SUBJECT);
        if ($rows === []) {
            return 0;
        }

        $before = StockEvent::query()->whereIn('external_id', array_column($rows, 'external_id'))->count();
        // Existing rows keep their sentiment; only brand-new ones are inserted.
        StockEvent::query()->insertOrIgnore($rows);

        return count($rows) - $before;
    }

    /**
     * @return list<array{headline: string, url: string, publisher: ?string, guid: string, published_at: Carbon}>
     */
    public function parse(string $rss): array
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($rss, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($xml === false || ! isset($xml->channel->item)) {
            return [];
        }

        $items = [];
        foreach ($xml->channel->item as $item) {
            $title = trim((string) $item->title);
            $link = trim((string) $item->link);
            if ($title === '' || $link === '') {
                continue;
            }

            $publisher = trim((string) $item->source) ?: null;
            // Google appends " - Publisher" to each title.
            if ($publisher !== null && Str::endsWith($title, ' - '.$publisher)) {
                $title = trim(Str::beforeLast($title, ' - '.$publisher));
            }

            try {
                $published = Carbon::parse((string) $item->pubDate);
            } catch (\Throwable) {
                continue;
            }

            $items[] = [
                'headline' => html_entity_decode($title, ENT_QUOTES | ENT_HTML5),
                'url' => $link,
                'publisher' => $publisher,
                'guid' => trim((string) $item->guid) ?: $link,
                'published_at' => $published,
            ];
        }

        return $items;
    }

    /**
     * Google returns loosely related stories; keep headlines that actually name the company.
     */
    public function isRelevant(string $headline, Stock $stock): bool
    {
        $text = mb_strtolower($headline);
        $needle = mb_strtolower($this->companyKeyword($stock));

        return str_contains($text, $needle) || str_contains($text, mb_strtolower($stock->symbol));
    }

    private function stockQuery(Stock $stock, int $days): string
    {
        return '"'.$this->cleanName($stock).'" when:'.$days.'d';
    }

    private function normalise(string $headline): string
    {
        return preg_replace('/[^a-z0-9]+/', '', mb_strtolower($headline)) ?? '';
    }

    private function pressQuery(Stock $stock): string
    {
        $sites = implode(' OR ', array_map(static fn (string $site): string => "site:{$site}", self::PRESS_SITES));

        return '"'.$this->cleanName($stock).'" ('.$sites.') when:7d';
    }

    private function feedUrl(string $query): string
    {
        return self::FEED_URL.'?'.http_build_query(['q' => $query, 'hl' => 'en-IN', 'gl' => 'IN', 'ceid' => 'IN:en']);
    }

    private function cleanName(Stock $stock): string
    {
        $name = trim((string) ($stock->company_name ?: $stock->symbol));

        return trim(preg_replace('/\b(limited|ltd\.?|inc\.?|corporation|corp\.?)\b/i', '', $name) ?: $name);
    }

    private function companyKeyword(Stock $stock): string
    {
        $words = preg_split('/\s+/', $this->cleanName($stock)) ?: [];

        return (string) (collect($words)->first(fn (string $word): bool => mb_strlen($word) >= 4) ?? $stock->symbol);
    }
}
