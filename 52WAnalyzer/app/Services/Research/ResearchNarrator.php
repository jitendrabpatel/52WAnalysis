<?php

namespace App\Services\Research;

use App\Exceptions\LlmException;
use App\Models\Stock;
use App\Services\Llm\GroqClient;

/**
 * Writes the prose parts of a research report (summary, thesis points, variant perception) from the
 * computed facts only. The language model is told to use no number or claim that is not in the
 * facts, and never to recommend buying or selling. Without a model, plain rule-based text is used.
 */
class ResearchNarrator
{
    public function __construct(private readonly GroqClient $groq) {}

    /**
     * @return array{summary: string, thesis: array<int, string>, variant: string, written_by: string}
     */
    public function write(Stock $stock, array $m, array $scores, array $flags, array $tech, array $deep, array $docs = []): array
    {
        $facts = $this->facts($stock, $m, $scores, $flags, $tech, $deep, $docs);
        $fallback = $this->fallback($stock, $facts);

        if (! $this->groq->isConfigured() || ($m['sales'] ?? []) === []) {
            return $fallback;
        }

        $system = 'You are a senior Indian equity research analyst writing for retail investors. '
            .'Use ONLY the facts in the JSON you are given. Do not add any number, company fact, product, customer, guidance or event that is not in the facts. '
            .'Never recommend buying, selling, holding or a target price, and never say "investors should". Describe, do not advise. '
            .'Plain Indian English, short sentences, rupee crore as "₹ cr". '
            .'Reply as JSON: {"summary": "4-6 sentences", "thesis": ["3 to 5 one-sentence points, each grounded in a fact"], "variant": "2-3 sentences on where market expectations (price, P/E, implied growth) differ from the record"}.';

        try {
            $reply = $this->groq->chatJson($system, json_encode($facts, JSON_UNESCAPED_UNICODE), 1400);
        } catch (LlmException) {
            return $fallback;
        }

        $summary = trim((string) ($reply['summary'] ?? ''));
        $thesis = array_values(array_filter(array_map(fn ($point) => trim((string) $point), (array) ($reply['thesis'] ?? []))));
        if ($summary === '' || $this->advises($summary.' '.implode(' ', $thesis).' '.($reply['variant'] ?? ''))) {
            return $fallback;
        }

        return [
            'summary' => $summary,
            'thesis' => array_slice($thesis, 0, 5),
            'variant' => trim((string) ($reply['variant'] ?? '')),
            'written_by' => 'AI summary of the figures in this report',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function facts(Stock $stock, array $m, array $scores, array $flags, array $tech, array $deep, array $docs = []): array
    {
        $recent = fn (array $values, int $n = 5) => array_slice(array_values(array_filter($values, fn ($v) => $v !== null)), -$n);

        return array_filter([
            'company' => $stock->company_name ?: $stock->symbol,
            'symbol' => $stock->symbol,
            'sector' => $stock->sector,
            'price_rs' => $m['price'],
            'market_cap_cr' => $m['market_cap_cr'],
            'pe' => $m['pe'],
            'pb' => $m['pb'],
            'roe_pct' => $m['roe'],
            'roce_pct' => $m['roce'],
            'sales_last_5_years_cr' => $recent($m['sales']),
            'net_profit_last_5_years_cr' => $recent($m['pat']),
            'operating_margin_last_5_years_pct' => $recent($m['opm']),
            'sales_growth_3y_pct' => $m['sales_cagr_3'],
            'profit_growth_3y_pct' => $m['profit_cagr_3'],
            'debt_to_equity' => $m['debt_equity'],
            'growth_implied_by_pe_pct' => $m['implied_growth'],
            'scores_out_of_10' => $scores,
            'forensic_checks' => array_map(fn ($f) => $f['check'].': '.$f['status'], array_filter($flags, fn ($f) => $f['status'] !== ResearchReportBuilder::AWAITING)),
            'technical_trend' => $tech['verdict'] ?? null,
            'one_year_return_pct' => $tech['return_1y'] ?? null,
            'nifty_one_year_return_pct' => $tech['nifty_1y'] ?? null,
            'mutual_fund_net_buying_streak_months' => ($deep['flows']['available'] ?? false) ? $deep['flows']['streak'] : null,
            'sector_fund_flow_signal' => $deep['sector']['signal'] ?? null,
            // A few findings from the company's own documents (already limited to what they state).
            'business_overview_from_annual_report' => $docs['annual_report']['analysis']['business']['business_overview'] ?? null,
            'latest_call_highlights' => array_slice((array) ($docs['call']['analysis']['highlights'] ?? []), 0, 4) ?: null,
            'latest_call_management_tone' => $docs['call']['analysis']['management_tone'] ?? null,
        ], fn ($value) => $value !== null && $value !== []);
    }

    /**
     * @return array{summary: string, thesis: array<int, string>, variant: string, written_by: string}
     */
    private function fallback(Stock $stock, array $facts): array
    {
        $name = $facts['company'];
        $parts = [sprintf('%s (%s)%s.', $name, $stock->symbol, isset($facts['sector']) ? ' is listed in the '.$facts['sector'].' sector' : '')];
        if (isset($facts['sales_growth_3y_pct'], $facts['profit_growth_3y_pct'])) {
            $parts[] = sprintf('Over three years sales grew about %s%% and profit about %s%% a year.', $facts['sales_growth_3y_pct'], $facts['profit_growth_3y_pct']);
        }
        if (isset($facts['roce_pct'])) {
            $parts[] = sprintf('Return on capital employed is %s%%%s.', $facts['roce_pct'], isset($facts['debt_to_equity']) ? ' with debt at '.$facts['debt_to_equity'].'x equity' : '');
        }
        if (isset($facts['pe'])) {
            $parts[] = sprintf('The shares trade at %sx trailing earnings.', $facts['pe']);
        }
        if (isset($facts['technical_trend'])) {
            $parts[] = 'The price trend is '.strtolower($facts['technical_trend']).'.';
        }

        $thesis = array_values(array_filter([
            isset($facts['profit_growth_3y_pct']) ? 'Profit has compounded at about '.$facts['profit_growth_3y_pct'].'% a year over three years.' : null,
            isset($facts['mutual_fund_net_buying_streak_months']) && $facts['mutual_fund_net_buying_streak_months'] >= 2 ? 'Mutual funds have been net buyers for '.$facts['mutual_fund_net_buying_streak_months'].' months in a row.' : null,
            isset($facts['debt_to_equity']) ? ($facts['debt_to_equity'] < 0.5 ? 'The balance sheet carries little debt.' : 'Debt is significant relative to equity.') : null,
        ]));

        return ['summary' => implode(' ', $parts), 'thesis' => $thesis, 'variant' => '', 'written_by' => 'Rule-based summary'];
    }

    /**
     * Catch advice the model was told not to give.
     */
    private function advises(string $text): bool
    {
        return preg_match('/\b(strong buy|buy rating|we recommend|investors should|target price|accumulate|book profits?|sell rating)\b/i', $text) === 1;
    }
}
