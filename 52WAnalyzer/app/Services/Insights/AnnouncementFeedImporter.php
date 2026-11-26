<?php

namespace App\Services\Insights;

use App\Exceptions\InsightSourceException;
use App\Models\StockEvent;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Collects corporate filings from the exchanges' own public announcement
 * feeds (NSE RSS and BSE XML). Both feeds only ever contain the current day,
 * so this is meant to run often: the week of history builds up from what it
 * collects. Filings are matched to stocks by official company name, and
 * mutual-fund paperwork (NAV notices and the like) is discarded.
 */
class AnnouncementFeedImporter
{
    private const NSE_URL = 'https://nsearchives.nseindia.com/content/RSS/Online_announcements.xml';

    private const BSE_URL = 'https://www.bseindia.com/data/xml/announcements.xml';

    private const FRESH_FOR_MINUTES = 10;

    public function __construct(
        private readonly StockNameIndex $names,
        private readonly AnnouncementRules $rules,
    ) {}

    /**
     * Download both feeds (at most once every few minutes) and store what matches a stock.
     *
     * @return array<string, array{ok: bool, items: int, note: ?string}> keyed by 'nse' and 'bse'
     */
    public function import(bool $force = false): array
    {
        $results = [];
        foreach (['nse' => [self::NSE_URL, 'importNse'], 'bse' => [self::BSE_URL, 'importBse']] as $key => [$url, $method]) {
            $cacheKey = "insights.announcements.{$key}.last";
            if (! $force && Cache::has($cacheKey)) {
                $results[$key] = ['ok' => true, 'items' => 0, 'note' => 'Checked a few minutes ago.'];

                continue;
            }

            try {
                $results[$key] = ['ok' => true, 'items' => $this->{$method}($this->download($url)), 'note' => null];
                Cache::put($cacheKey, true, now()->addMinutes(self::FRESH_FOR_MINUTES));
            } catch (InsightSourceException $exception) {
                $results[$key] = ['ok' => false, 'items' => 0, 'note' => $exception->getMessage()];
            }
        }

        return $results;
    }

    /**
     * @return int number of new or updated filings stored
     */
    public function importNse(string $xml): int
    {
        $rows = [];
        foreach ($this->items($xml) as $item) {
            $text = (string) $item->description;
            $subject = trim((string) (preg_match('/\|\s*SUBJECT:\s*(.+)$/s', $text, $match) ? $match[1] : $text));
            if ($this->rules->isNoise($text)) {
                continue;
            }

            $row = $this->row('NSE', (string) $item->title, $subject, $text, (string) $item->link, (string) $item->pubDate, null);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $this->store($rows);
    }

    public function importBse(string $xml): int
    {
        $rows = [];
        foreach ($this->items($xml) as $item) {
            $description = trim((string) $item->description);
            if ($this->rules->isNoise($description) || $this->rules->isNoise((string) $item->title)) {
                continue;
            }

            $company = trim((string) preg_replace('/\s*\(\d+\)\s*$/', '', (string) $item->title));
            $row = $this->row('BSE', $company, $description, $description, (string) $item->link, (string) $item->pubDate, trim((string) $item->scripcode) ?: null);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $this->store($rows);
    }

    /**
     * @return array<string, mixed>|null null when the company is not a stock we track
     */
    private function row(string $exchange, string $company, string $subject, string $detail, string $url, string $published, ?string $scripCode): ?array
    {
        $stockId = $this->names->idFor($company);
        if ($stockId === null) {
            return null;
        }

        try {
            $when = Carbon::createFromFormat('d-M-Y H:i:s', trim($published), 'Asia/Kolkata');
        } catch (\Throwable) {
            return null;
        }

        $rule = $this->rules->classify($subject);
        $headline = mb_substr(trim(preg_replace('/\s+/', ' ', $subject) ?? $subject), 0, 480);

        return [
            'stock_id' => $stockId,
            'sector' => null,
            'source' => StockEvent::SOURCE_ANNOUNCEMENT,
            'category' => $rule['category'],
            'headline' => "{$exchange} filing: {$headline}",
            'detail' => mb_substr(trim($detail), 0, 1000),
            'url' => mb_substr($url, 0, 1000),
            'publisher' => $exchange,
            'event_date' => $when->toDateString(),
            'published_at' => $when->copy()->utc(),
            'sentiment' => $rule['sentiment'],
            'importance' => $rule['importance'],
            'sentiment_reason' => $rule['reason'] !== '' ? $rule['reason'] : null,
            'classified_by' => $rule['sentiment'] !== null ? 'rules' : null,
            'meta' => json_encode(array_filter(['exchange' => $exchange, 'scrip_code' => $scripCode])),
            'external_id' => sha1($exchange.'|'.$url),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /**
     * Insert new filings; existing ones (and any sentiment already given to them) are left untouched.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function store(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $stored = 0;
        foreach (array_chunk($rows, 200) as $chunk) {
            $stored += StockEvent::query()->insertOrIgnore($chunk);
        }

        return $stored;
    }

    /**
     * @return iterable<\SimpleXMLElement>
     */
    private function items(string $xml): iterable
    {
        $previous = libxml_use_internal_errors(true);
        $document = simplexml_load_string(ltrim($xml, "\xEF\xBB\xBF"), 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($document === false || ! isset($document->channel->item)) {
            return [];
        }

        return $document->channel->item;
    }

    /**
     * @throws InsightSourceException
     */
    private function download(string $url): string
    {
        try {
            $response = Http::timeout(40)->withHeaders(['User-Agent' => 'InvestingIQ/1.0 (portfolio research tool)'])->get($url);
        } catch (ConnectionException) {
            throw new InsightSourceException('The exchange announcement feed could not be reached.');
        }

        if (! $response->successful() || ! str_contains($response->body(), '<item>')) {
            throw new InsightSourceException('The exchange announcement feed is not available right now.');
        }

        return $response->body();
    }
}
