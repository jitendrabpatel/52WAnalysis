<?php

namespace App\Services\Research;

use App\Models\Stock;
use App\Services\Insights\StockDeepDive;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Builds an institutional-style research report in the 20-section structure from
 * "Institutional_Grade_Indian_Equity_Research_Report_Structure": every figure comes from published
 * financials (ScreenerFundamentals), market prices (PriceHistory) and the app's own fund-flow,
 * sector and deal data. Anything that needs primary documents the app cannot read (annual report
 * text, call transcripts, guidance history) is marked "Awaiting Disclosure" with links to them.
 *
 * Blocks flagged 'admin' (rating, target price, entry range, position size) are shown only to the
 * admin: giving those to clients needs SEBI Research Analyst registration.
 */
class ResearchReportBuilder
{
    public const AWAITING = 'Awaiting Disclosure';

    private const COST_OF_EQUITY = 0.12;

    public function __construct(
        private readonly ScreenerFundamentals $fundamentals,
        private readonly PriceHistory $prices,
        private readonly StockDeepDive $deepDive,
        private readonly ResearchNarrator $narrator,
        private readonly ResearchDocuments $documents,
        private readonly ResearchAnalyst $analyst,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Stock $stock, bool $refresh = false): array
    {
        $f = $this->fundamentals->forStock($stock, $refresh) ?? [];
        $bars = $this->prices->forStock($stock);
        $nifty = $this->prices->nifty();
        $deep = $this->deepDive->build($stock);
        $analysis = $this->analyst->latest($stock);
        $a = $analysis['payload'] ?? [];
        $peers = $this->peers($stock, $refresh, (array) ($a['business']['peers'] ?? []));

        $docs = $this->documents->findings($stock);
        $m = $this->metrics($f, $bars);
        $tech = $this->technicals($bars, $nifty);
        $scores = $this->scores($m, $tech, $deep);
        $flags = $this->forensics($m, $f, $docs);
        $scenarios = $this->scenarios($m, $peers);
        $verdict = $this->verdict($m, $scores, $scenarios, $tech);
        // The analyst pass writes the summary when it has run; otherwise the short narrator does.
        $narrative = ($a['verdict']['summary'] ?? '') !== ''
            ? [
                'summary' => (string) $a['verdict']['summary'],
                'thesis' => array_values(array_filter(array_map(fn ($t) => is_array($t) ? trim(($t['point'] ?? '').(($t['assessment'] ?? '') !== '' ? ' ('.$t['assessment'].')' : '')) : (string) $t, (array) ($a['verdict']['thesis'] ?? [])))),
                'variant' => (string) ($a['verdict']['variant_perception'] ?? ''),
                'written_by' => 'AI analyst',
            ]
            : $this->narrator->write($stock, $m, $scores, $flags, $tech, $deep, $docs);

        $context = compact('stock', 'f', 'm', 'tech', 'scores', 'flags', 'scenarios', 'verdict', 'deep', 'peers', 'narrative', 'docs', 'a', 'analysis');

        return [
            'version' => 1,
            // Opinion blocks carry an 'opinion' flag from this version on (see ResearchReports::visibleTo).
            'compliance_version' => ResearchReports::COMPLIANCE_VERSION,
            'generated_at' => now()->toIso8601String(),
            'stock' => [
                'id' => $stock->id,
                'symbol' => $stock->symbol,
                'name' => $f['name'] ?? ($stock->company_name ?: $stock->symbol),
                'isin' => $stock->isin,
                'sector' => $stock->sector,
                'board' => $stock->marketCategoryLabel(),
            ],
            'cover' => [
                'price' => $m['price'],
                'market_cap_cr' => $m['market_cap_cr'],
                'pe' => $m['pe'],
                'overall_score' => $scores['overall'],
                'technical' => $tech['verdict'] ?? null,
                'rating' => $verdict['rating'],
                'target' => $verdict['target'],
                'upside_pct' => $verdict['upside_pct'],
                'horizon' => '18–24 months',
                'risk' => $verdict['risk_profile'],
            ],
            'has_financials' => $f !== [],
            'sources' => array_values(array_filter([
                $f !== [] ? ['name' => 'Screener.in (published financials, '.(($f['consolidated'] ?? false) ? 'consolidated' : 'standalone').')', 'url' => $f['url'] ?? null] : null,
                $bars !== [] ? ['name' => 'Yahoo Finance (daily prices, Nifty 50)', 'url' => null] : null,
                ['name' => 'InvestingIQ fund-flow, sector, deal and filing data', 'url' => null],
                ...array_map(fn (array $doc) => ['name' => $doc['title'].' (selected pages read by AI; check the document before relying on it)', 'url' => $doc['url']], array_values($docs)),
                $analysis !== null ? ['name' => 'Analyst view written by AI ('.$analysis['provider'].', '.Carbon::parse($analysis['created_at'])->format('d M Y').'): judgement and outside context, labelled in the report', 'url' => null] : null,
                ...array_map(fn (array $source) => ['name' => 'Web: '.$source['title'], 'url' => $source['url']], array_slice($analysis['sources'] ?? [], 0, 10)),
                ($m['derived_ratios'] ?? false) ? ['name' => 'Market cap, P/E, book value and yields calculated from the published statements and the latest close (the source page left them blank)', 'url' => null] : null,
            ])),
            'analyst' => $analysis !== null ? ['provider' => $analysis['provider'], 'created_at' => $analysis['created_at']] : null,
            'sections' => $this->withAnalystView([
                $this->executiveSummary($context),
                $this->businessDeepDive($context),
                $this->businessModel($context),
                $this->valueChain($context),
                $this->industry($context),
                $this->marketShare($context),
                $this->management($context),
                $this->walkingTheTalk($context),
                $this->annualReportIntelligence($context),
                $this->concallIntelligence($context),
                $this->financials($context),
                $this->forensicSection($context),
                $this->capitalAllocation($context),
                $this->growthTriggers($context),
                $this->valuation($context),
                $this->technicalSection($context),
                $this->scenarioSection($context),
                $this->variantPerception($context),
                $this->scorecard($context),
                $this->finalVerdict($context),
            ], $context),
        ];
    }

    /**
     * The facts the AI analyst works from: financial history, ratios, checks, technicals, fund flows
     * and what the company's documents say. Kept compact to fit free-tier model limits.
     *
     * @return array<string, mixed>
     */
    public function analysisFacts(Stock $stock): array
    {
        $f = $this->fundamentals->forStock($stock) ?? [];
        $bars = $this->prices->forStock($stock);
        $deep = $this->deepDive->build($stock);
        $docs = $this->documents->findings($stock);
        $m = $this->metrics($f, $bars);
        $tech = $this->technicals($bars, $this->prices->nifty());
        $scores = $this->scores($m, $tech, $deep);
        $flags = $this->forensics($m, $f, $docs);
        $recent = fn (array $series, int $n = 8) => array_slice($series, -$n);
        $years = $recent($m['years']);
        $pat = $this->lastValue($m['pat']);
        $eps = $this->lastValue($m['eps']);
        $sharesCr = $pat > 0 && $eps > 0 ? $pat / $eps : (($m['market_cap_cr'] && $m['price']) ? $m['market_cap_cr'] / $m['price'] : null);

        return array_filter([
            'company' => $f['name'] ?? ($stock->company_name ?: $stock->symbol),
            'nse_symbol' => $stock->symbol,
            'sector' => $stock->sector,
            'board' => $stock->marketCategoryLabel(),
            'about' => isset($f['about']) ? mb_substr((string) $f['about'], 0, 900) : null,
            'annual_rs_crore' => [
                'years' => $years,
                'sales' => $recent($m['sales']), 'operating_profit' => $recent($m['ebitda']), 'opm_pct' => $recent($m['opm']),
                'net_profit' => $recent($m['pat']), 'eps_rs' => $recent($m['eps']), 'roce_pct' => $recent($m['roce_series']),
                'operating_cash_flow' => $recent($m['cfo']), 'free_cash_flow' => $recent($m['fcf']), 'borrowings' => $recent($m['borrowings']),
                'debtor_days' => $recent($m['debtor_days']), 'inventory_days' => $recent($m['inventory_days']), 'cash_conversion_cycle_days' => $recent($m['ccc']),
            ],
            'ttm' => ['sales_cr' => $m['sales_ttm'], 'net_profit_cr' => $m['pat_ttm'], 'eps_rs' => $m['eps_ttm']],
            'recent_quarters' => array_map(fn ($series) => array_slice($series, -6), $m['quarters']['rows'] ?? []) + ['periods' => array_slice($m['quarters']['periods'] ?? [], -6)],
            'growth_pct' => $m['growth'],
            'valuation' => [
                'price_rs' => $m['price'], 'market_cap_cr' => $m['market_cap_cr'], 'pe' => $m['pe'], 'pb' => $m['pb'], 'peg' => $m['peg'],
                'ev_ebitda' => $m['ev_ebitda'], 'dividend_yield_pct' => $m['dividend_yield'], 'roe_pct' => $m['roe'], 'roce_pct' => $m['roce'],
                'debt_to_equity' => $m['debt_equity'], 'growth_implied_by_pe_pct' => $m['implied_growth'],
                'shares_crore' => $sharesCr !== null ? round($sharesCr, 4) : null, 'book_value_per_share_rs' => $m['book_value'],
                'high_52w' => $m['high_52w'], 'low_52w' => $m['low_52w'],
            ],
            'shareholding_pct' => ['periods' => array_slice($m['holding_periods'], -4), 'promoters' => array_slice($m['promoters'], -4), 'fii' => array_slice($m['fii'], -4), 'dii' => array_slice($m['dii'], -4)],
            'rule_based_scores_out_of_10' => $scores,
            'forensic_checks' => array_map(fn ($c) => $c['check'].': '.$c['status'].' – '.mb_substr($c['detail'], 0, 140), $flags),
            'technicals' => ($tech['available'] ?? false) ? array_intersect_key($tech, array_flip(['verdict', 'rsi', 'adx', 'return_1y', 'nifty_1y', 'beta', 'from_high_pct'])) : null,
            'mutual_funds' => ($deep['flows']['available'] ?? false) ? ['holders' => $deep['flows']['latest']['holders'], 'net_buying_streak_months' => $deep['flows']['streak'], 'latest_month_net_cr' => $deep['flows']['latest']['flow_value_cr']] : null,
            'sector_fund_flow' => ($deep['sector']['available'] ?? false) ? ['signal' => $deep['sector']['signal'], 'return_20d_vs_sector' => [$deep['sector']['return_20'], $deep['sector']['sector_median_20']]] : null,
            'screener_pros' => $f['pros'] ?? null,
            'screener_cons' => $f['cons'] ?? null,
            'annual_report_findings' => isset($docs['annual_report']) ? $this->trimDeep($docs['annual_report']['analysis'], 2600) : null,
            'latest_call_findings' => isset($docs['call']) ? $this->trimDeep($docs['call']['analysis'], 1800) : null,
        ], fn ($value) => $value !== null && $value !== []);
    }

    /**
     * Shorten a nested findings array to roughly a character budget (JSON), keeping its shape.
     */
    private function trimDeep(array $data, int $budget): array
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        while (strlen($json) > $budget && $data !== []) {
            array_walk_recursive($data, function (&$value): void {
                if (is_string($value) && mb_strlen($value) > 120) {
                    $value = mb_substr($value, 0, (int) (mb_strlen($value) * 0.7)).'…';
                }
            });
            $shorter = json_encode($data, JSON_UNESCAPED_UNICODE);
            if (strlen($shorter) >= strlen($json)) {
                break;
            }
            $json = $shorter;
        }

