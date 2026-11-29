<?php

namespace App\Services\Research;

use App\Exceptions\InsightSourceException;
use App\Models\Stock;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * A company's published financials from its public Screener.in page: key ratios, 12 quarters, up to
 * 12 years of P&L, balance sheet and cash flow, efficiency ratios, shareholding, growth rates and
 * links to annual reports, call transcripts and presentations. Consolidated figures are preferred.
 *
 * Note: Screener.in's terms restrict automated use of its data. This source is fine for personal
 * research; for a commercial service, replace it with a licensed data feed (this class is the only
 * place that would change).
 */
class ScreenerFundamentals
{
    public const SOURCE = 'Screener.in';

    private const BASE_URL = 'https://www.screener.in/company/';

    /** Re-download after this many days; financials change at most quarterly. */
    private const FRESH_FOR_DAYS = 7;

    /**
     * Stored financials, fetched again when missing, older than a week, or when forced.
     *
     * @return array<string, mixed>|null null when the company has no page or the site is unreachable
     */
    public function forStock(Stock $stock, bool $refresh = false): ?array
    {
        $stored = DB::table('stock_fundamentals')->where('stock_id', $stock->id)->first();
        if (! $refresh && $stored !== null && now()->diffInDays($stored->fetched_at, true) < self::FRESH_FOR_DAYS) {
            return json_decode($stored->payload, true);
        }

        try {
            $payload = $this->fetch($stock->symbol);
        } catch (InsightSourceException) {
            // Unreachable now: fall back to whatever was stored before.
            return $stored !== null ? json_decode($stored->payload, true) : null;
        }
        if ($payload === null) {
            return $stored !== null ? json_decode($stored->payload, true) : null;
        }

        DB::table('stock_fundamentals')->updateOrInsert(
            ['stock_id' => $stock->id],
            ['source' => self::SOURCE, 'source_url' => $payload['url'], 'payload' => json_encode($payload), 'fetched_at' => now(), 'updated_at' => now(), 'created_at' => $stored->created_at ?? now()],
        );

        return $payload;
    }

    /**
     * @return array<string, mixed>|null
     *
     * @throws InsightSourceException
     */
    public function fetch(string $symbol): ?array
    {
        $consolidated = $this->download(self::BASE_URL.rawurlencode($symbol).'/consolidated/');
        if ($consolidated !== null) {
            $parsed = $this->parse($consolidated, self::BASE_URL.rawurlencode($symbol).'/consolidated/');
            if ($this->hasFigures($parsed)) {
                return $parsed + ['consolidated' => true];
            }
        }

        $standalone = $this->download(self::BASE_URL.rawurlencode($symbol).'/');
        if ($standalone === null) {
            return null;
        }
        $parsed = $this->parse($standalone, self::BASE_URL.rawurlencode($symbol).'/');

        return $this->hasFigures($parsed) ? $parsed + ['consolidated' => false] : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function parse(string $html, string $url): array
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        $xpath = new DOMXPath($dom);

        return [
            'url' => $url,
            'name' => $this->text($xpath->query('//h1')->item(0)),
            'about' => $this->about($xpath),
            'top' => $this->topRatios($xpath),
            'quarters' => $this->table($xpath, 'quarters'),
            'annual' => $this->table($xpath, 'profit-loss'),
            'balance' => $this->table($xpath, 'balance-sheet'),
            'cashflow' => $this->table($xpath, 'cash-flow'),
            'ratios' => $this->table($xpath, 'ratios'),
            'shareholding' => $this->table($xpath, 'shareholding'),
            'growth' => $this->growth($xpath),
            'pros' => $this->listItems($xpath, '//div[contains(@class,"pros")]//li'),
            'cons' => $this->listItems($xpath, '//div[contains(@class,"cons")]//li'),
            'documents' => $this->documents($xpath),
        ];
    }

    private function hasFigures(array $parsed): bool
    {
        $sales = $parsed['annual']['rows']['Sales'] ?? $parsed['annual']['rows']['Revenue'] ?? [];

        return count(array_filter($sales, fn ($value): bool => $value !== null)) >= 2;
    }

    /**
     * @throws InsightSourceException
     */
    private function download(string $url): ?string
    {
        try {
            // The site limits bursts of requests (429): back off and try again a few times.
            $response = Http::timeout(25)
                ->retry(4, fn (int $attempt): int => $attempt * 2500, fn (\Throwable $exception): bool => ! $exception instanceof RequestException || $exception->response->status() === 429 || $exception->response->serverError(), throw: false)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36', 'Accept-Language' => 'en-IN,en;q=0.9'])
                ->get($url);
        } catch (ConnectionException) {
            throw new InsightSourceException('Screener.in could not be reached.');
        }

        if ($response->status() === 404) {
            return null;
        }
        if (! $response->successful()) {
            throw new InsightSourceException('Screener.in answered with an error ('.$response->status().').');
        }

        return $response->body();
    }

    private function about(DOMXPath $xpath): ?string
    {
        $node = $xpath->query('//div[contains(@class,"company-profile")]//div[contains(@class,"about")]')->item(0)
            ?? $xpath->query('//div[contains(@class,"company-profile")]')->item(0);
        $text = $this->text($node);
        $text = preg_replace(['/\[\d+\]/', '/^About\s*/', '/\s+/'], ['', '', ' '], (string) $text);

        return $text === '' ? null : mb_substr(trim((string) $text), 0, 1500);
    }

