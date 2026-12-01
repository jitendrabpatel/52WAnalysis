<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\User;
use App\Services\Research\DocumentReader;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ResearchDocumentsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const ANNUAL_REPORT = 'https://archives.example.test/annual_reports/AR_ACME_2025.pdf';

    private const CALL = 'https://archives.example.test/corporate/ACME_Q2_Transcript.pdf';

    private const OLDER_CALL = 'https://archives.example.test/corporate/ACME_Q2_FY25_Transcript.pdf';

    public function test_the_reader_extracts_pages_and_picks_the_pages_about_a_topic(): void
    {
        $reader = app(DocumentReader::class);
        $pages = $reader->pagesFromPdf($this->pdf([
            $this->filler('Forward looking statements and cover notes for shareholders of the company.'),
            $this->filler('Management Discussion and Analysis. Industry overview: the market size is Rs 50,000 crore growing at a CAGR of 9 percent. Our segment mix and capacity expansion.'),
            $this->filler('Independent auditor report with an unmodified opinion. Key audit matter: revenue recognition. Related party transactions were at arm length. Contingent liabilities of Rs 12 crore.'),
        ]));

        $this->assertCount(3, $pages);
        $this->assertStringContainsString('Management Discussion', $reader->passages($pages, 'business', 5000));
        $this->assertStringNotContainsString('Management Discussion', $reader->passages($pages, 'governance', 5000));
        $this->assertStringContainsString('Key audit matter', $reader->passages($pages, 'governance', 5000));
    }

    public function test_annual_reports_and_calls_are_read_and_fill_the_document_sections(): void
    {
        config(['services.groq.key' => 'test-key']);
        Stock::create(['symbol' => 'ACMEPHARM', 'company_name' => 'Acme Pharma Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
        $this->fakeSources();
        $client = User::factory()->subscribed('PRO')->create();

        $this->actingAs($client)->post(route('research.open', 'ACMEPHARM'));
        // Generating starts the reading (the queue runs straight away in tests) and regenerates the report.
        $this->actingAs($client)->post(route('research.generate', 'ACMEPHARM'))
            ->assertRedirect(route('research.show', 'ACMEPHARM'))
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'reading the annual report'));

        $this->assertSame(['done', 'done', 'done'], DB::table('research_documents')->orderBy('id')->pluck('status')->all());
        $this->assertSame(2, DB::table('research_reports')->count());

        $page = $this->actingAs($client)->get(route('research.show', 'ACMEPHARM'))->assertOk();
        $page->assertSee('Immunosuppressants')
            ->assertSee('Fermentation-based APIs sit between')
            ->assertSee('Global market of USD 4 billion')
            ->assertSee('Deloitte Haskins &amp; Sells', false)
            ->assertSee('Revenue recognition for exports')
            ->assertSee('Arm&#039;s-length sales to a subsidiary', false)
            ->assertSee('Revenue to grow 20% in FY26')
            ->assertSee('Delivered')
            ->assertSee('Margin guidance of 40% to 42%')
            ->assertSee('New injectable plant')
            ->assertSee('HIGH')
            ->assertSee('Source: Annual Report 2025')
            ->assertDontSee('Reading the annual report and call transcripts');

        // The AI analyst's view, labelled, with scenario values worked out from the share count.
        $page->assertSee('Written by the AI analyst')
            ->assertSee('Steady margins and returns above 20%.')
            ->assertSee('7 / 10')
            ->assertSee('Global fermentation API market')
            ->assertSee('Web search')
            ->assertSee('China plus one sourcing shift')
            ->assertSee('AI knowledge')
            ->assertSee('New fermentation block')
            ->assertSee('Risk matrix')
            ->assertSee('Acme Pharma is a steadily compounding API maker')
            ->assertDontSee('Quality at a fair price.')
            // Analytics mode (not SEBI-registered): the valuation call is an opinion, hidden from clients.
            ->assertDontSee('Valuation view: FAIRLY VALUED');
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get(route('research.show', 'ACMEPHARM'))
            ->assertSee('Valuation view: FAIRLY VALUED')
            ->assertSee('Hidden from users (opinion)');
        // Base case: 260 cr x 12% = 31.2 cr profit over 8 cr shares (30 cr / 3.75 EPS) = 3.90 EPS x 22 = 86.
        $this->assertEquals(86, collect(DB::table('research_analyses')->value('payload') ? json_decode(DB::table('research_analyses')->value('payload'), true)['outlook']['scenarios'] : [])->firstWhere('case', 'Base')['value']);

        $this->actingAs($client)->getJson(route('research.status', 'ACMEPHARM'))
            ->assertOk()
            ->assertJsonPath('data.done', 3)
            ->assertJsonPath('data.reading', false);
    }

    public function test_an_unreadable_document_is_reported_and_its_sections_still_link_to_it(): void
    {
        config(['services.groq.key' => 'test-key']);
        Stock::create(['symbol' => 'ACMEPHARM', 'company_name' => 'Acme Pharma Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
        $this->fakeSources(annualReport: Http::response('<html>Not found</html>', 200));
        $admin = User::factory()->create(['role' => 'admin', 'subscription_tier' => 'ELITE', 'subscription_status' => 'ACTIVE', 'subscription_ends_at' => now()->addYear()]);

        $this->actingAs($admin)->post(route('research.generate', 'ACMEPHARM'))->assertRedirect();

        $this->assertSame('failed', DB::table('research_documents')->where('kind', 'annual_report')->value('status'));
        $this->actingAs($admin)->get(route('research.show', 'ACMEPHARM'))
            ->assertOk()
            ->assertSee('Some documents could not be read')
            ->assertSee('Annual Report 2025')
            ->assertSee('Margin guidance of 40% to 42%');
    }

    private function fakeSources(mixed $annualReport = null): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'www.screener.in/company/ACMEPHARM/consolidated/' => Http::response($this->companyPage()),
            'query1.finance.yahoo.com/*' => Http::response([], 404),
            self::ANNUAL_REPORT => $annualReport ?? Http::response($this->pdf([
                $this->filler('Management Discussion and Analysis. Industry overview, market size and CAGR. Our segment portfolio and capacity expansion plans. Value chain of fermentation.'),
                $this->filler('Independent auditor report. Key audit matter. Related party transactions. Contingent liabilities. Statutory auditor and pledge disclosure.'),
            ])),
            self::CALL => Http::response($this->pdf([$this->filler('Cover page of the earnings call.'), $this->filler('We expect guidance for margins going forward. Capacity and launch pipeline discussed with demand outlook.')])),
            self::OLDER_CALL => Http::response($this->pdf([$this->filler('Cover page of an older call.'), $this->filler('We expect revenue growth of 20 percent next year with guidance on margin going forward.')])),
            'api.groq.com/*' => function (Request $request) {
                $prompt = (string) ($request['messages'][1]['content'] ?? '');

                return Http::response(['choices' => [['message' => ['content' => json_encode($this->modelAnswer($prompt))]]]]);
            },
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function modelAnswer(string $prompt): array
    {
        return match (true) {
            str_contains($prompt, 'Management Discussion & Analysis and business pages') => [
                'business_overview' => 'Acme makes fermentation-based APIs and formulations.',
                'segments' => [['name' => 'Immunosuppressants', 'detail' => 'Largest segment by revenue.']],
                'products' => ['Mycophenolate'],
                'customers' => 'Generic drug makers in 70 countries.',
                'value_chain' => 'Fermentation-based APIs sit between raw-material suppliers and formulation makers.',
                'industry' => ['size' => 'Global market of USD 4 billion', 'growth' => '7% a year', 'drivers' => ['Patent expiries'], 'headwinds' => ['Price erosion']],
                'market_share_claims' => ['Among the top producers of immunosuppressant APIs.'],
                'capacity_and_capex' => ['New fermentation block of 300 KL by FY27.'],
                'strategy' => ['Move into formulations.'],
                'chairman_or_md_message' => ['Focus on regulated markets.'],
                'risks' => ['Dependence on a few molecules.'],
            ],
            str_contains($prompt, "auditor's report, notes, corporate governance") => [
                'auditor' => ['name' => 'Deloitte Haskins & Sells', 'opinion' => 'Unmodified opinion', 'key_audit_matters' => ['Revenue recognition for exports']],
                'related_party_transactions' => ['finding' => "Arm's-length sales to a subsidiary.", 'concern' => 'none'],
                'contingent_liabilities' => ['finding' => 'Rs 12 crore of tax demands under appeal.', 'concern' => 'watch'],
                'promoter_pledge' => ['finding' => 'No promoter shares are pledged.', 'concern' => 'none'],
                'auditor_remarks' => ['finding' => 'No qualifications.', 'concern' => 'none'],
                'board_and_management' => 'Eight directors, four independent.',
            ],
            str_contains($prompt, 'OLDER earnings-call transcript') => [
                'call_period' => 'Q2 FY25',
                'checks' => [['promise' => 'Revenue to grow 20% in FY26', 'actual' => 'Sales grew 22% in FY26', 'verdict' => 'Delivered']],
                'credibility' => 'Management met its main revenue promise.',
            ],
            str_contains($prompt, 'earnings-call transcript') => [
                'period' => 'Q2 FY26',
                'highlights' => ['Revenue up 18% year on year.'],
                'guidance' => [['metric' => 'EBITDA margin', 'statement' => 'Margin guidance of 40% to 42%', 'timeframe' => 'FY26']],
                'analyst_concerns' => ['Pricing pressure in the US.'],
                'management_tone' => 'confident: orders are ahead of plan',
                'growth_triggers' => [['name' => 'New injectable plant', 'what' => 'Commissioned in Q1', 'quantified_impact' => 'Rs 200 crore revenue at peak', 'timeline' => 'FY27', 'conviction' => 'HIGH']],
            ],
            str_contains($prompt, 'Write the business and industry analysis') => [
                'business_model' => 'Acme sells fermentation APIs to generic makers under long-term supply contracts.',
                'revenue_character' => 'Revenue has compounded steadily, pointing to repeat business rather than one-off projects.',
                'customer_concentration' => ['level' => 'MEDIUM', 'why' => 'Top customers are large generic makers.'],
                'competitive_advantages' => ['Regulatory approvals in the US and EU.'],
                'business_quality' => ['score' => 7, 'why' => 'Steady margins and returns above 20%.'],
                'moat' => ['score' => 6, 'why' => 'Approvals take years to obtain.'],
                'industry' => [
                    'rows' => [['parameter' => 'Global fermentation API market', 'value' => 'about USD 5 billion', 'source' => 'web']],
                    'tailwinds' => [['text' => 'China plus one sourcing shift', 'source' => 'ai']],
                    'headwinds' => [['text' => 'Price erosion in generics', 'source' => 'company']],
                    'structure' => 'Competes with Biocon and Divi\'s Laboratories.',
                    'disruption' => ['level' => 'LOW', 'risks' => ['Synthetic routes replacing fermentation']],
                ],
                'peers' => [['name' => 'Peer Pharma', 'nse_symbol' => 'PEERPHARM', 'why' => 'Fermentation APIs']],
            ],
            str_contains($prompt, 'Assess management, the financial record and valuation') => [
                'management' => ['score' => 6, 'why' => 'Steady execution.', 'capital_allocation' => ['verdict' => 'GOOD', 'why' => 'Capex funded from cash flow.'], 'governance' => ['Clean audit opinion.']],
                'financial_reading' => ['Sales grew from 150 to 220 crore in two years while margins widened.'],
                'balance_sheet' => ['score' => 8, 'why' => 'Borrowings fell to 5 crore.'],
                'red_flags_comment' => 'Cash conversion is healthy.',
                'valuation' => ['verdict' => 'FAIRLY VALUED', 'why' => 'P/E of 25 matches 28% profit growth.'],
            ],
            str_contains($prompt, 'Lay out growth drivers, risks and scenarios') => [
                'growth_drivers' => [['driver' => 'New fermentation block', 'description' => '300 KL capacity by FY27', 'impact' => 'HIGH', 'probability' => 'High', 'timeline' => 'FY27']],
                'growth_assessment' => 'Capacity doubles by FY27.',
                'risks' => [['risk' => 'Customer concentration', 'description' => 'Few large buyers', 'severity' => 'MODERATE', 'probability' => 'Medium']],
                'scenarios' => [
                    ['case' => 'Bear', 'probability' => 25, 'revenue_cr' => 200, 'pat_margin_pct' => 8, 'valuation_method' => 'PE', 'multiple' => 15, 'rationale' => 'Pricing pressure.'],
                    ['case' => 'Base', 'probability' => 50, 'revenue_cr' => 260, 'pat_margin_pct' => 12, 'valuation_method' => 'PE', 'multiple' => 22, 'rationale' => 'Capacity ramps up.'],
                    ['case' => 'Bull', 'probability' => 25, 'revenue_cr' => 300, 'pat_margin_pct' => 14, 'valuation_method' => 'PE', 'multiple' => 28, 'rationale' => 'New approvals.'],
                ],
            ],
            str_contains($prompt, 'Write the summary and verdict') => [
                'summary' => 'Acme Pharma is a steadily compounding API maker with a clean balance sheet.',
                'thesis' => [['point' => 'Capacity doubling by FY27', 'assessment' => 'Positive']],
                'variant_perception' => 'The market may underrate the new capacity.',
                'wealth_creation' => ['multibagger_pct' => 40, 'five_x_pct' => 10, 'ten_x_pct' => 3, 'assumptions' => ['Margins hold at 12%.']],
                'key_triggers' => ['Capacity commissioning'], 'key_risks' => ['Price erosion'],
                'final_view' => 'A quality compounder at a fair price.',
                'allocation_answer' => ['answer' => 'YES', 'why' => 'Quality at a fair price.'],
            ],
            default => ['summary' => 'Acme Pharma is a profitable drug maker with steady growth.', 'thesis' => ['Profit has grown steadily.'], 'variant' => ''],
        };
    }

    private function filler(string $lead): string
    {
        return $lead.' '.str_repeat('The company continues to operate its plants and serve customers across markets. ', 8);
    }

    /**
     * A minimal valid PDF with one page per text, written with a standard font.
     *
     * @param  array<int, string>  $pages
     */
    private function pdf(array $pages): string
    {
        $objects = [];
        $kids = [];
        $fontId = 3 + count($pages) * 2;
        foreach ($pages as $i => $text) {
            $pageId = 3 + $i * 2;
            $contentId = $pageId + 1;
            $kids[] = "{$pageId} 0 R";
            $lines = '';
            foreach (str_split($text, 80) as $line) {
                $lines .= '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line).") Tj T*\n";
            }
            $stream = "BT /F1 10 Tf 14 TL 40 760 Td\n{$lines}ET";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents {$contentId} 0 R /Resources << /Font << /F1 {$fontId} 0 R >> >> >>";
            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
        }
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($pages).' >>';
        $objects[$fontId] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }

    private function companyPage(): string
    {
        $row = fn (string $label, array $values) => '<tr><td class="text">'.$label.'</td>'.implode('', array_map(fn ($v) => "<td>{$v}</td>", $values)).'</tr>';
        $table = fn (string $id, array $periods, string $rows) => "<section id=\"{$id}\"><table class=\"data-table\"><thead><tr><th></th>".implode('', array_map(fn ($p) => "<th>{$p}</th>", $periods))."</tr></thead><tbody>{$rows}</tbody></table></section>";
        $years = ['Mar 2023', 'Mar 2024', 'Mar 2025', 'TTM'];

        return '<html><body><h1>Acme Pharma Ltd</h1><ul id="top-ratios"><li><span class="name">Market Cap</span><span class="value">₹ <span class="number">4,000</span> Cr.</span></li><li><span class="name">Current Price</span><span class="value">₹ <span class="number">500</span></span></li><li><span class="name">Stock P/E</span><span class="value"><span class="number">25</span></span></li></ul>'
            .$table('quarters', ['Jun 2025', 'Sep 2025'], $row('Sales', ['58', '62']).$row('OPM %', ['21%', '23%']).$row('Net Profit', ['8', '9']))
            .$table('profit-loss', $years, $row('Sales', ['150', '180', '220', '240']).$row('Operating Profit', ['29', '36', '46', '52']).$row('OPM %', ['19%', '20%', '21%', '22%']).$row('Net Profit', ['16', '20', '26', '30']).$row('EPS in Rs', ['2.00', '2.50', '3.25', '3.75']))
            .'<section id="documents"><a href="'.self::ANNUAL_REPORT.'">Annual Report 2025</a>'
            .'<a href="'.self::CALL.'">Con. Call - Transcript Q2 FY26</a><a href="https://archives.example.test/corporate/ACME_Q1_Transcript.pdf">Transcript</a>'
            .'<a href="https://archives.example.test/corporate/ACME_Q4_Transcript.pdf">Transcript</a><a href="'.self::OLDER_CALL.'">Transcript</a></section>'
            .'</body></html>';
    }
}