        return $data;
    }

    /**
     * Add the AI analyst's judgement to the sections it belongs in. Every block is marked "ai" so it
     * is shown as the analyst's view; outside facts carry their own "AI knowledge" or "Web" tag.
     *
     * @param  array<int, array<string, mixed>>  $sections
     * @return array<int, array<string, mixed>>
     */
    private function withAnalystView(array $sections, array $c): array
    {
        $a = $c['a'];
        if ($a === []) {
            return $sections;
        }
        $b = (array) ($a['business'] ?? []);
        $mg = (array) ($a['management'] ?? []);
        $o = (array) ($a['outlook'] ?? []);
        $v = (array) ($a['verdict'] ?? []);
        $score = fn (?array $item, string $label) => is_array($item) && isset($item['score']) ? [$label, ((int) $item['score']).' / 10', (string) ($item['why'] ?? '')] : null;
        $tagged = fn ($items) => array_values(array_filter(array_map(fn ($item) => is_array($item) ? ['text' => $this->text($item['text'] ?? null), 'source' => strtolower((string) ($item['source'] ?? 'ai'))] : ['text' => $this->text($item), 'source' => 'ai'], (array) $items), fn ($item) => $item['text'] !== ''));
        $ratings = fn (array $rows) => ['type' => 'table', 'ai' => true, 'headers' => ['Assessment', 'Score', 'Why'], 'rows' => array_values(array_filter($rows))];

        $add = [];
        $add[1] = array_values(array_filter([
            $ratings([$score($b['business_quality'] ?? null, 'Business quality'), $score($b['moat'] ?? null, 'Competitive moat'), $score($mg['management'] ?? null, 'Management quality'), $score($mg['balance_sheet'] ?? null, 'Financial strength')]),
        ], fn ($block) => $block['rows'] !== []));
        $add[2] = array_values(array_filter([
            $this->text($b['business_model'] ?? null) !== '' ? ['type' => 'paragraph', 'ai' => true, 'text' => $this->text($b['business_model'])] : null,
            $this->text($b['revenue_character'] ?? null) !== '' ? ['type' => 'paragraph', 'ai' => true, 'text' => $this->text($b['revenue_character'])] : null,
            $this->list($b['characteristics'] ?? []) !== [] ? ['type' => 'bullets', 'ai' => true, 'items' => $this->list($b['characteristics'])] : null,
            isset($b['customer_concentration']['level']) ? ['type' => 'metrics', 'ai' => true, 'items' => [['Customer concentration risk', strtoupper((string) $b['customer_concentration']['level']).': '.$this->text($b['customer_concentration']['why'] ?? null)]]] : null,
            $this->list($b['competitive_advantages'] ?? []) !== [] ? ['type' => 'heading', 'ai' => true, 'text' => 'Competitive advantages'] : null,
            $this->list($b['competitive_advantages'] ?? []) !== [] ? ['type' => 'bullets', 'ai' => true, 'items' => $this->list($b['competitive_advantages'])] : null,
        ]));
        $industry = (array) ($b['industry'] ?? []);
        $rows = array_values(array_filter(array_map(fn ($row) => is_array($row) && $this->text($row['parameter'] ?? null) !== '' ? [$this->text($row['parameter']), $this->text($row['value'] ?? null) ?: '—', $this->sourceLabel($row['source'] ?? 'ai')] : null, (array) ($industry['rows'] ?? []))));
        $add[5] = array_values(array_filter([
            $rows !== [] ? ['type' => 'table', 'ai' => true, 'headers' => ['Industry parameter', 'Value', 'Source'], 'rows' => $rows] : null,
            $tagged($industry['tailwinds'] ?? []) !== [] ? ['type' => 'heading', 'ai' => true, 'text' => 'Tailwinds'] : null,
            $tagged($industry['tailwinds'] ?? []) !== [] ? ['type' => 'tagged', 'ai' => true, 'items' => $tagged($industry['tailwinds'])] : null,
            $tagged($industry['headwinds'] ?? []) !== [] ? ['type' => 'heading', 'ai' => true, 'text' => 'Headwinds'] : null,
            $tagged($industry['headwinds'] ?? []) !== [] ? ['type' => 'tagged', 'ai' => true, 'items' => $tagged($industry['headwinds'])] : null,
            $this->list($industry['regulation'] ?? []) !== [] ? ['type' => 'heading', 'ai' => true, 'text' => 'Regulation'] : null,
            $this->list($industry['regulation'] ?? []) !== [] ? ['type' => 'bullets', 'ai' => true, 'items' => $this->list($industry['regulation'])] : null,
            $this->text($industry['structure'] ?? null) !== '' ? ['type' => 'paragraph', 'ai' => true, 'text' => 'Industry structure: '.$this->text($industry['structure'])] : null,
            isset($industry['disruption']['level']) ? ['type' => 'callout', 'ai' => true, 'tone' => 'neutral', 'title' => 'Disruption risk: '.strtoupper((string) $industry['disruption']['level']), 'text' => implode(' · ', $this->list($industry['disruption']['risks'] ?? []))] : null,
        ]));
        $add[7] = array_values(array_filter([
            $ratings([$score($mg['management'] ?? null, 'Management quality')]),
            isset($mg['management']['capital_allocation']['verdict']) ? ['type' => 'metrics', 'ai' => true, 'items' => [['Capital allocation', strtoupper((string) $mg['management']['capital_allocation']['verdict']).': '.$this->text($mg['management']['capital_allocation']['why'] ?? null)]]] : null,
            $this->list($mg['management']['governance'] ?? []) !== [] ? ['type' => 'bullets', 'ai' => true, 'items' => $this->list($mg['management']['governance'])] : null,
        ], fn ($block) => $block !== null && ($block['type'] !== 'table' || $block['rows'] !== [])));
        $add[11] = array_values(array_filter([
            $this->list($mg['financial_reading'] ?? []) !== [] ? ['type' => 'heading', 'ai' => true, 'text' => 'What the numbers say'] : null,
            $this->list($mg['financial_reading'] ?? []) !== [] ? ['type' => 'bullets', 'ai' => true, 'items' => $this->list($mg['financial_reading'])] : null,
            isset($mg['balance_sheet']['score']) ? $ratings([$score($mg['balance_sheet'], 'Balance sheet strength')]) : null,
        ]));
        $add[12] = $this->text($mg['red_flags_comment'] ?? null) !== '' ? [['type' => 'paragraph', 'ai' => true, 'text' => $this->text($mg['red_flags_comment'])]] : [];
        $drivers = array_values(array_filter((array) ($o['growth_drivers'] ?? []), fn ($d) => is_array($d) && $this->text($d['driver'] ?? null) !== ''));
        $add[14] = array_values(array_filter([
            $drivers !== [] ? ['type' => 'table', 'ai' => true, 'headers' => ['Growth driver', 'Description', 'Impact', 'Probability', 'Timeline'], 'rows' => array_map(fn ($d) => [$this->text($d['driver']), $this->text($d['description'] ?? null), strtoupper($this->text($d['impact'] ?? null)), $this->text($d['probability'] ?? null), $this->text($d['timeline'] ?? null)], $drivers)] : null,
            $this->text($o['growth_assessment'] ?? null) !== '' ? ['type' => 'paragraph', 'ai' => true, 'text' => 'Assessment: '.$this->text($o['growth_assessment'])] : null,
        ]));
        $add[15] = isset($mg['valuation']['verdict']) ? [['type' => 'callout', 'ai' => true, 'opinion' => true, 'tone' => 'neutral', 'title' => 'Valuation view: '.strtoupper((string) $mg['valuation']['verdict']), 'text' => $this->text($mg['valuation']['why'] ?? null)]] : [];
        $cases = array_values(array_filter((array) ($o['scenarios'] ?? []), fn ($x) => is_array($x) && isset($x['case'])));
        $add[17] = $cases === [] ? [] : [
            ['type' => 'heading', 'ai' => true, 'opinion' => true, 'text' => "Analyst's scenarios (next financial year)"],
            ['type' => 'table', 'ai' => true, 'opinion' => true, 'headers' => ['Case', 'Probability', 'Revenue (₹ cr)', 'Net margin', 'EPS', 'Valuation', 'Value / share', 'vs today'], 'rows' => array_map(fn ($x) => [
                $x['case'], $x['probability'].'%', $this->num($x['revenue_cr']), $this->pct($x['pat_margin_pct']), $x['eps'] !== null ? $this->rupee($x['eps']) : '—',
                $this->times($x['multiple']).' '.($x['method'] === 'PB' ? 'book' : 'earnings').(($x['multiple_capped'] ?? false) ? ' (capped)' : ''), $x['value'] !== null ? $this->rupee($x['value']) : '—', $this->pct($x['upside_pct']),
            ], $cases)],
            ['type' => 'bullets', 'ai' => true, 'opinion' => true, 'items' => array_values(array_filter(array_map(fn ($x) => $x['rationale'] !== '' ? $x['case'].': '.$x['rationale'] : null, $cases)))],
            ['type' => 'paragraph', 'opinion' => true, 'text' => 'The analyst chose the revenue, margin and multiple; EPS and value per share are calculated from the actual share count. Multiples are kept within sensible bounds (P/E 5-60x, P/B 0.3-8x); "capped" marks where the analyst asked for more. The mechanical model above is a cross-check.'],
        ];
        $add[18] = $this->text($v['variant_perception'] ?? null) !== '' && $c['narrative']['written_by'] !== 'AI analyst' ? [['type' => 'paragraph', 'ai' => true, 'opinion' => true, 'text' => $this->text($v['variant_perception'])]] : [];
        $risks = array_values(array_filter((array) ($o['risks'] ?? []), fn ($r) => is_array($r) && $this->text($r['risk'] ?? null) !== ''));
        $add[19] = $risks === [] ? [] : [
            ['type' => 'heading', 'ai' => true, 'text' => 'Risk matrix'],
            ['type' => 'table', 'ai' => true, 'headers' => ['Risk', 'Description', 'Severity', 'Probability'], 'rows' => array_map(fn ($r) => [$this->text($r['risk']), $this->text($r['description'] ?? null), strtoupper($this->text($r['severity'] ?? null)), $this->text($r['probability'] ?? null)], $risks)],
        ];
        $wealth = (array) ($v['wealth_creation'] ?? []);
        $add[20] = array_values(array_filter([
            $this->text($v['final_view'] ?? null) !== '' ? ['type' => 'paragraph', 'ai' => true, 'opinion' => true, 'text' => $this->text($v['final_view'])] : null,
            $this->list($v['key_triggers'] ?? []) !== [] || $this->list($v['key_risks'] ?? []) !== [] ? ['type' => 'columns', 'ai' => true, 'columns' => [['title' => 'Key triggers', 'tone' => 'positive', 'items' => $this->list($v['key_triggers'] ?? [])], ['title' => 'Key risks', 'tone' => 'negative', 'items' => $this->list($v['key_risks'] ?? [])]]] : null,
            isset($wealth['multibagger_pct']) ? ['type' => 'metrics', 'ai' => true, 'opinion' => true, 'items' => [['10-year: chance of a multibagger (2x+)', ((int) $wealth['multibagger_pct']).'%'], ['Chance of 5x', ((int) ($wealth['five_x_pct'] ?? 0)).'%'], ['Chance of 10x', ((int) ($wealth['ten_x_pct'] ?? 0)).'%']]] : null,
            $this->list($wealth['assumptions'] ?? []) !== [] ? ['type' => 'bullets', 'ai' => true, 'opinion' => true, 'items' => $this->list($wealth['assumptions'])] : null,
            isset($v['allocation_answer']['answer']) ? ['type' => 'callout', 'ai' => true, 'admin' => true, 'tone' => strtoupper((string) $v['allocation_answer']['answer']) === 'YES' ? 'positive' : 'neutral', 'title' => "Analyst's answer: would I allocate capital today? ".strtoupper((string) $v['allocation_answer']['answer']), 'text' => $this->text($v['allocation_answer']['why'] ?? null)] : null,
        ]));

        // Where the analyst supplies industry, market or unit-economics context, drop the "awaiting" note.
        $replacesAwaiting = [3 => $add[2] !== [], 5 => $add[5] !== [], 6 => $add[5] !== []];
        foreach ($sections as &$section) {
            $number = $section['number'];
            if ($replacesAwaiting[$number] ?? false) {
                $section['blocks'] = array_values(array_filter($section['blocks'], fn ($block) => $block['type'] !== 'awaiting'));
            }
            if (($add[$number] ?? []) !== []) {
                $section['blocks'] = [...$section['blocks'], ['type' => 'heading', 'ai' => true, 'text' => 'Analyst view'], ...$add[$number]];
                if ($section['status'] === 'awaiting') {
                    $section['status'] = 'partial';
                }
            }
        }
        unset($section);

        return $sections;
    }

    private function sourceLabel(mixed $source): string
    {
        return match (strtolower((string) $source)) {
            'company' => 'Company data',
            'web' => 'Web search',
            default => 'AI knowledge',
        };
    }

    // ---------------------------------------------------------------- data

    /**
     * @return array<string, mixed>
     */
    private function metrics(array $f, array $bars): array
    {
        [$years, $annual, $ttm] = $this->annualSeries($f);
        $balance = $f['balance']['rows'] ?? [];
        $cash = $f['cashflow']['rows'] ?? [];
        $ratios = $f['ratios']['rows'] ?? [];
        $holding = $f['shareholding']['rows'] ?? [];
        $top = $f['top'] ?? [];
        $last = fn (array $values) => $this->lastValue($values);

        $sales = $this->pick($annual, ['Sales', 'Revenue']);
        $ebitda = $this->pick($annual, ['Operating Profit', 'Financing Profit']);
        $pat = $this->pick($annual, ['Net Profit']);
        // Balance sheet, cash flow and ratio tables can have a different set of columns (the balance
        // sheet adds the latest half-year), so line them up with the P&L years by period name.
        $byYear = fn (array $series, string $table) => $this->alignByLabel($series, $f[$table]['periods'] ?? [], $years);
        $rawCapital = $this->pick($balance, ['Equity Capital']);
        $rawEquity = array_map(fn ($capital, $reserves) => $capital !== null && $reserves !== null ? $capital + $reserves : null, $rawCapital, $this->pick($balance, ['Reserves']));
        $rawBorrowings = $this->pick($balance, ['Borrowings', 'Borrowing']);
        $equity = $byYear($rawEquity, 'balance');
        $borrowings = $byYear($rawBorrowings, 'balance');
        $price = $top['price'] ?? (end($bars)['close'] ?? null);

        $m = [
            'price' => $price,
            'market_cap_cr' => $top['market_cap_cr'] ?? null,
            'pe' => $top['pe'] ?? null,
            'book_value' => $top['book_value'] ?? null,
            'pb' => ($top['book_value'] ?? 0) > 0 && $price ? round($price / $top['book_value'], 2) : null,
            'roe' => $top['roe'] ?? null,
            'roce' => $top['roce'] ?? null,
            'dividend_yield' => $top['dividend_yield'] ?? null,
            'high_52w' => $top['high_52w'] ?? null,
            'low_52w' => $top['low_52w'] ?? null,
            'years' => $years,
            'sales' => $sales,
            'ebitda' => $ebitda,
            'pat' => $pat,
            'opm' => $this->pick($annual, ['OPM %', 'Financing Margin %']),
            'eps' => $this->pick($annual, ['EPS in Rs']),
            'payout' => $this->pick($annual, ['Dividend Payout %']),
            'other_income' => $this->pick($annual, ['Other Income']),
            'interest' => $this->pick($annual, ['Interest']),
            'pbt' => $this->pick($annual, ['Profit before tax']),
            'tax' => $this->pick($annual, ['Tax %']),
            'sales_ttm' => $ttm['Sales'] ?? $ttm['Revenue'] ?? $last($sales),
            'ebitda_ttm' => $ttm['Operating Profit'] ?? $ttm['Financing Profit'] ?? $last($ebitda),
            'pat_ttm' => $ttm['Net Profit'] ?? $last($pat),
            'eps_ttm' => $ttm['EPS in Rs'] ?? $last($this->pick($annual, ['EPS in Rs'])),
            'equity' => $equity,
            'equity_capital' => $byYear($rawCapital, 'balance'),
            'borrowings' => $borrowings,
            'cwip' => $byYear($this->pick($balance, ['CWIP']), 'balance'),
            'total_assets' => $byYear($this->pick($balance, ['Total Assets']), 'balance'),
            'cfo' => $byYear($this->pick($cash, ['Cash from Operating Activity']), 'cashflow'),
            'cfi' => $byYear($this->pick($cash, ['Cash from Investing Activity']), 'cashflow'),
            'cff' => $byYear($this->pick($cash, ['Cash from Financing Activity']), 'cashflow'),
            'fcf' => $byYear($this->pick($cash, ['Free Cash Flow']), 'cashflow'),
            'cfo_ebitda' => $byYear($this->pick($cash, ['CFO/EBITDA']), 'cashflow'),
            'debtor_days' => $byYear($this->pick($ratios, ['Debtor Days']), 'ratios'),
            'inventory_days' => $byYear($this->pick($ratios, ['Inventory Days']), 'ratios'),
            'payable_days' => $byYear($this->pick($ratios, ['Days Payable']), 'ratios'),
            'ccc' => $byYear($this->pick($ratios, ['Cash Conversion Cycle']), 'ratios'),
            'wc_days' => $byYear($this->pick($ratios, ['Working Capital Days']), 'ratios'),
            'roce_series' => $byYear($this->pick($ratios, ['ROCE %']), 'ratios'),
            'promoters' => $this->pick($holding, ['Promoters']),
            'fii' => $this->pick($holding, ['FIIs']),
            'dii' => $this->pick($holding, ['DIIs']),
            'public' => $this->pick($holding, ['Public']),
            'shareholders' => $this->pick($holding, ['No. of Shareholders']),
            'holding_periods' => $f['shareholding']['periods'] ?? [],
            'growth' => $f['growth'] ?? [],
            'quarters' => $f['quarters'] ?? ['periods' => [], 'rows' => []],
        ];

        $this->deriveMissingRatios($m, $bars, $last($rawEquity));

        // Leverage uses the most recent balance sheet, including a half-year one.
        $latestEquity = $last($rawEquity);
        $latestDebt = $last($rawBorrowings) ?? 0.0;
        $m['debt_equity'] = $latestEquity ? round($latestDebt / $latestEquity, 2) : null;
        $interest = $last($m['interest']);
        $pbt = $last($m['pbt']);
        $m['interest_cover'] = $interest > 0 && $pbt !== null ? round(($pbt + $interest) / $interest, 1) : null;
        $m['ev'] = $m['market_cap_cr'] !== null ? $m['market_cap_cr'] + $latestDebt : null;
        $m['ev_ebitda'] = $m['ev'] && $m['ebitda_ttm'] > 0 ? round($m['ev'] / $m['ebitda_ttm'], 1) : null;
        $m['ps'] = $m['market_cap_cr'] && $m['sales_ttm'] > 0 ? round($m['market_cap_cr'] / $m['sales_ttm'], 2) : null;
        $m['sales_cagr_3'] = $m['growth']['sales']['3_years'] ?? ResearchAnalytics::cagr($sales, 3);
        $m['sales_cagr_5'] = $m['growth']['sales']['5_years'] ?? ResearchAnalytics::cagr($sales, 5);
        $m['profit_cagr_3'] = $m['growth']['profit']['3_years'] ?? ResearchAnalytics::cagr($pat, 3);
        $m['profit_cagr_5'] = $m['growth']['profit']['5_years'] ?? ResearchAnalytics::cagr($pat, 5);
        $growthForPeg = $m['profit_cagr_3'] ?? $m['profit_cagr_5'];
        $m['peg'] = $m['pe'] > 0 && $growthForPeg > 0 ? round($m['pe'] / $growthForPeg, 2) : null;
        $m['earnings_yield'] = $m['pe'] > 0 ? round(100 / $m['pe'], 2) : null;
        $m['implied_growth'] = ResearchAnalytics::impliedGrowth($m['pe'], self::COST_OF_EQUITY);

        return $m;
    }

    /**
     * Some company pages (often recent listings) leave the headline ratios blank. Work them out from
     * the published statements and the latest close instead: shares = profit ÷ EPS.
     */
    private function deriveMissingRatios(array &$m, array $bars, ?float $latestEquity): void
    {
        $m['derived_ratios'] = false;
        $lastClose = $bars !== [] ? (float) end($bars)['close'] : null;
        if ($m['price'] === null && $lastClose !== null) {
            $m['price'] = $lastClose;
            $m['derived_ratios'] = true;
        }
        $pat = $this->lastValue($m['pat']);
        $eps = $this->lastValue($m['eps']);
        $shares = $pat > 0 && $eps > 0 ? $pat / $eps : null;
        if ($m['price'] === null || $shares === null) {
            return;
        }

        $fill = function (string $key, ?float $value) use (&$m): void {
            if ($m[$key] === null && $value !== null) {
                $m[$key] = $value;
                $m['derived_ratios'] = true;
            }
        };
        $fill('market_cap_cr', round($m['price'] * $shares));
        $fill('pe', $m['eps_ttm'] > 0 ? round($m['price'] / $m['eps_ttm'], 1) : null);
        $fill('book_value', $latestEquity > 0 ? round($latestEquity / $shares, 1) : null);
        $fill('roe', $latestEquity > 0 ? round($pat / $latestEquity * 100, 1) : null);
        $fill('roce', $this->lastValue($m['roce_series']));
        $payout = $this->lastValue($m['payout']);
        $fill('dividend_yield', $payout !== null ? round($payout / 100 * $eps / $m['price'] * 100, 2) : null);
        $year = array_slice($bars, -250);
        $fill('high_52w', $year !== [] ? max(array_column($year, 'high')) : null);
        $fill('low_52w', $year !== [] ? min(array_column($year, 'low')) : null);
        if ($m['pb'] === null && $m['book_value'] > 0) {
            $m['pb'] = round($m['price'] / $m['book_value'], 2);
        }
    }

    /**
     * Annual P&L rows without the trailing-twelve-months column, which is returned separately.
     *
     * @return array{0: array<int, string>, 1: array<string, array<int, float|null>>, 2: array<string, float|null>}
     */
    private function annualSeries(array $f): array
    {
        $periods = $f['annual']['periods'] ?? [];
        $ttmIndex = array_search('TTM', $periods, true);
        $rows = [];
        $ttm = [];
        foreach ($f['annual']['rows'] ?? [] as $label => $values) {
            if ($ttmIndex !== false) {
                $ttm[$label] = $values[$ttmIndex] ?? null;
                unset($values[$ttmIndex]);
            }
            $rows[$label] = array_values($values);
        }
        if ($ttmIndex !== false) {
            unset($periods[$ttmIndex]);
        }

        return [array_values(array_map(fn (string $period): string => trim(str_replace('(S)', '', $period)), $periods)), $rows, $ttm];
    }

    /**
     * @param  array<string, array<int, float|null>>  $rows
     * @param  array<int, string>  $names
     * @return array<int, float|null>
     */
    private function pick(array $rows, array $names): array
    {
        foreach ($names as $name) {
            if (isset($rows[$name])) {
                return array_values($rows[$name]);
            }
        }

        return [];
    }

    private function lastValue(array $values): ?float
    {
        for ($i = count($values) - 1; $i >= 0; $i--) {
            if ($values[$i] !== null) {
                return (float) $values[$i];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function technicals(array $bars, array $nifty): array
    {
        if (count($bars) < 30) {
            return ['available' => false];
        }
        $closes = array_column($bars, 'close');
        $last = (float) end($closes);
        $year = array_slice($bars, -250);
        $high = max(array_column($year, 'high'));
        $low = min(array_column($year, 'low'));
        $sma = fn (int $period) => ResearchAnalytics::sma($closes, $period);
        $ago = fn (array $series, int $sessions) => count($series) > $sessions ? $series[count($series) - 1 - $sessions] : null;
        $niftyCloses = array_column($nifty, 'close');
        $stockReturn = ($start = $ago($closes, min(250, count($closes) - 1))) ? ($last / $start - 1) * 100 : null;
        $niftyReturn = count($niftyCloses) > 250 && ($start = $ago($niftyCloses, 250)) ? ((float) end($niftyCloses) / $start - 1) * 100 : null;
        $volumes = array_column($bars, 'volume');
        $vol20 = array_sum(array_slice($volumes, -20)) / 20;
        $vol100 = array_sum(array_slice($volumes, -100)) / max(1, min(100, count($volumes)));

        $t = [
            'available' => true,
            'last' => $last,
            'as_of' => end($bars)['date'],
            'sessions' => count($bars),
            'sma20' => $sma(20),
            'sma50' => $sma(50),
            'sma200' => $sma(200),
            'rsi' => ResearchAnalytics::rsi($closes),
            'adx' => ResearchAnalytics::adx($bars),
            'high_52w' => $high,
            'low_52w' => $low,
            'from_high_pct' => round(($last / $high - 1) * 100, 1),
            'from_low_pct' => round(($last / $low - 1) * 100, 1),
            'return_1y' => $stockReturn !== null ? round($stockReturn, 1) : null,
            'nifty_1y' => $niftyReturn !== null ? round($niftyReturn, 1) : null,
            'beta' => ResearchAnalytics::beta(array_column($bars, 'close', 'date'), array_column($nifty, 'close', 'date')),
            'volume_trend' => $vol100 > 0 ? round($vol20 / $vol100, 2) : null,
            'levels' => ResearchAnalytics::levels(array_slice($bars, -120)),
        ];

        $points = 0;
        $points += $t['sma50'] && $last > $t['sma50'] ? 1 : 0;
        $points += $t['sma200'] && $last > $t['sma200'] ? 1 : 0;
        $points += $t['sma50'] && $t['sma200'] && $t['sma50'] > $t['sma200'] ? 1 : 0;
        $points += $t['rsi'] !== null && $t['rsi'] >= 50 && $t['rsi'] <= 72 ? 1 : 0;
        $points += $t['adx'] !== null && $t['adx'] >= 25 && $t['sma50'] && $last > $t['sma50'] ? 1 : 0;
        $t['verdict'] = $points >= 4 ? 'Uptrend' : ($points >= 2 ? 'Mixed' : 'Downtrend');
        $t['points'] = $points;

        return $t;
    }

    /**
     * Six factor scores out of 10 from the published numbers (rules shown in the report).
     *
     * @return array<string, float|null>
     */
    private function scores(array $m, array $tech, array $deep): array
    {
        $band = function (?float $value, array $steps, float $else) {
            if ($value === null) {
                return null;
            }
            foreach ($steps as [$threshold, $score]) {
                if ($value >= $threshold) {
                    return $score;
                }
            }

            return $else;
        };
        $avg = fn (array $values) => ($values = array_filter($values, fn ($v) => $v !== null)) ? round(array_sum($values) / count($values), 1) : null;
        $recent = fn (array $values, int $n = 5) => array_slice(array_values(array_filter($values, fn ($v) => $v !== null)), -$n);

        $opmAvg = ($o = $recent($m['opm'])) ? array_sum($o) / count($o) : null;
        $roceAvg = ($r = $recent($m['roce_series'])) ? array_sum($r) / count($r) : $m['roce'];
        $business = $avg([$band($opmAvg, [[25, 9], [18, 8], [12, 6.5], [7, 5]], 3), $band($roceAvg, [[22, 9], [16, 8], [12, 6.5], [8, 5]], 3)]);

        $management = null;
        if ($m['promoters'] !== []) {
            $management = 7.0;
            $promoters = array_values(array_filter($m['promoters'], fn ($v) => $v !== null));
            $management += end($promoters) >= 50 ? 1 : (end($promoters) < 30 ? -1 : 0);
            $change = end($promoters) - $promoters[0];
            $management += $change <= -5 ? -2 : ($change <= -2 ? -1 : 0);
            $capital = array_values(array_filter($m['equity_capital'], fn ($v) => $v !== null));
            if (count($capital) >= 5 && $capital[count($capital) - 5] > 0) {
                $dilution = end($capital) / $capital[count($capital) - 5] - 1;
                $management += $dilution > 0.25 ? -2 : ($dilution > 0.05 ? -1 : 0);
            }
            $management += ($this->lastValue($m['payout']) ?? 0) > 0 ? 0.5 : 0;
            $management = max(1, min(10, $management));
        }

        $financial = null;
        if ($m['debt_equity'] !== null) {
            $financial = match (true) {
                $m['debt_equity'] < 0.1 => 9.0,
                $m['debt_equity'] < 0.5 => 8.0,
                $m['debt_equity'] < 1 => 6.0,
                $m['debt_equity'] < 2 => 4.0,
                default => 2.0,
            };
            $financial += $m['interest_cover'] !== null ? ($m['interest_cover'] >= 10 ? 1 : ($m['interest_cover'] < 3 ? -2 : 0)) : 0;
            $cfo = $recent($m['cfo']);
            $financial += $cfo !== [] ? (count(array_filter($cfo, fn ($v) => $v > 0)) >= count($cfo) - 1 ? 1 : -1) : 0;
            $financial = max(1, min(10, $financial));
        }

        $growth = $avg([$band($m['sales_cagr_3'], [[30, 9], [20, 8], [12, 6.5], [5, 5], [0, 4]], 2), $band($m['profit_cagr_3'], [[30, 9], [20, 8], [12, 6.5], [5, 5], [0, 4]], 2)]);

        $valuation = match (true) {
            $m['pe'] === null || $m['pe'] <= 0 => $m['pe'] === null ? null : 3.0,
            $m['peg'] === null => $m['pe'] < 15 ? 7.0 : ($m['pe'] < 30 ? 5.0 : 3.0),
            $m['peg'] < 1 => 8.0,
            $m['peg'] < 1.5 => 7.0,
            $m['peg'] < 2 => 5.5,
            $m['peg'] < 3 => 4.0,
            default => 2.5,
        };

        $risk = 6.0;
        if ($tech['available'] ?? false) {
            $risk += $tech['beta'] !== null ? ($tech['beta'] < 0.8 ? 1 : ($tech['beta'] > 1.3 ? -1 : 0)) : 0;
            $risk += $tech['from_high_pct'] < -35 ? -1 : 0;
        }
        $deepRisk = $deep['risk'] ?? [];
        if ($deepRisk['available'] ?? false) {
            $risk += $deepRisk['volatility_annual_pct'] > 55 ? -1 : ($deepRisk['volatility_annual_pct'] < 25 ? 1 : 0);
            $risk += $deepRisk['avg_turnover_cr'] < 1 ? -2 : ($deepRisk['avg_turnover_cr'] > 50 ? 1 : 0);
        }
        $risk += ($m['debt_equity'] ?? 0) > 1 ? -1 : 0;
        $risk = max(1, min(10, $risk));

        $weights = ['business' => 20, 'management' => 15, 'financial' => 20, 'growth' => 20, 'valuation' => 15, 'risk' => 10];
        $scores = compact('business', 'management', 'financial', 'growth', 'valuation', 'risk');
        $sum = 0.0;
        $weightSum = 0;
        foreach ($weights as $key => $weight) {
            if ($scores[$key] !== null) {
                $sum += $scores[$key] * $weight;
                $weightSum += $weight;
            }
        }
        $scores['overall'] = $weightSum >= 50 ? round($sum / $weightSum, 1) : null;

        return $scores;
    }

    /**
     * @return array<int, array{check: string, status: string, detail: string, link?: string|null}>
     */
    private function forensics(array $m, array $f, array $docs = []): array
    {
        $checks = [];
        $add = function (string $check, string $status, string $detail, ?string $link = null) use (&$checks): void {
            $checks[] = ['check' => $check, 'status' => $status, 'detail' => $detail, 'link' => $link];
        };
        $recent = fn (array $values, int $n = 5) => array_slice(array_values(array_filter($values, fn ($v) => $v !== null)), -$n);

        $cfo = $recent($m['cfo']);
        $pat = $recent($m['pat'], count($cfo));
        if ($cfo !== [] && array_sum($pat) > 0) {
            $ratio = array_sum($cfo) / array_sum($pat);
            $add('Cash conversion (operating cash ÷ profit, last '.count($cfo).' years)', $ratio >= 0.8 ? 'Pass' : ($ratio >= 0.5 ? 'Watch' : 'Flag'), sprintf('%.2fx: %s', $ratio, $ratio >= 0.8 ? 'profits are backed by cash' : 'a large part of reported profit has not turned into cash'));
        }
        foreach ([['debtor_days', 'Receivable days'], ['inventory_days', 'Inventory days']] as [$key, $label]) {
            $series = $recent($m[$key], 4);
            if (count($series) >= 3 && $series[0] > 0) {
                $change = end($series) / $series[0] - 1;
                $add($label.' trend', $change > 0.6 ? 'Flag' : ($change > 0.3 ? 'Watch' : 'Pass'), sprintf('%d → %d days over %d years', $series[0], end($series), count($series) - 1));
            }
        }
        $capital = $recent($m['equity_capital'], 6);
        if (count($capital) >= 3 && $capital[0] > 0) {
            $dilution = end($capital) / $capital[0] - 1;
            $add('Equity dilution', $dilution > 0.25 ? 'Flag' : ($dilution > 0.05 ? 'Watch' : 'Pass'), $dilution > 0.005 ? sprintf('Share capital up %.0f%% over %d years', $dilution * 100, count($capital) - 1) : 'No new shares issued over the period shown');
        }
        $promoters = array_values(array_filter($m['promoters'], fn ($v) => $v !== null));
        if (count($promoters) >= 2) {
            $drop = end($promoters) - $promoters[0];
            $add('Promoter holding', $drop <= -5 ? 'Flag' : ($drop <= -2 ? 'Watch' : 'Pass'), sprintf('%.2f%% → %.2f%% since %s', $promoters[0], end($promoters), $m['holding_periods'][0] ?? 'the first period shown'));
        }
        $fcf = $recent($m['fcf']);
        if ($fcf !== []) {
            $negative = count(array_filter($fcf, fn ($v) => $v < 0));
            $add('Free cash flow', $negative >= 3 ? 'Watch' : 'Pass', "{$negative} of the last ".count($fcf).' years had negative free cash flow');
        }
        $borrowings = $recent($m['borrowings'], 4);
        $sales = $recent($m['sales'], 4);
        if (count($borrowings) >= 3 && count($sales) >= 3 && $borrowings[0] > 0 && $sales[0] > 0) {
            $debtGrowth = end($borrowings) / $borrowings[0] - 1;
            $salesGrowth = end($sales) / $sales[0] - 1;
            $add('Debt vs sales growth', $debtGrowth > $salesGrowth + 0.3 ? 'Watch' : 'Pass', sprintf('Borrowings %+.0f%%, sales %+.0f%% over %d years', $debtGrowth * 100, $salesGrowth * 100, count($sales) - 1));
        }
        $otherIncome = $this->lastValue($m['other_income']);
        $pbt = $this->lastValue($m['pbt']);
        if ($otherIncome !== null && $pbt > 0) {
            $share = $otherIncome / $pbt;
            $add('Other income in profit', $share > 0.3 ? 'Watch' : 'Pass', sprintf('%.0f%% of pre-tax profit came from other income in the latest year', $share * 100));
        }
        $tax = $this->lastValue($m['tax']);
        if ($tax !== null && $pbt > 0) {
            $add('Tax rate', $tax < 15 ? 'Watch' : 'Pass', sprintf('%.0f%% effective tax rate in the latest year%s', $tax, $tax < 15 ? ' (low: check for one-off credits)' : ''));
        }
        $annualReport = $f['documents']['annual_reports'][0]['url'] ?? null;
        $governance = $docs['annual_report']['analysis']['governance'] ?? [];
        $statusFor = ['none' => 'Pass', 'watch' => 'Watch', 'flag' => 'Flag'];
        foreach (['promoter_pledge' => 'Promoter share pledge', 'auditor_remarks' => 'Auditor changes or qualifications', 'contingent_liabilities' => 'Contingent liabilities', 'related_party_transactions' => 'Related-party transactions'] as $key => $item) {
            $finding = $governance[$key] ?? [];
            $text = is_array($finding) ? trim((string) ($finding['finding'] ?? '')) : '';
            // Without separate remarks, the audit opinion itself answers the auditor check.
            $opinion = trim((string) ($governance['auditor']['opinion'] ?? ''));
            if ($key === 'auditor_remarks' && $text === '' && $opinion !== '') {
                $qualified = preg_match('/(qualified|adverse|disclaimer)/i', $opinion) === 1 && preg_match('/(unqualified|unmodified)/i', $opinion) !== 1;
                $finding = ['concern' => $qualified ? 'flag' : 'none'];
                $text = 'Audit opinion: '.$opinion.(($governance['auditor']['name'] ?? '') !== '' ? ' ('.$governance['auditor']['name'].')' : '');
            }
            if ($text !== '') {
                $add($item, $statusFor[strtolower((string) ($finding['concern'] ?? 'watch'))] ?? 'Watch', $text.' (from '.$docs['annual_report']['title'].')', $docs['annual_report']['url']);
            } else {
                $add($item, self::AWAITING, 'Not found in the annual report pages read: check the latest annual report and shareholding pattern.', $annualReport);
            }
        }

        return $checks;
    }

    /**
     * Bear, base and bull values two years out from trailing earnings, with stated assumptions.
     *
     * @return array<string, mixed>|null
     */
    private function scenarios(array $m, array $peers = []): ?array
    {
        $eps = $m['eps_ttm'];
        $pe = $m['pe'];
        if ($eps === null || $eps <= 0 || $pe === null || $pe <= 0 || ! $m['price']) {
            return null;
        }
        $history = $m['profit_cagr_3'] ?? $m['profit_cagr_5'] ?? $m['sales_cagr_3'] ?? 10.0;
        $base = max(0, min(30, $history));
        // Base-case P/E: anchored on the peers' median P/E (today's own P/E without peers). It is
        // never below what growth justifies (a PEG of 1.5, at least 15x) or 80% of that anchor, and
        // never above today's P/E or 60x. A slow-growing quality business is not marked down to a
        // value-stock multiple, and an expensive one is not assumed to stay expensive.
        $peerPes = array_values(array_filter(array_column($peers, 'pe'), fn ($value) => $value !== null && $value > 0 && $value < 150));
        sort($peerPes);
        $anchor = $peerPes !== [] ? $peerPes[intdiv(count($peerPes), 2)] : $pe;
        $basePe = max(8, min($pe, 60, max(15, 1.5 * $base, 0.8 * $anchor)));
        $cases = [
            'Bear' => ['growth' => max(-10, $base - 12), 'pe' => round($basePe * 0.7, 1), 'probability' => 25],
            'Base' => ['growth' => round($base, 1), 'pe' => round($basePe, 1), 'probability' => 50],
            'Bull' => ['growth' => min(45, $base + 10), 'pe' => round($basePe * 1.15, 1), 'probability' => 25],
        ];
        $weighted = 0.0;
        foreach ($cases as $name => &$case) {
            $case['eps'] = round($eps * (1 + $case['growth'] / 100) ** 2, 2);
            $case['value'] = round($case['eps'] * $case['pe']);
            $case['upside_pct'] = round(($case['value'] / $m['price'] - 1) * 100, 1);
            $weighted += $case['value'] * $case['probability'] / 100;
        }
        unset($case);

        return [
            'cases' => $cases,
            'weighted_value' => round($weighted),
            'weighted_upside_pct' => round(($weighted / $m['price'] - 1) * 100, 1),
            'eps_ttm' => $eps,
            'history_growth' => $history,
            'peer_pe' => $peerPes !== [] ? $anchor : null,
        ];
    }

    /**
     * The admin-only call: rating, target, entry range, margin of safety and position size.
     *
     * @return array<string, mixed>
     */
    private function verdict(array $m, array $scores, ?array $scenarios, array $tech): array
    {
        $score = $scores['overall'];
        $riskProfile = match (true) {
            ($scores['risk'] ?? 6) >= 7 => 'Low–Moderate',
            ($scores['risk'] ?? 6) >= 5 => 'Moderate',
            default => 'High',
        };
        if ($scenarios === null || $score === null) {
            return ['rating' => null, 'target' => null, 'upside_pct' => null, 'risk_profile' => $riskProfile, 'reason' => 'Not enough published earnings data for a valuation-based call.'];
        }
        $expected = $scenarios['weighted_upside_pct'];
        $rating = match (true) {
            $expected >= 40 && $score >= 6.5 => 'Strong Buy',
            $expected >= 15 && $score >= 5.5 => 'Buy',
            $expected >= -10 => 'Hold',
            $expected >= -25 => 'Reduce',
            default => 'Sell',
        };
        $target = $scenarios['weighted_value'];

        return [
            'rating' => $rating,
            'target' => $target,
            'upside_pct' => $expected,
            'risk_profile' => $riskProfile,
            'entry_low' => round($target / 1.35),
            'entry_high' => round($target / 1.2),
            'margin_of_safety_pct' => round((1 - $m['price'] / $target) * 100, 1),
            'position' => match (true) {
                $score >= 7.5 && ($scores['risk'] ?? 0) >= 6 => 'Core position: up to 5% of a portfolio',
                $score >= 6 => 'Satellite position: 2–3% of a portfolio',
                default => 'Watchlist or tracking position: about 1%',
            },
            'technical' => $tech['verdict'] ?? null,
        ];
    }

    /**
     * Sector peers funds hold most, with their published key figures.
     *
     * @return array<int, array<string, mixed>>
     */
    private function peers(Stock $stock, bool $refresh, array $suggested = []): array
    {
        $symbols = array_values(array_filter(array_map(fn ($peer) => is_array($peer) ? strtoupper(trim((string) ($peer['nse_symbol'] ?? ''))) : '', $suggested)));
        $ids = $symbols === [] ? [] : Stock::query()->whereIn('symbol', $symbols)->where('id', '!=', $stock->id)->limit(4)->pluck('id')->all();
        if ($ids === [] && blank($stock->sector)) {
            return [];
        }
        $latest = DB::table('mutual_fund_flows')->max('holding_month');
        $ids = $ids !== [] || $latest === null ? $ids : DB::table('mutual_fund_flows')
            ->join('stocks', 'stocks.id', '=', 'mutual_fund_flows.stock_id')
            ->where('stocks.sector', $stock->sector)
            ->where('stocks.id', '!=', $stock->id)
            ->where('mutual_fund_flows.holding_month', $latest)
            ->groupBy('stocks.id')
            ->orderByRaw('SUM(mutual_fund_flows.value_cr) DESC')
            ->limit(4)
            ->pluck('stocks.id')
            ->all();

        $peers = [];
        foreach (Stock::query()->whereIn('id', $ids)->get() as $peer) {
            $needsDownload = $refresh || ! DB::table('stock_fundamentals')->where('stock_id', $peer->id)->where('fetched_at', '>=', now()->subDays(7))->exists();
            if ($needsDownload && ! app()->runningUnitTests()) {
                usleep(700_000); // be gentle with the source between company pages
            }
            $data = $this->fundamentals->forStock($peer, $refresh);
            if ($data === null) {
                continue;
            }
            $pm = $this->metrics($data, []);
            $peers[] = [
                'symbol' => $peer->symbol,
                'name' => $data['name'] ?? $peer->company_name,
                'market_cap_cr' => $pm['market_cap_cr'],
                'sales_ttm' => $pm['sales_ttm'],
                'pe' => $pm['pe'],
                'pb' => $pm['pb'],
                'roce' => $pm['roce'],
                'roe' => $pm['roe'],
                'opm' => $this->lastValue($pm['opm']),
                'sales_cagr_3' => $pm['sales_cagr_3'],
                'debt_equity' => $pm['debt_equity'],
            ];
        }

        return $peers;
    }

    // ---------------------------------------------------------------- sections

    private function executiveSummary(array $c): array
    {
        ['m' => $m, 'f' => $f, 'scores' => $s, 'narrative' => $n, 'verdict' => $v, 'tech' => $t] = $c;
        $blocks = [];
        $blocks[] = ['type' => 'paragraph', 'text' => $n['summary']];
        if ($n['thesis'] !== []) {
            $blocks[] = ['type' => 'heading', 'opinion' => true, 'text' => 'Investment thesis'];
            $blocks[] = ['type' => 'bullets', 'opinion' => true, 'items' => $n['thesis']];
        }
        if (($f['pros'] ?? []) !== [] || ($f['cons'] ?? []) !== []) {
            $blocks[] = ['type' => 'columns', 'columns' => [
                ['title' => 'Key strengths', 'tone' => 'positive', 'items' => $f['pros'] ?? []],
                ['title' => 'Key concerns', 'tone' => 'negative', 'items' => $f['cons'] ?? []],
            ], 'note' => 'Strengths and concerns as summarised by Screener.in from the published figures.'];
        }
        $blocks[] = ['type' => 'heading', 'text' => 'Valuation snapshot'];
        $blocks[] = ['type' => 'metrics', 'items' => [
            ['Market cap', $this->crore($m['market_cap_cr'])],
            ['Price', $this->rupee($m['price'])],
            ['P/E (TTM)', $this->times($m['pe'])],
            ['P/B', $this->times($m['pb'])],
            ['ROCE / ROE', $this->pct($m['roce']).' / '.$this->pct($m['roe'])],
            ['EV / EBITDA', $this->times($m['ev_ebitda'])],
            ['Dividend yield', $this->pct($m['dividend_yield'])],
            ['52-week high / low', $this->rupee($m['high_52w']).' / '.$this->rupee($m['low_52w'])],
            ['Overall score', $s['overall'] !== null ? $s['overall'].' / 10' : '—'],
            ['Technical trend', $t['verdict'] ?? '—'],
        ]];
        if ($v['rating']) {
            $blocks[] = ['type' => 'callout', 'tone' => 'gold', 'admin' => true, 'title' => 'Recommendation (admin only)', 'text' => sprintf('%s · Fair value %s (%+.1f%%) · Horizon 18–24 months · Risk %s', strtoupper($v['rating']), $this->rupee($v['target']), $v['upside_pct'], $v['risk_profile'])];
        }

        return $this->section(1, 'Executive Summary', $blocks);
    }

    private function businessDeepDive(array $c): array
    {
        $f = $c['f'];
        $blocks = [];
        if (filled($f['about'] ?? null)) {
            $blocks[] = ['type' => 'paragraph', 'text' => $f['about'], 'source' => 'Company profile (Screener.in)'];
        }
        $blocks[] = ['type' => 'metrics', 'items' => [
            ['Sector (NSE)', $c['stock']->sector ?: 'Unclassified'],
            ['Board', $c['stock']->marketCategoryLabel()],
            ['ISIN', $c['stock']->isin ?: '—'],
            ['Years of published results', (string) count($c['m']['years'])],
        ]];
        $business = $this->doc($c, 'annual_report', 'business');
        if ($business !== []) {
            if ($this->text($business['business_overview'] ?? null) !== '') {
                $blocks[] = ['type' => 'paragraph', 'text' => $this->text($business['business_overview'])];
            }
            $segments = array_values(array_filter((array) ($business['segments'] ?? []), fn ($segment) => is_array($segment) && $this->text($segment['name'] ?? null) !== ''));
            if ($segments !== []) {
                $blocks[] = ['type' => 'table', 'headers' => ['Segment', 'What the annual report says'], 'rows' => array_map(fn ($segment) => [$this->text($segment['name']), $this->text($segment['detail'] ?? null) ?: '—'], $segments)];
            }
            $blocks[] = ['type' => 'metrics', 'items' => array_values(array_filter([
                $this->text($business['customers'] ?? null) !== '' ? ['Customers', $this->text($business['customers'])] : null,
                $this->text($business['geography'] ?? null) !== '' ? ['Geography', $this->text($business['geography'])] : null,
            ]))];
            if ($this->list($business['products'] ?? []) !== []) {
                $blocks[] = ['type' => 'heading', 'text' => 'Products'];
                $blocks[] = ['type' => 'bullets', 'items' => $this->list($business['products'])];
            }
            $blocks[] = $this->sourceBlock($c, 'annual_report');
        } else {
            $blocks[] = $this->awaitingBlock('Segment revenue mix, customers, suppliers, geographic mix and critical dependencies are disclosed in the annual report and investor presentation.', $f, ['annual_reports', 'presentations']);
        }

        return $this->section(2, 'Business Deep Dive', array_values(array_filter($blocks, fn ($block) => $block['type'] !== 'metrics' || $block['items'] !== [])), $business !== [] ? 'data' : 'partial');
    }

    private function businessModel(array $c): array
    {
        $m = $c['m'];
        $rows = [];
        $years = array_slice($m['years'], -6);
        $offset = count($m['years']) - count($years);
        $assets = $m['total_assets'];
        foreach ($years as $i => $year) {
            $index = $offset + $i;
            $sales = $m['sales'][$index] ?? null;
            $rows[] = [
                $year,
                $this->num($sales),
                $this->pct($m['opm'][$index] ?? null),
                ($assets[$index] ?? null) && $sales ? $this->times(round($sales / $assets[$index], 2)) : '—',
                $this->num($m['ccc'][$index] ?? null),
            ];
        }
        $blocks = [
            ['type' => 'paragraph', 'text' => 'How efficiently the business turns sales into operating profit and how much capital it ties up per rupee of sales.'],
            ['type' => 'table', 'headers' => ['Year', 'Sales (₹ cr)', 'Operating margin', 'Asset turnover', 'Cash conversion cycle (days)'], 'rows' => $rows],
            ['type' => 'bullets', 'items' => array_values(array_filter([
                'Operating margin trend: '.ResearchAnalytics::trend(array_slice($m['opm'], -5)).'.',
                $m['wc_days'] !== [] ? 'Working-capital days trend: '.ResearchAnalytics::trend(array_slice($m['wc_days'], -5), false).' (lower is better).' : null,
            ]))],
            $this->text($this->doc($c, 'annual_report', 'business')['competitive_position'] ?? null) !== ''
                ? ['type' => 'paragraph', 'text' => 'Competitive position (annual report): '.$this->text($this->doc($c, 'annual_report', 'business')['competitive_position'])]
                : $this->awaitingBlock('Unit economics, pricing power, customer acquisition and retention are not in published financial summaries.', $c['f'], ['presentations']),
        ];

        return $this->section(3, 'Business Model & Unit Economics', $blocks, 'partial');
    }

    private function industry(array $c): array
    {
        $sector = $c['deep']['sector'] ?? ['available' => false];
        $blocks = [];
        if ($sector['available'] ?? false) {
            $blocks[] = ['type' => 'metrics', 'items' => [
                ['Sector', $sector['name']],
                ['Fund money in the sector', ($sector['signal'] ?? '—').($sector['net_flow_cr'] !== null ? ' ('.$this->croreSigned($sector['net_flow_cr']).', '.implode(' → ', $sector['months']).')' : '')],
                ['20-session move vs sector', $this->pct($sector['return_20']).' vs '.$this->pct($sector['sector_median_20']).' (rank '.($sector['rank'] ?? '—').' of '.$sector['peers'].')'],
            ]];
        }
        $industry = (array) ($this->doc($c, 'annual_report', 'business')['industry'] ?? []);
        if (array_filter($industry) !== []) {
            $blocks[] = ['type' => 'heading', 'text' => 'Industry, as described in the annual report'];
            $blocks[] = ['type' => 'metrics', 'items' => array_values(array_filter([
                $this->text($industry['size'] ?? null) !== '' ? ['Market size', $this->text($industry['size'])] : null,
                $this->text($industry['growth'] ?? null) !== '' ? ['Growth', $this->text($industry['growth'])] : null,
                $this->text($industry['regulation'] ?? null) !== '' ? ['Regulation', $this->text($industry['regulation'])] : null,
            ]))];
            if ($this->list($industry['drivers'] ?? []) !== [] || $this->list($industry['headwinds'] ?? []) !== []) {
                $blocks[] = ['type' => 'columns', 'columns' => [
                    ['title' => 'Tailwinds', 'tone' => 'positive', 'items' => $this->list($industry['drivers'] ?? [])],
                    ['title' => 'Headwinds', 'tone' => 'negative', 'items' => $this->list($industry['headwinds'] ?? [])],
                ]];
            }
            $blocks[] = $this->sourceBlock($c, 'annual_report');
        }
        $blocks = array_merge($blocks, $this->peerTable($c));
        if (array_filter($industry) === []) {
            $blocks[] = $this->awaitingBlock("Market size, growth rate, Porter's Five Forces, regulation and barriers to entry need industry reports; see the company's annual report industry section.", $c['f'], ['annual_reports']);
        }

        return $this->section(5, 'Industry & Competitive Landscape', array_values(array_filter($blocks, fn ($block) => $block['type'] !== 'metrics' || $block['items'] !== [])), array_filter($industry) !== [] ? 'data' : 'partial');
    }

    private function marketShare(array $c): array
    {
        $peers = $c['peers'];
        $own = $c['m']['sales_ttm'];
        $blocks = [];
        if ($own > 0 && $peers !== []) {
            $total = $own + array_sum(array_map(fn ($p) => max(0, (float) $p['sales_ttm']), $peers));
            $rows = [[$c['stock']->symbol.' (this company)', $this->num($own), $this->pct(round($own / $total * 100, 1))]];
            foreach ($peers as $peer) {
                $rows[] = [$peer['symbol'], $this->num($peer['sales_ttm']), $this->pct($peer['sales_ttm'] > 0 ? round($peer['sales_ttm'] / $total * 100, 1) : null)];
            }
            $shares = array_map(fn ($p) => max(0, (float) $p['sales_ttm']) / $total * 100, $peers);
            $shares[] = $own / $total * 100;
            $hhi = round(array_sum(array_map(fn ($s) => $s ** 2, $shares)));
            $blocks[] = ['type' => 'paragraph', 'text' => 'Share of trailing-twelve-month sales within the peer group below (the listed sector peers funds hold most). This is a peer-group share, not a share of the whole industry.'];
            $blocks[] = ['type' => 'table', 'headers' => ['Company', 'Sales TTM (₹ cr)', 'Share of peer group'], 'rows' => $rows];
            $blocks[] = ['type' => 'metrics', 'items' => [['Peer-group concentration (HHI)', number_format($hhi).($hhi > 2500 ? ' (concentrated)' : ($hhi > 1500 ? ' (moderately concentrated)' : ' (competitive)'))]]];
        }
        $claims = $this->list($this->doc($c, 'annual_report', 'business')['market_share_claims'] ?? []);
        if ($claims !== []) {
            $blocks[] = ['type' => 'heading', 'text' => 'Market position as stated by the company'];
            $blocks[] = ['type' => 'bullets', 'items' => $claims];
            $blocks[] = $this->sourceBlock($c, 'annual_report');
        } else {
            $blocks[] = $this->awaitingBlock('Industry-wide market share, CR3/CR5 and organised vs unorganised split need industry data.', $c['f'], ['annual_reports']);
        }

        return $this->section(6, 'Market Share Analysis', $blocks, 'partial');
    }

    private function management(array $c): array
    {
        $m = $c['m'];
        $blocks = [];
        if ($m['promoters'] !== []) {
            $periods = $m['holding_periods'];
            $pick = fn (array $series) => array_map(fn ($v) => $this->pct($v), $series);
            $keep = array_keys(array_slice($periods, -6, null, true));
            $rows = [];
            foreach ([['Promoters', $m['promoters']], ['Foreign institutions', $m['fii']], ['Domestic institutions', $m['dii']], ['Public', $m['public']]] as [$label, $series]) {
                $rows[] = array_merge([$label], array_map(fn ($i) => $this->pct($series[$i] ?? null), $keep));
            }
            $blocks[] = ['type' => 'table', 'headers' => array_merge(['Holder'], array_map(fn ($i) => $periods[$i], $keep)), 'rows' => $rows];
            $blocks[] = ['type' => 'bullets', 'items' => array_values(array_filter([
                'Promoter holding trend: '.ResearchAnalytics::trend($m['promoters'], true, 0.005).'.',
                $m['shareholders'] !== [] ? 'Shareholders: '.number_format((float) ($m['shareholders'][0] ?? 0)).' → '.number_format((float) $this->lastValue($m['shareholders'])).' over the period.' : null,
                'Dividend payout in the latest year: '.$this->pct($this->lastValue($m['payout'])).'.',
            ]))];
        }
        $flows = $c['deep']['flows'] ?? ['available' => false];
        if ($flows['available'] ?? false) {
            $latest = $flows['latest'];
            $blocks[] = ['type' => 'paragraph', 'text' => sprintf('Mutual funds (actively managed): %d schemes hold the stock; in %s %d bought and %d sold, a net %s.', $latest['holders'], $latest['month'], $latest['buyers'], $latest['sellers'], $this->croreSigned($latest['flow_value_cr'])).($flows['streak'] >= 2 ? " Funds have been net buyers for {$flows['streak']} months in a row." : ($flows['streak'] <= -2 ? ' Funds have been net sellers for '.abs($flows['streak']).' months in a row.' : ''))];
        }
        $governance = $this->doc($c, 'annual_report', 'governance');
        $auditor = (array) ($governance['auditor'] ?? []);
        $items = array_values(array_filter([
            $this->text($governance['board_and_management'] ?? null) !== '' ? ['Board & management', $this->text($governance['board_and_management'])] : null,
            $this->text($governance['remuneration'] ?? null) !== '' ? ['Remuneration', $this->text($governance['remuneration'])] : null,
            $this->text($auditor['name'] ?? null) !== '' ? ['Statutory auditor', $this->text($auditor['name'])] : null,
            $this->text($auditor['opinion'] ?? null) !== '' ? ['Audit opinion', $this->text($auditor['opinion'])] : null,
        ]));
        if ($items !== []) {
            $blocks[] = ['type' => 'heading', 'text' => 'From the annual report'];
            $blocks[] = ['type' => 'metrics', 'items' => $items];
            if ($this->list($auditor['key_audit_matters'] ?? []) !== []) {
                $blocks[] = ['type' => 'heading', 'text' => 'Key audit matters'];
                $blocks[] = ['type' => 'bullets', 'items' => $this->list($auditor['key_audit_matters'])];
            }
            if ($this->list($governance['litigation_or_penalties'] ?? []) !== []) {
                $blocks[] = ['type' => 'heading', 'text' => 'Litigation and penalties'];
                $blocks[] = ['type' => 'bullets', 'items' => $this->list($governance['litigation_or_penalties'])];
            }
            $blocks[] = ['type' => 'paragraph', 'text' => 'Related-party transactions, pledges and contingent liabilities are assessed in section 12.'];
            $blocks[] = $this->sourceBlock($c, 'annual_report');
        } else {
            $blocks[] = $this->awaitingBlock('Board composition, remuneration, related-party transactions and share pledges are disclosed in the annual report and shareholding pattern filings.', $c['f'], ['annual_reports']);
        }

        return $this->section(7, 'Management & Governance', $blocks, $items !== [] ? 'data' : 'partial');
    }

    private function financials(array $c): array
    {
        $m = $c['m'];
        if ($m['years'] === []) {
            return $this->section(11, 'Financial Analysis', [['type' => 'awaiting', 'text' => 'Published financials could not be retrieved for this company.']], 'awaiting');
        }
        $keep = array_keys(array_slice($m['years'], -8, null, true));
        $line = fn (string $label, array $series, callable $format, bool $higherIsBetter = true) => array_merge([$label], array_map(fn ($i) => $format($series[$i] ?? null), $keep), [ResearchAnalytics::trend(array_slice($series, -5), $higherIsBetter)]);
        $roce = $m['roce_series'];
        $rows = [
            $line('Sales (₹ cr)', $m['sales'], fn ($v) => $this->num($v)),
            $line('EBITDA (₹ cr)', $m['ebitda'], fn ($v) => $this->num($v)),
            $line('Net profit (₹ cr)', $m['pat'], fn ($v) => $this->num($v)),
            $line('Operating margin', $m['opm'], fn ($v) => $this->pct($v)),
            $line('EPS (₹)', $m['eps'], fn ($v) => $this->num($v, 2)),
            $line('ROCE', $roce, fn ($v) => $this->pct($v)),
            $line('Operating cash flow (₹ cr)', $m['cfo'], fn ($v) => $this->num($v)),
            $line('Free cash flow (₹ cr)', $m['fcf'], fn ($v) => $this->num($v)),
            $line('Borrowings (₹ cr)', $m['borrowings'], fn ($v) => $this->num($v), false),
            $line('Debtor days', $m['debtor_days'], fn ($v) => $this->num($v), false),
            $line('Inventory days', $m['inventory_days'], fn ($v) => $this->num($v), false),
        ];
        $blocks = [
            ['type' => 'table', 'headers' => array_merge(['Metric'], array_map(fn ($i) => $m['years'][$i], $keep), ['5-year trend']), 'rows' => $rows, 'note' => 'Financial years ending March unless stated. Trend compares the last five years.'],
            ['type' => 'metrics', 'items' => [
                ['Sales growth (3 / 5 years, a year)', $this->pct($m['sales_cagr_3']).' / '.$this->pct($m['sales_cagr_5'])],
                ['Profit growth (3 / 5 years, a year)', $this->pct($m['profit_cagr_3']).' / '.$this->pct($m['profit_cagr_5'])],
                ['Debt / equity', $this->times($m['debt_equity'])],
                ['Interest cover', $this->times($m['interest_cover'])],
                ['TTM sales / profit', $this->crore($m['sales_ttm']).' / '.$this->crore($m['pat_ttm'])],
                ['TTM EPS', $this->rupee($m['eps_ttm'])],
            ]],
        ];
        $quarters = $m['quarters'];
        if (($quarters['periods'] ?? []) !== []) {
            $qKeep = array_keys(array_slice($quarters['periods'], -6, null, true));
            $qRows = [];
            foreach ([['Sales', ['Sales', 'Revenue']], ['YoY sales growth', ['YoY Sales growth']], ['Operating profit', ['Operating Profit', 'Financing Profit']], ['Operating margin', ['OPM %', 'Financing Margin %']], ['Net profit', ['Net Profit']], ['EPS (₹)', ['EPS in Rs']]] as [$label, $names]) {
                $series = $this->pick($quarters['rows'], $names);
                if ($series !== []) {
                    $isPct = str_contains($label, 'margin') || str_contains($label, 'growth');
                    $qRows[] = array_merge([$label], array_map(fn ($i) => $isPct ? $this->pct($series[$i] ?? null) : $this->num($series[$i] ?? null, $label === 'EPS (₹)' ? 2 : 0), $qKeep));
                }
            }
            $blocks[] = ['type' => 'heading', 'text' => 'Recent quarters'];
            $blocks[] = ['type' => 'table', 'headers' => array_merge(['₹ crore'], array_map(fn ($i) => $quarters['periods'][$i], $qKeep)), 'rows' => $qRows];
        }

        return $this->section(11, 'Financial Analysis', $blocks);
    }

    private function forensicSection(array $c): array
    {
        $counts = array_count_values(array_column($c['flags'], 'status'));
        $summary = sprintf('%d checks passed, %d to watch, %d flagged, %d need the annual report.', $counts['Pass'] ?? 0, $counts['Watch'] ?? 0, $counts['Flag'] ?? 0, $counts[self::AWAITING] ?? 0);

        return $this->section(12, 'Forensic Accounting & Red Flags', [
            ['type' => 'paragraph', 'text' => $summary],
            ['type' => 'checks', 'items' => $c['flags']],
        ], 'partial');
    }

    private function capitalAllocation(array $c): array
    {
        $m = $c['m'];
        if ($m['cfo'] === []) {
            return $this->section(13, 'Capital Allocation', [$this->awaitingBlock('Cash-flow statements were not available.', $c['f'], ['annual_reports'])], 'awaiting');
        }
        $periods = $m['years'];
        $keep = array_keys(array_slice($periods, -6, null, true));
        $rows = [];
        foreach ([['Operating cash flow', $m['cfo']], ['Investing (capex, acquisitions)', $m['cfi']], ['Financing (debt, equity, dividends)', $m['cff']], ['Free cash flow', $m['fcf']]] as [$label, $series]) {
            $rows[] = array_merge([$label], array_map(fn ($i) => $this->num($series[$i] ?? null), $keep));
        }
        $recentCfo = array_sum(array_filter(array_slice($m['cfo'], -5), fn ($v) => $v !== null));
        $recentCfi = array_sum(array_filter(array_slice($m['cfi'], -5), fn ($v) => $v !== null));
        $cwip = $this->lastValue($m['cwip']);

        return $this->section(13, 'Capital Allocation', [
            ['type' => 'table', 'headers' => array_merge(['₹ crore'], array_map(fn ($i) => $periods[$i], $keep)), 'rows' => $rows],
            ['type' => 'bullets', 'items' => array_values(array_filter([
                sprintf('Over the last five years the business generated %s of operating cash and invested %s.', $this->crore($recentCfo), $this->crore(abs($recentCfi))),
                'Borrowings trend: '.ResearchAnalytics::trend(array_slice($m['borrowings'], -5), false).'.',
                $cwip ? 'Capital work in progress: '.$this->crore($cwip).' (projects not yet in use).' : null,
                'Latest dividend payout: '.$this->pct($this->lastValue($m['payout'])).'.',
            ]))],
            ...($this->list($this->doc($c, 'annual_report', 'business')['capacity_and_capex'] ?? []) !== []
                ? [['type' => 'heading', 'text' => 'Capacity and capex plans (annual report)'], ['type' => 'bullets', 'items' => $this->list($this->doc($c, 'annual_report', 'business')['capacity_and_capex'])], $this->sourceBlock($c, 'annual_report')]
                : [$this->awaitingBlock('Returns earned on individual acquisitions or capex projects are discussed in annual reports and calls.', $c['f'], ['annual_reports', 'concalls'])]),
        ], 'partial');
    }

    private function growthTriggers(array $c): array
    {
        $m = $c['m'];
        $items = [];
        $ttmGrowth = $m['growth']['sales']['ttm'] ?? null;
        if ($ttmGrowth !== null && $m['sales_cagr_3'] !== null && $ttmGrowth > $m['sales_cagr_3'] + 5) {
            $items[] = sprintf('Growth is accelerating: trailing-twelve-month sales growth of %s against a three-year average of %s.', $this->pct($ttmGrowth), $this->pct($m['sales_cagr_3']));
        }
        $cwip = $this->lastValue($m['cwip']);
        $assets = $this->lastValue($m['total_assets']);
        if ($cwip > 0 && $assets > 0 && $cwip / $assets > 0.05) {
            $items[] = sprintf('Capacity under construction: %s of capital work in progress (%s of assets) should start contributing once commissioned.', $this->crore($cwip), $this->pct(round($cwip / $assets * 100, 1)));
        }
        $opm = array_values(array_filter($m['opm'], fn ($v) => $v !== null));
        if (count($opm) >= 3 && end($opm) > $opm[count($opm) - 3] + 2) {
            $items[] = sprintf('Margins expanding: operating margin rose from %s to %s over two years.', $this->pct($opm[count($opm) - 3]), $this->pct(end($opm)));
        }
        $flows = $c['deep']['flows'] ?? [];
        if (($flows['available'] ?? false) && $flows['streak'] >= 2) {
            $items[] = "Institutional accumulation: actively managed funds were net buyers for {$flows['streak']} months in a row.";
        }
        if (($c['deep']['sector']['signal'] ?? null) && in_array($c['deep']['sector']['signal'], ['Rotating in', 'Steady buying', 'Buying picking up'], true)) {
            $items[] = 'Sector tailwind: funds are putting money into '.$c['deep']['sector']['name'].' ('.$c['deep']['sector']['signal'].').';
        }
        $blocks = [];
        $blocks[] = $items === []
            ? ['type' => 'paragraph', 'text' => 'No growth trigger stands out in the published numbers.']
            : ['type' => 'bullets', 'items' => $items];
        $triggers = array_values(array_filter((array) ($this->doc($c, 'call')['growth_triggers'] ?? []), fn ($trigger) => is_array($trigger) && $this->text($trigger['name'] ?? null) !== ''));
        if ($triggers !== []) {
            $blocks[] = ['type' => 'heading', 'text' => 'Company-specific triggers from the latest call'];
            $blocks[] = ['type' => 'table', 'headers' => ['Trigger', "What's happening", 'Quantified impact', 'Timeline', 'Conviction'], 'rows' => array_map(fn ($trigger) => [
                $this->text($trigger['name']), $this->text($trigger['what'] ?? null) ?: '—', $this->text($trigger['quantified_impact'] ?? null) ?: '—', $this->text($trigger['timeline'] ?? null) ?: '—', strtoupper($this->text($trigger['conviction'] ?? null)) ?: '—',
            ], $triggers), 'note' => 'HIGH = already in the order book, capex under way or policy in force; MEDIUM = guided but not contracted; OPTIONALITY = possible upside not yet visible.'];
            $blocks[] = $this->sourceBlock($c, 'call');
        } else {
            $blocks[] = $this->awaitingBlock('Company-specific catalysts (order wins, new products, capacity commissioning dates, guidance) with quantified impact come from the latest investor presentation and call transcript.', $c['f'], ['presentations', 'concalls']);
        }

        return $this->section(14, 'Growth Trigger Analysis', $blocks, $triggers !== [] ? 'data' : 'partial');
    }

    private function valuation(array $c): array
    {
        $m = $c['m'];
        $blocks = [['type' => 'metrics', 'items' => [
            ['P/E (TTM)', $this->times($m['pe'])],
            ['PEG (P/E ÷ 3-year profit growth)', $this->times($m['peg'])],
            ['EV / EBITDA', $this->times($m['ev_ebitda'])],
            ['Price / Sales', $this->times($m['ps'])],
            ['Price / Book', $this->times($m['pb'])],
            ['Earnings yield', $this->pct($m['earnings_yield'])],
            ['Dividend yield', $this->pct($m['dividend_yield'])],
            ['Growth the P/E implies (12% cost of equity)', $this->pct($m['implied_growth']).' a year'],
        ]]];
        if ($m['implied_growth'] !== null && $m['profit_cagr_3'] !== null) {
            $blocks[] = ['type' => 'paragraph', 'text' => sprintf('At a P/E of %s the market is pricing in about %s yearly earnings growth for a long time, against %s achieved over the last three years. %s', $this->times($m['pe']), $this->pct($m['implied_growth']), $this->pct($m['profit_cagr_3']), $m['implied_growth'] > $m['profit_cagr_3'] ? 'Expectations are above the track record.' : 'Expectations are within the track record.')];
        }
        $blocks = array_merge($blocks, $this->peerTable($c, true));
        $blocks[] = ['type' => 'paragraph', 'text' => 'EV is market value plus borrowings (cash is not deducted, as it is not in the summary data), so EV/EBITDA is slightly conservative. A full discounted cash-flow valuation needs management guidance and is not attempted.'];

        return $this->section(15, 'Valuation Analysis', $blocks, 'partial');
    }

    private function technicalSection(array $c): array
    {
        $t = $c['tech'];
        if (! ($t['available'] ?? false)) {
            return $this->section(16, 'Technical Analysis', [['type' => 'awaiting', 'text' => 'Not enough daily price history was available.']], 'awaiting');
        }
        $position = fn (?float $average) => $average ? ($t['last'] > $average ? 'above' : 'below') : '—';

        return $this->section(16, 'Technical Analysis', [
            ['type' => 'metrics', 'items' => [
                ['Last close', $this->rupee($t['last']).' ('.Carbon::parse($t['as_of'])->format('d M Y').')'],
                ['50-day average', $this->rupee($t['sma50']).' (price '.$position($t['sma50']).')'],
                ['200-day average', $this->rupee($t['sma200']).' (price '.$position($t['sma200']).')'],
                ['RSI (14)', $t['rsi'] !== null ? $t['rsi'].($t['rsi'] > 70 ? ' (overbought)' : ($t['rsi'] < 30 ? ' (oversold)' : '')) : '—'],
                ['ADX (14)', $t['adx'] !== null ? $t['adx'].($t['adx'] >= 25 ? ' (trending)' : ' (no strong trend)') : '—'],
                ['52-week high / low', $this->rupee($t['high_52w']).' / '.$this->rupee($t['low_52w'])],
                ['From 52-week high', $this->pct($t['from_high_pct'])],
                ['1-year return vs Nifty 50', $this->pct($t['return_1y']).' vs '.$this->pct($t['nifty_1y'])],
                ['Beta vs Nifty 50', $t['beta'] ?? '—'],
                ['Volume (20 days vs 100 days)', $t['volume_trend'] !== null ? $t['volume_trend'].'x' : '—'],
                ['Support', $t['levels']['support'] === [] ? '—' : implode(' / ', array_map(fn ($v) => $this->rupee($v), $t['levels']['support']))],
                ['Resistance', $t['levels']['resistance'] === [] ? 'At highs' : implode(' / ', array_map(fn ($v) => $this->rupee($v), $t['levels']['resistance']))],
            ]],
            ['type' => 'callout', 'tone' => $t['verdict'] === 'Uptrend' ? 'positive' : ($t['verdict'] === 'Downtrend' ? 'negative' : 'neutral'), 'title' => 'Technical trend: '.$t['verdict'], 'text' => "{$t['points']} of 5 trend tests met (above 50-day average, above 200-day average, 50-day above 200-day, RSI between 50 and 72, ADX above 25 in an uptrend). Based on {$t['sessions']} sessions."],
        ]);
    }

    private function scenarioSection(array $c): array
    {
        $sc = $c['scenarios'];
        if ($sc === null) {
            return $this->section(17, 'Scenario Analysis', [['type' => 'awaiting', 'text' => 'Scenarios need positive trailing earnings and a P/E; not available for this company.']], 'awaiting');
        }
        $rows = [];
        foreach ($sc['cases'] as $name => $case) {
            $rows[] = [$name, $this->pct($case['growth']).' a year', $this->times($case['pe']), $this->rupee($case['eps']), $this->rupee($case['value']), $this->pct($case['upside_pct']), $case['probability'].'%'];
        }

        return $this->section(17, 'Scenario Analysis', [
            ['type' => 'paragraph', 'text' => sprintf('Two-year illustration from trailing EPS of %s. Base growth uses the three-year profit growth of %s (capped at 30%%). The base-case P/E of %s starts from the peer median (%s), is never below what growth justifies or 80%% of that median, and never above today\'s %s; it is 30%% lower in the bear case and 15%% higher in the bull case.', $this->rupee($sc['eps_ttm']), $this->pct($sc['history_growth']), $this->times($sc['cases']['Base']['pe']), $sc['peer_pe'] !== null ? $this->times($sc['peer_pe']) : 'no peers: today\'s P/E', $this->times($c['m']['pe']))],
            ['type' => 'table', 'opinion' => true, 'headers' => ['Case', 'Earnings growth', 'P/E', 'EPS in 2 years', 'Value', 'vs today', 'Probability'], 'rows' => $rows],
            ['type' => 'metrics', 'admin' => true, 'items' => [['Probability-weighted value (admin only)', $this->rupee($sc['weighted_value']).' ('.$this->pct($sc['weighted_upside_pct']).')']]],
            ['type' => 'paragraph', 'text' => 'These are model illustrations from stated assumptions, not forecasts.'],
        ]);
    }

    private function variantPerception(array $c): array
    {
        $blocks = [];
        if ($c['narrative']['variant'] !== '') {
            $blocks[] = ['type' => 'paragraph', 'text' => $c['narrative']['variant']];
        }
        $m = $c['m'];
        $t = $c['tech'];
        $items = array_values(array_filter([
            $m['implied_growth'] !== null && $m['profit_cagr_3'] !== null ? sprintf('Priced-in growth %s a year vs %s delivered over three years.', $this->pct($m['implied_growth']), $this->pct($m['profit_cagr_3'])) : null,
            ($t['available'] ?? false) && $t['return_1y'] !== null && $m['profit_cagr_3'] !== null ? sprintf('Share price %s over a year vs profit growth of %s a year: %s.', $this->pct($t['return_1y']), $this->pct($m['profit_cagr_3']), $t['return_1y'] > $m['profit_cagr_3'] * 2 ? 'the price has run ahead of earnings' : 'the price has broadly tracked earnings') : null,
        ]));
        if ($items !== []) {
            $blocks[] = ['type' => 'bullets', 'items' => $items];
        }

        return $this->section(18, 'Variant Perception', $blocks === [] ? [['type' => 'awaiting', 'text' => 'Not enough data to compare expectations with the record.']] : $blocks, 'partial');
    }

    private function scorecard(array $c): array
    {
        $s = $c['scores'];
        $labels = ['business' => ['Business quality', 20, 'Operating margin and ROCE (5-year averages)'], 'management' => ['Management & governance', 15, 'Promoter holding level and trend, dilution, dividends'], 'financial' => ['Financial strength', 20, 'Debt/equity, interest cover, operating cash flow'], 'growth' => ['Growth', 20, '3-year sales and profit growth'], 'valuation' => ['Valuation', 15, 'P/E relative to profit growth (PEG)'], 'risk' => ['Risk profile', 10, 'Beta, volatility, liquidity, leverage (higher = safer)']];
        $rows = [];
        foreach ($labels as $key => [$label, $weight, $basis]) {
            $rows[] = [$label, $s[$key] !== null ? number_format($s[$key], 1) : self::AWAITING, $weight.'%', $basis];
        }
        $rows[] = ['Overall (weighted)', $s['overall'] !== null ? number_format($s['overall'], 1) : '—', '100%', ''];

        $quarters = $c['m']['quarters']['periods'] ?? [];
        $calendar = [];
        if ($quarters !== []) {
            $lastQuarter = Carbon::parse('1 '.end($quarters))->endOfMonth();
            $nextQuarter = $lastQuarter->copy()->addMonthsNoOverflow(3)->endOfMonth();
            $due = $nextQuarter->copy()->addDays($nextQuarter->month === 3 ? 60 : 45);
            $calendar[] = ['Results for the quarter ending '.$nextQuarter->format('M Y'), 'Due by '.$due->format('d M Y').' (SEBI deadline)'];
        }
        $calendar[] = ['Shareholding pattern', 'Within 21 days of each quarter end'];
        $calendar[] = ['Mutual fund holdings (monthly)', 'Around the 10th of each month'];
        $calendar[] = ['Annual general meeting', 'Usually August–September'];

        return $this->section(19, 'Investment Scorecard & Catalyst Calendar', [
            ['type' => 'table', 'headers' => ['Factor', 'Score / 10', 'Weight', 'Based on'], 'rows' => $rows],
            ['type' => 'heading', 'text' => 'Catalyst calendar'],
            ['type' => 'table', 'headers' => ['Event', 'Timing'], 'rows' => $calendar],
            ['type' => 'heading', 'text' => 'Monitoring checklist'],
            ['type' => 'bullets', 'items' => [
                'Quarterly sales growth and operating margin against the trailing trend.',
                'Operating cash flow keeping pace with reported profit.',
                'Receivable and inventory days.',
                'Promoter holding and any pledge.',
                'Mutual fund buying or selling month to month.',
            ]],
        ]);
    }

    private function finalVerdict(array $c): array
    {
        $v = $c['verdict'];
        $s = $c['scores'];
        $flagged = array_filter($c['flags'], fn ($f) => $f['status'] === 'Flag');
        $blocks = [
            ['type' => 'paragraph', 'text' => sprintf('Overall score %s out of 10. Technical trend: %s. %s', $s['overall'] ?? '—', $c['tech']['verdict'] ?? 'not available', $flagged === [] ? 'No forensic check is flagged.' : count($flagged).' forensic '.(count($flagged) === 1 ? 'check is' : 'checks are').' flagged: '.implode(', ', array_column($flagged, 'check')).'.')],
            ['type' => 'heading', 'text' => 'What would change the view'],
            ['type' => 'bullets', 'items' => [
                'Two consecutive quarters of falling operating margin.',
                'Operating cash flow falling well below reported profit.',
                'A cut in promoter holding, a new pledge or fresh equity dilution.',
                'Funds turning net sellers for two months or more.',
            ]],
        ];
        if ($v['rating']) {
            $blocks[] = ['type' => 'metrics', 'admin' => true, 'items' => [
                ['Recommendation', $v['rating']],
                ['Fair value (probability-weighted, 2 years)', $this->rupee($v['target'])],
                ['Upside', $this->pct($v['upside_pct'])],
                ['Suggested entry range', $this->rupee($v['entry_low']).' – '.$this->rupee($v['entry_high'])],
                ['Margin of safety at today\'s price', $this->pct($v['margin_of_safety_pct'])],
                ['Position size', $v['position']],
                ['Risk profile', $v['risk_profile']],
            ]];
            $buying = in_array($v['rating'], ['Strong Buy', 'Buy'], true);
            $blocks[] = ['type' => 'callout', 'tone' => $buying ? 'positive' : 'neutral', 'admin' => true, 'title' => 'Would I allocate capital today? '.($buying ? 'YES' : 'NO'), 'text' => $buying
                ? sprintf('The probability-weighted value of %s is %s above today\'s price with an overall score of %s, and the business clears the cash-conversion and leverage tests. Size it as a %s and review after each quarterly result.', $this->rupee($v['target']), $this->pct($v['upside_pct']), $s['overall'], strtolower(explode(':', $v['position'])[0]))
                : sprintf('At today\'s price the probability-weighted value of %s offers %s, which does not compensate for the risks at an overall score of %s. Keep it on the watchlist and revisit near %s or after the next results.', $this->rupee($v['target']), $this->pct($v['upside_pct']), $s['overall'], $this->rupee($v['entry_high']))];
        }
        $blocks[] = ['type' => 'paragraph', 'text' => 'For information only. This report shows published data, calculations and model illustrations; it is not investment advice. Consult a SEBI-registered adviser before investing.'];

        return $this->section(20, 'Conclusion', $blocks);
    }

    private function valueChain(array $c): array
    {
        $business = $this->doc($c, 'annual_report', 'business');
        if ($this->text($business['value_chain'] ?? null) === '') {
            return $this->awaitingSection(4, 'Value Chain Analysis', 'Industry value chain, where the company captures value, bottlenecks and disruption risk need the annual report and industry studies.', $c['f'], ['annual_reports', 'presentations']);
        }

        return $this->section(4, 'Value Chain Analysis', array_values(array_filter([
            ['type' => 'paragraph', 'text' => $this->text($business['value_chain'])],
            $this->list($business['risks'] ?? []) !== [] ? ['type' => 'heading', 'text' => 'Risks and dependencies the company names'] : null,
            $this->list($business['risks'] ?? []) !== [] ? ['type' => 'bullets', 'items' => $this->list($business['risks'])] : null,
            $this->sourceBlock($c, 'annual_report'),
        ])), 'data');
    }

    private function walkingTheTalk(array $c): array
    {
        $check = $this->doc($c, 'older_call');
        $rows = array_values(array_filter((array) ($check['checks'] ?? []), fn ($row) => is_array($row) && $this->text($row['promise'] ?? null) !== ''));
        if ($rows === []) {
            return $this->awaitingSection(8, "Management 'Walking the Talk'", 'Comparing management guidance with what was delivered needs past call transcripts. The latest ones are linked below.', $c['f'], ['concalls', 'presentations']);
        }
        $verdicts = array_count_values(array_map(fn ($row) => $this->text($row['verdict'] ?? null), $rows));

        return $this->section(8, "Management 'Walking the Talk'", array_values(array_filter([
            ['type' => 'paragraph', 'text' => sprintf('Promises made in the %s call, compared with the results reported since: %d delivered, %d partly delivered, %d missed, %d too early to tell.', $this->text($check['call_period'] ?? null) ?: 'earlier', $verdicts['Delivered'] ?? 0, $verdicts['Partly delivered'] ?? 0, $verdicts['Missed'] ?? 0, $verdicts['Too early to tell'] ?? 0)],
            ['type' => 'table', 'headers' => ['What management said', 'What happened', 'Verdict'], 'rows' => array_map(fn ($row) => [$this->text($row['promise']), $this->text($row['actual'] ?? null) ?: '—', $this->text($row['verdict'] ?? null) ?: '—'], $rows)],
            $this->text($check['credibility'] ?? null) !== '' ? ['type' => 'callout', 'tone' => 'neutral', 'title' => 'Credibility', 'text' => $this->text($check['credibility'])] : null,
            $this->sourceBlock($c, 'older_call'),
        ])), 'data');
    }

    private function annualReportIntelligence(array $c): array
    {
        $business = $this->doc($c, 'annual_report', 'business');
        $parts = [
            ['Chairman / MD message', $business['chairman_or_md_message'] ?? []],
            ['Strategy', $business['strategy'] ?? []],
            ['Capacity and capex', $business['capacity_and_capex'] ?? []],
            ['Risks the company highlights', $business['risks'] ?? []],
        ];
        $blocks = [];
        foreach ($parts as [$title, $items]) {
            if ($this->list($items) !== []) {
                $blocks[] = ['type' => 'heading', 'text' => $title];
                $blocks[] = ['type' => 'bullets', 'items' => $this->list($items)];
            }
        }
        if ($blocks === []) {
            return $this->awaitingSection(9, 'Annual Report Intelligence', 'Chairman, CEO and CFO letters, strategy, capex plans and governance notes are in the annual reports linked below.', $c['f'], ['annual_reports']);
        }
        $blocks[] = $this->sourceBlock($c, 'annual_report');

        return $this->section(9, 'Annual Report Intelligence', $blocks, 'data');
    }

    private function concallIntelligence(array $c): array
    {
        $call = $this->doc($c, 'call');
        if ($call === []) {
            return $this->awaitingSection(10, 'Concall Intelligence', 'Analyst questions, management tone and forward guidance come from the call transcripts linked below.', $c['f'], ['concalls']);
        }
        $guidance = array_values(array_filter((array) ($call['guidance'] ?? []), fn ($row) => is_array($row) && $this->text($row['statement'] ?? null) !== ''));
        $blocks = array_values(array_filter([
            ['type' => 'metrics', 'items' => array_values(array_filter([
                $this->text($call['period'] ?? null) !== '' ? ['Call', $this->text($call['period'])] : null,
                $this->text($call['management_tone'] ?? null) !== '' ? ['Management tone', $this->text($call['management_tone'])] : null,
            ]))],
            $this->list($call['highlights'] ?? []) !== [] ? ['type' => 'heading', 'text' => 'Highlights'] : null,
            $this->list($call['highlights'] ?? []) !== [] ? ['type' => 'bullets', 'items' => $this->list($call['highlights'])] : null,
            $guidance !== [] ? ['type' => 'heading', 'text' => 'Forward guidance'] : null,
            $guidance !== [] ? ['type' => 'table', 'headers' => ['Metric', 'What management said', 'Timeframe'], 'rows' => array_map(fn ($row) => [$this->text($row['metric'] ?? null) ?: '—', $this->text($row['statement']), $this->text($row['timeframe'] ?? null) ?: '—'], $guidance)] : null,
            $this->list($call['analyst_concerns'] ?? []) !== [] ? ['type' => 'heading', 'text' => 'What analysts pressed on'] : null,
            $this->list($call['analyst_concerns'] ?? []) !== [] ? ['type' => 'bullets', 'items' => $this->list($call['analyst_concerns'])] : null,
            $this->list($call['hidden_signals'] ?? []) !== [] ? ['type' => 'heading', 'text' => 'Said in passing'] : null,
            $this->list($call['hidden_signals'] ?? []) !== [] ? ['type' => 'bullets', 'items' => $this->list($call['hidden_signals'])] : null,
            $this->sourceBlock($c, 'call'),
        ]));

        return $this->section(10, 'Concall Intelligence', array_values(array_filter($blocks, fn ($block) => $block['type'] !== 'metrics' || $block['items'] !== [])), 'data');
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Findings from one read document (optionally one part of them), or [] when not read.
     *
     * @return array<string, mixed>
     */
    private function doc(array $c, string $kind, ?string $part = null): array
    {
        $analysis = $c['docs'][$kind]['analysis'] ?? [];

        return (array) ($part === null ? $analysis : ($analysis[$part] ?? []));
    }

    private function sourceBlock(array $c, string $kind): array
    {
        $doc = $c['docs'][$kind] ?? null;

        return ['type' => 'source', 'text' => 'Source: '.($doc['title'] ?? 'company document').'. AI reading of selected pages; check the document before relying on it.', 'url' => $doc['url'] ?? null];
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : (is_numeric($value) ? (string) $value : '');
    }

    /**
     * @return array<int, string>
     */
    private function list(mixed $values): array
    {
        return array_values(array_filter(array_map(fn ($value) => $this->text($value), (array) $values), fn (string $value) => $value !== ''));
    }

    private function peerTable(array $c, bool $valuationOnly = false): array
    {
        if ($c['peers'] === []) {
            return [];
        }
        $m = $c['m'];
        $self = ['symbol' => $c['stock']->symbol, 'market_cap_cr' => $m['market_cap_cr'], 'pe' => $m['pe'], 'pb' => $m['pb'], 'roce' => $m['roce'], 'roe' => $m['roe'], 'opm' => $this->lastValue($m['opm']), 'sales_cagr_3' => $m['sales_cagr_3'], 'debt_equity' => $m['debt_equity']];
        $all = array_merge([$self], $c['peers']);
        $metrics = $valuationOnly
            ? [['Market cap (₹ cr)', 'market_cap_cr', null], ['P/E', 'pe', 'low'], ['P/B', 'pb', 'low'], ['ROE', 'roe', 'high']]
            : [['Sales growth (3 years)', 'sales_cagr_3', 'high'], ['Operating margin', 'opm', 'high'], ['ROCE', 'roce', 'high'], ['ROE', 'roe', 'high'], ['P/E', 'pe', 'low'], ['Debt / equity', 'debt_equity', 'low']];
        $rows = [];
        foreach ($metrics as [$label, $key, $better]) {
            $values = array_map(fn ($company) => $company[$key], $all);
            $valid = array_filter($values, fn ($v) => $v !== null && ($key !== 'pe' || $v > 0));
            $winner = $better === null || $valid === [] ? null : array_search($better === 'high' ? max($valid) : min($valid), $values, true);
            $row = [$label];
            foreach ($values as $i => $value) {
                $text = $value === null ? '—' : (in_array($key, ['roce', 'roe', 'opm', 'sales_cagr_3'], true) ? $this->pct($value) : ($key === 'market_cap_cr' ? $this->num($value) : $this->times($value)));
                $row[] = $i === $winner ? '★ '.$text : $text;
            }
            $rows[] = $row;
        }

        return [
            ['type' => 'heading', 'text' => $valuationOnly ? 'Valuation vs peers' : 'Peer comparison'],
            ['type' => 'table', 'headers' => array_merge(['Metric'], array_map(fn ($company) => $company['symbol'], $all)), 'rows' => $rows, 'note' => $valuationOnly ? null : '★ = best in the group. Peers are the listed sector companies mutual funds hold most.'],
        ];
    }

    private function awaitingSection(int $number, string $title, string $text, array $f, array $kinds): array
    {
        return $this->section($number, $title, [$this->awaitingBlock($text, $f, $kinds)], 'awaiting');
    }

    private function awaitingBlock(string $text, array $f, array $kinds): array
    {
        $links = [];
        foreach ($kinds as $kind) {
            foreach (array_slice($f['documents'][$kind] ?? [], 0, 3) as $document) {
                $links[] = $document;
            }
        }

        return ['type' => 'awaiting', 'text' => $text, 'links' => $links];
    }

    private function section(int $number, string $title, array $blocks, string $status = 'data'): array
    {
        return ['number' => $number, 'title' => $title, 'status' => $status, 'blocks' => array_values($blocks)];
    }

    /**
     * Values of a table row re-ordered to the given years by matching period names
     * ("Mar 2026"), ignoring markers such as "(S)" for standalone years.
     *
     * @param  array<int, float|null>  $series
     * @param  array<int, string>  $periods
     * @param  array<int, string>  $years
     * @return array<int, float|null>
     */
    private function alignByLabel(array $series, array $periods, array $years): array
    {
        $byLabel = [];
        foreach (array_values($periods) as $i => $period) {
            $byLabel[trim(str_replace('(S)', '', $period))] = $series[$i] ?? null;
        }

        return array_map(fn (string $year) => $byLabel[$year] ?? null, $years);
    }

    private function num(?float $value, int $decimals = 0): string
    {
        return $value === null ? '—' : number_format($value, $decimals);
    }

    private function pct(?float $value): string
    {
        return $value === null ? '—' : rtrim(rtrim(number_format($value, 1), '0'), '.').'%';
    }

    private function times(?float $value): string
    {
        return $value === null ? '—' : rtrim(rtrim(number_format($value, 2), '0'), '.').'x';
    }

    private function rupee(?float $value): string
    {
        return $value === null ? '—' : '₹'.number_format($value, $value >= 100 ? 0 : 2);
    }

    private function crore(?float $value): string
    {
        return $value === null ? '—' : '₹'.number_format($value).' cr';
    }

    private function croreSigned(?float $value): string
    {
        return $value === null ? '—' : ($value >= 0 ? '+' : '−').'₹'.number_format(abs($value)).' cr';
    }
}