    /**
     * @return array<string, float|null>
     */
    private function topRatios(DOMXPath $xpath): array
    {
        $ratios = [];
        foreach ($xpath->query('//ul[@id="top-ratios"]/li') as $item) {
            $name = $this->text($xpath->query('.//span[contains(@class,"name")]', $item)->item(0));
            $values = [];
            foreach ($xpath->query('.//span[contains(@class,"number")]', $item) as $number) {
                $values[] = $this->number($this->text($number));
            }
            $key = match (true) {
                str_starts_with($name, 'Market Cap') => 'market_cap_cr',
                str_starts_with($name, 'Current Price') => 'price',
                str_starts_with($name, 'High / Low') => 'high_low',
                str_starts_with($name, 'Stock P/E') => 'pe',
                str_starts_with($name, 'Book Value') => 'book_value',
                str_starts_with($name, 'Dividend Yield') => 'dividend_yield',
                str_starts_with($name, 'ROCE') => 'roce',
                str_starts_with($name, 'ROE') => 'roe',
                str_starts_with($name, 'Face Value') => 'face_value',
                default => null,
            };
            if ($key === 'high_low') {
                $ratios['high_52w'] = $values[0] ?? null;
                $ratios['low_52w'] = $values[1] ?? null;
            } elseif ($key !== null) {
                $ratios[$key] = $values[0] ?? null;
            }
        }

        return $ratios;
    }

    /**
     * A financial table as periods (column headings) and rows of numbers keyed by row name.
     *
     * @return array{periods: array<int, string>, rows: array<string, array<int, float|null>>}
     */
    private function table(DOMXPath $xpath, string $sectionId): array
    {
        $table = $xpath->query('//section[@id="'.$sectionId.'"]//table[contains(@class,"data-table")]')->item(0)
            ?? $xpath->query('//section[@id="'.$sectionId.'"]//table')->item(0);
        if (! $table instanceof DOMElement) {
            return ['periods' => [], 'rows' => []];
        }

        $periods = [];
        foreach ($xpath->query('.//thead//th', $table) as $index => $heading) {
            if ($index > 0) {
                $periods[] = trim(preg_replace('/\s+/', ' ', $this->text($heading)) ?? '');
            }
        }

        $rows = [];
        foreach ($xpath->query('.//tbody/tr', $table) as $row) {
            $cells = $xpath->query('./td', $row);
            if ($cells->length < 2) {
                continue;
            }
            // Row names carry an expand "+" (after a non-breaking space) and sometimes tooltip text.
            $label = preg_replace(['/[\s\x{00A0}]+/u', '/[\s+]+$/u', '/^(CFO\/EBITDA)\b.*$/u'], [' ', '', '$1'], $this->text($cells->item(0))) ?? '';
            $label = trim($label);
            if ($label === '' || str_contains($label, 'Raw PDF')) {
                continue;
            }
            $values = [];
            for ($i = 1; $i < $cells->length; $i++) {
                $values[] = $this->number($this->text($cells->item($i)));
            }
            $rows[$label] = $values;
        }

        return ['periods' => $periods, 'rows' => $rows];
    }

    /**
     * @return array<string, array<string, float|null>>
     */
    private function growth(DOMXPath $xpath): array
    {
        $growth = [];
        foreach ($xpath->query('//section[@id="profit-loss"]//table[contains(@class,"ranges-table")]') as $table) {
            $cells = [];
            foreach ($xpath->query('.//th|.//td', $table) as $cell) {
                $cells[] = trim($this->text($cell));
            }
            $title = array_shift($cells);
            $key = match (true) {
                str_contains((string) $title, 'Sales') => 'sales',
                str_contains((string) $title, 'Profit') => 'profit',
                str_contains((string) $title, 'Price') => 'price',
                str_contains((string) $title, 'Equity') => 'roe',
                default => null,
            };
            if ($key === null) {
                continue;
            }
            for ($i = 0; $i + 1 < count($cells); $i += 2) {
                $period = strtolower(rtrim($cells[$i], ':'));
                $growth[$key][str_replace(' ', '_', $period)] = $this->number($cells[$i + 1]);
            }
        }

        return $growth;
    }

    /**
     * @return array<int, string>
     */
    private function listItems(DOMXPath $xpath, string $query): array
    {
        $items = [];
        foreach ($xpath->query($query) as $item) {
            $text = trim(preg_replace('/\s+/', ' ', $this->text($item)) ?? '');
            if ($text !== '') {
                $items[] = $text;
            }
        }

        return $items;
    }

    /**
     * @return array<string, array<int, array{title: string, url: string}>>
     */
    private function documents(DOMXPath $xpath): array
    {
        $documents = ['annual_reports' => [], 'concalls' => [], 'presentations' => [], 'announcements' => []];
        foreach ($xpath->query('//section[@id="documents"]//a[@href]') as $link) {
            $url = $link->getAttribute('href');
            $title = trim(preg_replace('/\s+/', ' ', $this->text($link)) ?? '');
            if ($title === '' || $title === 'All' || ! str_starts_with($url, 'http')) {
                continue;
            }
            $bucket = match (true) {
                str_starts_with($title, 'Financial Year') || str_contains($title, 'Annual Report') || str_contains($url, 'annual_reports') => 'annual_reports',
                str_contains($url, 'Transcript') || str_contains($title, 'Transcript') || str_contains($title, 'Con. Call') => 'concalls',
                str_contains($title, 'Presentation') || str_contains($url, 'Presentation') => 'presentations',
                default => 'announcements',
            };
            if (count($documents[$bucket]) < 8) {
                $documents[$bucket][] = ['title' => mb_substr($title, 0, 160), 'url' => $url];
            }
        }

        return $documents;
    }

    private function text(?\DOMNode $node): string
    {
        return $node === null ? '' : trim(html_entity_decode($node->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function number(string $text): ?float
    {
        $clean = str_replace([',', '₹', '%', 'Cr.', 'Cr', ' '], '', trim($text));
        if ($clean === '' || ! is_numeric($clean)) {
            return null;
        }

        return (float) $clean;
    }
}
