<?php

namespace App\Services;

use App\Models\MarketIndex;
use App\Models\Stock;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class NiftyIndexConstituentService
{
    private const BASE_URL = 'https://www.niftyindices.com';

    /**
     * @var array<string, string>
     */
    private const DIRECTORY_URLS = [
        'Broad Based' => self::BASE_URL.'/indices/equity/broad-based-indices',
        'Sectoral' => self::BASE_URL.'/indices/equity/sectoral-indices',
        'Thematic' => self::BASE_URL.'/indices/equity/thematic-indices',
        'Strategy' => self::BASE_URL.'/indices/equity/strategy-indices',
    ];

    /**
     * @return array{indices: int, memberships: int, stocks: int, unmatched_symbols: list<string>}
     */
    public function sync(): array
    {
        $directories = $this->fetchPages(self::DIRECTORY_URLS);
        $indexPages = $this->discoverIndexPages($directories);

        if ($indexPages === []) {
            throw new RuntimeException('No Nifty equity index pages were found in the official directories.');
        }

        $detailPages = $this->fetchPages(collect($indexPages)
            ->mapWithKeys(fn (array $page, string $slug): array => [$slug => $page['url']])
            ->all());
        $csvUrls = [];

        foreach ($indexPages as $slug => $page) {
            [$name, $csvUrl] = $this->constituentDetails($detailPages[$slug], $page['url']);
            $indexPages[$slug]['name'] = $name;
            $indexPages[$slug]['constituent_url'] = $csvUrl;
            $csvUrls[$slug] = $csvUrl;
        }

        $uniqueCsvUrls = array_values(array_unique(array_values($csvUrls)));
        $csvRequests = [];
        foreach ($uniqueCsvUrls as $index => $url) {
            $csvRequests['csv-'.$index] = $url;
        }

        $csvResponses = $this->fetchPages($csvRequests);
        $csvFilesByUrl = [];
        foreach ($csvRequests as $key => $url) {
            $csvFilesByUrl[$url] = $csvResponses[$key];
        }
        $indexData = [];

        foreach ($indexPages as $slug => $page) {
            $symbols = $this->parseSymbols($csvFilesByUrl[$page['constituent_url']]);
            if ($symbols === []) {
                throw new RuntimeException("The constituent file for {$page['name']} did not contain any symbols.");
            }

            $indexData[$slug] = [
                ...$page,
                'symbols' => $symbols,
            ];
        }

        $symbols = collect($indexData)
            ->flatMap(fn (array $index): array => $index['symbols'])
            ->unique()
            ->values();
        $stocksBySymbol = collect();

        foreach ($symbols->chunk(500) as $symbolChunk) {
            $stocksBySymbol = $stocksBySymbol->merge(
                Stock::query()
                    ->whereIn('symbol', $symbolChunk)
                    ->get(['id', 'symbol'])
                    ->keyBy('symbol')
            );
        }

        $unmatchedSymbols = $symbols
            ->diff($stocksBySymbol->keys())
            ->values()
            ->all();
        $membershipCount = 0;

        DB::transaction(function () use ($indexData, $stocksBySymbol, &$membershipCount): void {
            foreach ($indexData as $slug => $indexDataRow) {
                $index = MarketIndex::query()->updateOrCreate(
                    ['slug' => $slug],
                    [
                        'name' => $indexDataRow['name'],
                        'category' => $indexDataRow['category'],
                        'constituent_url' => $indexDataRow['constituent_url'],
                        'refreshed_at' => now(),
                    ]
                );
                $stockIds = collect($indexDataRow['symbols'])
                    ->map(fn (string $symbol): ?int => $stocksBySymbol->get($symbol)?->id)
                    ->filter()
                    ->all();

                $index->stocks()->sync($stockIds);
                $membershipCount += count($stockIds);
            }

            MarketIndex::query()
                ->whereNotIn('slug', array_keys($indexData))
                ->delete();
        });

        return [
            'indices' => count($indexData),
            'memberships' => $membershipCount,
            'stocks' => $stocksBySymbol->count(),
            'unmatched_symbols' => $unmatchedSymbols,
        ];
    }

    /**
     * @param  array<string, string>  $urls
     * @return array<string, string>
     */
    private function fetchPages(array $urls): array
    {
        if ($urls === []) {
            return [];
        }

        $responses = Http::pool(function (Pool $pool) use ($urls): array {
            $requests = [];

            foreach ($urls as $key => $url) {
                $requests[] = $pool->as($key)
                    ->withHeaders([
                        'Accept' => 'text/html,text/csv;q=0.9,*/*;q=0.8',
                        'User-Agent' => '52WAnalysis index constituent sync',
                    ])
                    ->connectTimeout(5)
                    ->timeout(20)
                    ->get($url);
            }

            return $requests;
        }, concurrency: 8);

        $bodies = [];
        foreach ($urls as $key => $url) {
            $response = $responses[$key] ?? null;

            if ($response instanceof Throwable) {
                throw new RuntimeException("Failed to fetch official Nifty Indices data from {$url}.", previous: $response);
            }

            if (! $response instanceof Response) {
                throw new RuntimeException("No response was returned for official Nifty Indices URL {$url}.");
            }

            $bodies[$key] = $response->throw()->body();
        }

        return $bodies;
    }

    /**
     * @param  array<string, string>  $directories
     * @return array<string, array{url: string, category: string}>
     */
    private function discoverIndexPages(array $directories): array
    {
        $pages = [];
        $categoryCounts = array_fill_keys(array_keys(self::DIRECTORY_URLS), 0);

        foreach ($directories as $category => $html) {
            $expectedDirectory = basename((string) parse_url(self::DIRECTORY_URLS[$category], PHP_URL_PATH));

            foreach ($this->anchors($html) as [$text, $href]) {
                $url = $this->absoluteUrl($href);
                if ($url === null) {
                    continue;
                }

                $path = (string) parse_url($url, PHP_URL_PATH);

                if (! str_contains($path, '/indices/equity/')) {
                    continue;
                }

                $segments = array_values(array_filter(explode('/', trim($path, '/'))));
                if (count($segments) !== 4
                    || $segments[0] !== 'indices'
                    || $segments[1] !== 'equity'
                    || $segments[2] !== $expectedDirectory) {
                    continue;
                }

                $slug = $segments[3];
                if ($slug === '' || $text === '') {
                    continue;
                }

                $pages[$slug] = [
                    'url' => $url,
                    'category' => $category,
                ];
                $categoryCounts[$category]++;
            }
        }

        foreach ($categoryCounts as $category => $count) {
            if ($count === 0) {
                throw new RuntimeException("No index detail pages were found in the {$category} directory.");
            }
        }

        return $pages;
    }

    /**
     * @return array{string, string}
     */
    private function constituentDetails(string $html, string $pageUrl): array
    {
        $name = '';
        $csvUrl = null;
        $document = $this->document($html);

        foreach ($document->getElementsByTagName('title') as $title) {
            $name = trim($title->textContent);
            break;
        }

        $xpath = new DOMXPath($document);
        foreach ($xpath->query('//a[@href]') ?: [] as $anchor) {
            if (strcasecmp(trim($anchor->textContent), 'Index Constituent') === 0) {
                $csvUrl = $this->absoluteUrl($anchor->getAttribute('href'));
                if ($csvUrl === null) {
                    continue;
                }

                break;
            }
        }

        if ($csvUrl === null) {
            throw new RuntimeException("No Index Constituent CSV link was found on {$pageUrl}.");
        }

        return [$name !== '' ? $name : basename((string) parse_url($pageUrl, PHP_URL_PATH)), $csvUrl];
    }

    /**
     * @return list<string>
     */
    private function parseSymbols(string $csv): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuntimeException('Unable to allocate a temporary stream to parse a Nifty constituent CSV.');
        }

        fwrite($stream, $csv);
        rewind($stream);
        $headers = fgetcsv($stream, null, ',', '"', '');

        if ($headers === false) {
            fclose($stream);
            throw new RuntimeException('A Nifty constituent CSV was empty.');
        }

        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        $symbolColumn = array_search('symbol', array_map(
            static fn (mixed $header): string => strtolower(trim((string) $header)),
            $headers
        ), true);

        if ($symbolColumn === false) {
            fclose($stream);
            throw new RuntimeException('A Nifty constituent CSV did not include a Symbol column.');
        }

        $symbols = [];
        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $symbol = strtoupper(trim((string) ($row[$symbolColumn] ?? '')));
            if (preg_match('/^[A-Z0-9][A-Z0-9&._-]{0,49}$/', $symbol) === 1) {
                $symbols[] = $symbol;
            }
        }

        fclose($stream);

        return array_values(array_unique($symbols));
    }

    /**
     * @return list<array{string, string}>
     */
    private function anchors(string $html): array
    {
        $xpath = new DOMXPath($this->document($html));
        $anchors = [];

        foreach ($xpath->query('//a[@href]') ?: [] as $anchor) {
            $anchors[] = [
                trim($anchor->textContent),
                $anchor->getAttribute('href'),
            ];
        }

        return $anchors;
    }

    private function document(string $html): DOMDocument
    {
        $document = new DOMDocument;
        $previousErrorMode = libxml_use_internal_errors(true);

        try {
            if (! $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('Unable to parse an official Nifty Indices HTML page.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorMode);
        }

        return $document;
    }

    private function absoluteUrl(string $href): ?string
    {
        $href = html_entity_decode(trim($href), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (str_starts_with($href, '//')) {
            $url = 'https:'.$href;
        } elseif (parse_url($href, PHP_URL_SCHEME) !== null) {
            $url = $href;
        } else {
            $url = self::BASE_URL.'/'.ltrim($href, '/');
        }

        $parts = parse_url($url);

        if (($parts['scheme'] ?? null) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== 'www.niftyindices.com') {
            return null;
        }

        return $url;
    }
}
