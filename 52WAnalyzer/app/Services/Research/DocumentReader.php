<?php

namespace App\Services\Research;

use App\Exceptions\InsightSourceException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Downloads a company document (annual report, call transcript) and pulls out the passages that
 * matter for each part of a research report, scored by keywords and kept within a size budget the
 * language model can take in one go.
 */
class DocumentReader
{
    private const MAX_BYTES = 60 * 1024 * 1024;

    /** Keywords per topic, with weights. Pages are ranked by how many of these they contain. */
    public const TOPICS = [
        'business' => [
            'management discussion' => 6, 'industry overview' => 5, 'industry structure' => 5, 'market size' => 4, 'cagr' => 3,
            'segment' => 3, 'our products' => 3, 'product portfolio' => 3, 'customers' => 2, 'capacity' => 3, 'capex' => 3,
            'expansion' => 2, 'exports' => 2, 'domestic' => 1, 'competition' => 3, 'competitive' => 2, 'market share' => 4,
            'opportunities' => 3, 'threats' => 3, 'outlook' => 3, 'strategy' => 2, 'value chain' => 4, 'raw material' => 2,
            'regulatory' => 2, 'utilisation' => 2, 'utilization' => 2,
        ],
        'governance' => [
            'related party' => 5, 'contingent liabilit' => 6, 'key audit matter' => 6, 'emphasis of matter' => 6,
            'qualified opinion' => 6, 'unmodified opinion' => 5, 'statutory auditor' => 4, 'pledge' => 5, 'encumb' => 4,
            'remuneration' => 3, 'independent director' => 2, 'whistle' => 1, 'penalt' => 3, 'litigation' => 3,
        ],
        'auditor' => [
            'independent auditor' => 6, 'basis for opinion' => 6, 'in our opinion' => 4, 'key audit matter' => 5,
            'emphasis of matter' => 6, 'qualified opinion' => 6, 'chartered accountants' => 2, 'firm registration' => 3,
        ],
        'call' => [
            'guidance' => 5, 'we expect' => 4, 'going forward' => 3, 'next year' => 3, 'fy2' => 2, 'margin' => 2, 'growth' => 2,
            'capacity' => 2, 'order book' => 4, 'launch' => 3, 'pipeline' => 3, 'capex' => 3, 'demand' => 2, 'pricing' => 2,
            'target' => 3, 'outlook' => 3,
        ],
    ];

    /**
     * Text of each page.
     *
     * @return array<int, string>
     *
     * @throws InsightSourceException
     */
    public function pages(string $url): array
    {
        try {
            $response = Http::timeout(120)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36', 'Referer' => 'https://www.bseindia.com/'])
                ->withOptions(['stream' => false])
                ->get($url);
        } catch (ConnectionException) {
            throw new InsightSourceException('The document could not be downloaded.');
        }
        $body = $response->body();
        if (! $response->successful() || ! str_starts_with($body, '%PDF')) {
            throw new InsightSourceException('The document link did not return a PDF.');
        }
        if (strlen($body) > self::MAX_BYTES) {
            throw new InsightSourceException('The document is too large to read.');
        }

        return $this->pagesFromPdf($body);
    }

    /**
     * @return array<int, string>
     *
     * @throws InsightSourceException
     */
    public function pagesFromPdf(string $content): array
    {
        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(200 * 1024 * 1024);

        try {
            $pdf = (new Parser([], $config))->parseContent($content);
            $pages = [];
            foreach ($pdf->getPages() as $page) {
                $pages[] = trim(preg_replace('/[ \t]+/', ' ', $page->getText()) ?? '');
            }
        } catch (Throwable) {
            throw new InsightSourceException('The PDF could not be read (it may be a scanned image).');
        }

        if (strlen(implode('', $pages)) < 500) {
            throw new InsightSourceException('The PDF has no readable text (it may be a scanned image).');
        }

        return $pages;
    }

    /**
     * The best-matching pages for a topic, in document order, within a character budget. Contents
     * pages (many headings, little text) are skipped.
     *
     * @param  array<int, string>  $pages
     */
    public function passages(array $pages, string $topic, int $budget): string
    {
        $scores = [];
        foreach ($pages as $index => $text) {
            $lower = mb_strtolower($text);
            if (mb_strlen($lower) < 400 || substr_count($lower, '...') > 10) {
                continue;
            }
            $score = 0;
            foreach (self::TOPICS[$topic] as $keyword => $weight) {
                $score += min(3, substr_count($lower, $keyword)) * $weight;
            }
            if ($score > 0) {
                $scores[$index] = $score;
            }
        }
        arsort($scores);

        $chosen = [];
        $used = 0;
        foreach (array_keys($scores) as $index) {
            $length = mb_strlen($pages[$index]);
            $take = min($length, 3500);
            if ($used + $take > $budget) {
                continue;
            }
            $chosen[$index] = mb_substr($pages[$index], 0, $take);
            $used += $take;
        }
        ksort($chosen);

        return implode("\n\n", array_map(fn (int $index, string $text) => '[Page '.($index + 1).'] '.$text, array_keys($chosen), $chosen));
    }

    /**
     * The opening of a document (management's prepared remarks in a call transcript), skipping the
     * cover page.
     *
     * @param  array<int, string>  $pages
     */
    public function opening(array $pages, int $budget): string
    {
        $text = implode("\n", array_slice($pages, 1));

        return mb_substr($text, 0, $budget);
    }
}
