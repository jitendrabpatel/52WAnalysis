<?php

namespace App\Services\Research;

use App\Exceptions\LlmException;
use App\Models\Stock;
use App\Services\Llm\LlmRouter;
use Illuminate\Support\Facades\DB;

/**
 * The "analyst pass" of a research report: a language model reads the computed facts (financials,
 * forensic checks, technicals, fund flows, document findings) and writes the judgement an analyst
 * would: business and moat assessment, industry context, management, growth drivers, risks,
 * scenario assumptions and a verdict. Every outside fact it adds is tagged as AI knowledge or
 * web-sourced so the report keeps it apart from verified company figures.
 *
 * Scenario assumptions come from the model; the arithmetic (EPS and value per share) is done here
 * from the real share count, so the numbers always add up.
 */
class ResearchAnalyst
{
    public const FRESH_FOR_DAYS = 7;

    private const RULES = 'You are a senior Indian equity research analyst at a top institutional brokerage, writing for an Indian retail audience. '
        .'Base every judgement on the FACTS JSON; quote its numbers exactly. You may add industry, competitor and market context from your own knowledge or web search, '
        .'but tag each such item: "source":"company" when it comes from the facts, "ai" when from your general knowledge, "web" when from a web search. Never invent company-specific numbers. '
        .'Be specific and analytical, like the best sell-side reports: explain what the numbers mean, not just what they are. '
        .'Do not say buy, sell, accumulate or give a target price, except in the one field that asks. Reply with a single JSON object.';

    public function __construct(private readonly LlmRouter $llm) {}

    public function isAvailable(): bool
    {
        return $this->llm->isAvailable();
    }

    public function needsAnalysis(Stock $stock): bool
    {
        return $this->isAvailable() && ! DB::table('research_analyses')->where('stock_id', $stock->id)->where('created_at', '>=', now()->subDays(self::FRESH_FOR_DAYS))->exists();
    }

    /**
     * @return array{payload: array<string, mixed>, provider: string, sources: array<int, array{title: string, url: string}>, created_at: string}|null
     */
    public function latest(Stock $stock): ?array
    {
        $row = DB::table('research_analyses')->where('stock_id', $stock->id)->orderByDesc('id')->first();

        return $row === null ? null : [
            'payload' => json_decode($row->payload, true) ?: [],
            'provider' => $row->provider,
            'sources' => json_decode((string) $row->sources, true) ?: [],
            'created_at' => (string) $row->created_at,
        ];
    }

    /**
     * Run the four analyst steps and store the result.
     *
     * @param  array<string, mixed>  $facts  from ResearchReportBuilder::analysisFacts()
     */
    public function analyse(Stock $stock, array $facts): void
    {
        $factsJson = json_encode($facts, JSON_UNESCAPED_UNICODE);
        $providers = [];
        $sources = [];
        $run = function (string $task, int $maxTokens, bool $search = false) use ($factsJson, &$providers, &$sources): array {
            try {
                $reply = $this->llm->json(self::RULES, $task."\n\nFACTS:\n".$factsJson, $maxTokens, $search);
            } catch (LlmException) {
                return [];
            }
            $providers[] = $reply['provider'];
            $sources = [...$sources, ...$reply['sources']];

            return $reply['data'];
        };

        $business = $run('Write the business and industry analysis. JSON: {"business_model":"paragraph","revenue_character":"paragraph interpreting the revenue and margin pattern",'
            .'"characteristics":[""],"customer_concentration":{"level":"HIGH|MEDIUM|LOW","why":""},"competitive_advantages":[""],'
            .'"business_quality":{"score":1-10,"why":""},"moat":{"score":1-10,"why":""},'
            .'"industry":{"rows":[{"parameter":"e.g. market size, growth, sub-segment size, company share","value":"","source":"company|ai|web"}],'
            .'"tailwinds":[{"text":"","source":"company|ai|web"}],"headwinds":[{"text":"","source":"company|ai|web"}],"regulation":[""],"structure":"paragraph naming the main competitors",'
            .'"disruption":{"level":"LOW|MODERATE|HIGH","risks":[""]}},'
            .'"peers":[{"name":"","nse_symbol":"","why":"same line of business"}]} with 3-4 listed Indian peers.', 3500, true);

        $management = $run('Assess management, the financial record and valuation. JSON: {"management":{"score":1-10,"why":"","capital_allocation":{"verdict":"GOOD|MIXED|POOR","why":""},"governance":[""]},'
            .'"financial_reading":["4-6 sharp observations on growth, margins, returns, cash flow and working capital, each with the numbers"],'
            .'"balance_sheet":{"score":1-10,"why":""},"red_flags_comment":"paragraph on the forensic checks",'
            .'"valuation":{"verdict":"UNDERVALUED|FAIRLY VALUED|OVERVALUED","why":"compare with growth, history and peers"}}', 2500);

        $outlook = $run('Lay out growth drivers, risks and scenarios for the next 1-2 years. JSON: {"growth_drivers":[{"driver":"","description":"","impact":"HIGH|MEDIUM|LOW","probability":"High|Medium|Low","timeline":""}],'
            .'"growth_assessment":"paragraph","risks":[{"risk":"","description":"","severity":"HIGH|MODERATE|LOW","probability":"High|Medium|Low"}],'
            .'"scenarios":[{"case":"Bear","probability":0-100,"revenue_cr":0,"pat_margin_pct":0,"valuation_method":"PE|PB","multiple":0,"rationale":""},{"case":"Base",...},{"case":"Bull",...}]}. '
            .'Scenario revenue is for the next financial year in rupee crore; probabilities add up to 100; use PB when earnings would be negative. '
            .'The multiple must be a sustainable, sector-typical one (P/E usually 8-40, P/B 0.5-6). Never reuse the current P/E when earnings are depressed or unusually high.', 2500);

        $verdict = $run('Write the summary and verdict, using these earlier conclusions as well: '.json_encode(['business' => array_intersect_key($business, array_flip(['business_quality', 'moat', 'customer_concentration'])), 'management' => $management['management']['score'] ?? null, 'valuation' => $management['valuation'] ?? null, 'growth' => $outlook['growth_assessment'] ?? null], JSON_UNESCAPED_UNICODE)
            .' JSON: {"summary":"5-7 sentence executive summary","thesis":[{"point":"","assessment":""}],"variant_perception":"paragraph: what the market may be missing or over-pricing",'
            .'"wealth_creation":{"multibagger_pct":0,"five_x_pct":0,"ten_x_pct":0,"assumptions":[""]},"key_triggers":[""],"key_risks":[""],'
            .'"final_view":"paragraph, descriptive, no buy/sell words","allocation_answer":{"answer":"YES|NO","why":"Would you personally allocate capital to this company today if managing a long-term portfolio? one paragraph"}}', 2500);

        if (array_filter([$business, $management, $outlook, $verdict]) === []) {
            return;
        }

        $payload = [
            'business' => $business,
            'management' => $management,
            'outlook' => ['scenarios' => $this->priceScenarios((array) ($outlook['scenarios'] ?? []), $facts)] + $outlook,
            'verdict' => $verdict,
        ];

        DB::table('research_analyses')->insert([
            'stock_id' => $stock->id,
            'provider' => implode(', ', array_unique($providers)),
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'sources' => json_encode(array_values(array_unique($sources, SORT_REGULAR)), JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Value per share for each scenario from the model's assumptions and the real share count.
     *
     * @param  array<int, array<string, mixed>>  $scenarios
     * @param  array<string, mixed>  $facts
     * @return array<int, array<string, mixed>>
     */
    public function priceScenarios(array $scenarios, array $facts): array
    {
        $sharesCr = (float) ($facts['valuation']['shares_crore'] ?? 0);
        $price = (float) ($facts['valuation']['price_rs'] ?? 0);
        $bookPerShare = (float) ($facts['valuation']['book_value_per_share_rs'] ?? 0);
        $priced = [];
        foreach ($scenarios as $scenario) {
            if (! is_array($scenario) || ! isset($scenario['case'])) {
                continue;
            }
            // Re-pricing a stored scenario: keep the analyst's original multiple, not the capped one.
            $scenario['multiple'] = $scenario['multiple_asked'] ?? $scenario['multiple'] ?? 0;
            $revenue = (float) ($scenario['revenue_cr'] ?? 0);
            $margin = (float) ($scenario['pat_margin_pct'] ?? 0);
            $method = strtoupper((string) ($scenario['valuation_method'] ?? $scenario['method'] ?? 'PE')) === 'PB' ? 'PB' : 'PE';
            // Guard against distorted multiples (a P/E of 600 on collapsed earnings is not a valuation).
            $asked = (float) ($scenario['multiple'] ?? 0);
            $multiple = $method === 'PB' ? max(0.3, min(8.0, $asked)) : max(5.0, min(60.0, $asked));
            $eps = $sharesCr > 0 ? round($revenue * $margin / 100 / $sharesCr, 2) : null;
            $value = match (true) {
                $method === 'PB' && $bookPerShare > 0 => round($bookPerShare * $multiple),
                $eps !== null && $eps > 0 => round($eps * $multiple),
                default => null,
            };
            $priced[] = [
                'case' => (string) $scenario['case'],
                'probability' => (int) ($scenario['probability'] ?? 0),
                'revenue_cr' => $revenue,
                'pat_margin_pct' => $margin,
                'eps' => $eps,
                'method' => $method,
                'multiple' => $multiple,
                'multiple_capped' => abs($asked - $multiple) > 0.001,
                'multiple_asked' => $asked,
                'value' => $value,
                'upside_pct' => $value !== null && $price > 0 ? round(($value / $price - 1) * 100, 1) : null,
                'rationale' => (string) ($scenario['rationale'] ?? ''),
            ];
        }

        return $priced;
    }
}
