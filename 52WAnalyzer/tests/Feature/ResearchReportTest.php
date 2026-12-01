<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\User;
use App\Services\Research\ResearchAnalytics;
use App\Services\Research\ScreenerFundamentals;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;
use ZipArchive;

class ResearchReportTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.groq.key' => null]);
        Http::preventStrayRequests();
        Http::fake([
            'www.screener.in/company/ACMEPHARM/consolidated/' => Http::response($this->companyPage()),
            'query1.finance.yahoo.com/v8/finance/chart/ACMEPHARM.NS*' => Http::response($this->chart(260, 400, 1.0)),
            'query1.finance.yahoo.com/v8/finance/chart/%5ENSEI*' => Http::response($this->chart(260, 24000, 10)),
            'query1.finance.yahoo.com/*' => Http::response([], 404),
            'www.screener.in/*' => Http::response('', 404),
        ]);
    }

    public function test_the_parser_reads_ratios_tables_growth_and_documents(): void
    {
        $page = app(ScreenerFundamentals::class)->parse($this->companyPage(), 'https://example.test');

        $this->assertSame(['market_cap_cr' => 4000.0, 'price' => 500.0, 'high_52w' => 560.0, 'low_52w' => 300.0, 'pe' => 25.0, 'book_value' => 100.0, 'dividend_yield' => 0.5, 'roce' => 22.0, 'roe' => 18.0, 'face_value' => 10.0], $page['top']);
        $this->assertSame(['Mar 2021', 'Mar 2022', 'Mar 2023', 'Mar 2024', 'Mar 2025', 'TTM'], $page['annual']['periods']);
        $this->assertSame([100.0, 120.0, 150.0, 180.0, 220.0, 240.0], $page['annual']['rows']['Sales']);
        $this->assertSame(30.0, $page['growth']['sales']['3_years']);
        $this->assertSame('Annual Report 2025', $page['documents']['annual_reports'][0]['title']);
        $this->assertSame(['Company is almost debt free.'], $page['pros']);
    }

    public function test_a_client_gets_the_full_report_without_ratings_or_target_prices(): void
    {
        $this->stock();
        $client = User::factory()->subscribed('PRO')->create();

        // Opening the report uses one of the plan's monthly company reports.
        $this->actingAs($client)->post(route('research.open', 'ACMEPHARM'))->assertRedirect(route('research.show', 'ACMEPHARM'));
        $this->actingAs($client)->post(route('research.generate', 'ACMEPHARM'))->assertRedirect(route('research.show', 'ACMEPHARM'));
        $this->assertSame(1, DB::table('research_reports')->count());

        $page = $this->actingAs($client)->get(route('research.show', 'ACMEPHARM'))->assertOk();
        $page->assertSee('Acme Pharma Ltd')
            ->assertSee('Financial Analysis')
            ->assertSee('Forensic Accounting &amp; Red Flags', false)
            ->assertSee('Equity dilution')
            ->assertSee('Technical trend')
            ->assertSee('Scenario Analysis')
            ->assertSee('not registered with SEBI as a Research Analyst')
            ->assertSee('Annual Report 2025')
            ->assertSee('Awaiting Disclosure')
            ->assertDontSee('Admin only')
            ->assertDontSee('Rating (admin)')
            ->assertDontSee('Would I allocate capital');

        $download = $this->actingAs($client)->get(route('research.download', 'ACMEPHARM'))->assertOk();
        $text = $this->docxText($download->baseResponse);
        $this->assertStringContainsString('ACME PHARMA LTD', $text);
        $this->assertStringContainsString('FINANCIAL ANALYSIS', $text);
        $this->assertStringNotContainsString('Would I allocate capital', $text);
        $this->assertStringNotContainsString('Fair value', $text);
    }

    public function test_the_admin_also_sees_the_rating_fair_value_and_allocation_call(): void
    {
        $this->stock();
        $admin = User::factory()->create(['role' => 'admin', 'subscription_tier' => 'ELITE', 'subscription_status' => 'ACTIVE', 'subscription_ends_at' => now()->addYear()]);

        $this->actingAs($admin)->post(route('research.generate', 'ACMEPHARM'))->assertRedirect();

        $this->actingAs($admin)->get(route('research.show', 'ACMEPHARM'))
            ->assertOk()
            ->assertSee('Internal view.')
            ->assertSee('Rating (admin)')
            ->assertSee('Would I allocate capital today?')
            ->assertSee('Suggested entry range');

        $text = $this->docxText($this->actingAs($admin)->get(route('research.download', 'ACMEPHARM'))->assertOk()->baseResponse);
        $this->assertStringContainsString('Would I allocate capital today?', $text);
    }

    public function test_plans_without_research_reports_are_sent_to_pricing(): void
    {
        $this->stock();

        // Every paid plan includes company reports; a free account does not.
        $this->actingAs(User::factory()->create())->get(route('research.show', 'ACMEPHARM'))->assertRedirect();
        $this->get(route('research.show', 'ACMEPHARM'))->assertRedirect();
    }

    public function test_the_analytics_are_correct(): void
    {
        $this->assertSame(20.0, ResearchAnalytics::cagr([100, 120, 144]));
        $this->assertSame('Improving', ResearchAnalytics::trend([10, 12, 14, 16]));
        $this->assertSame('Deteriorating', ResearchAnalytics::trend([50, 60, 70, 80], false));
        $this->assertSame('Stable', ResearchAnalytics::trend([20, 20.1, 19.9, 20]));
        $this->assertSame(100.0, ResearchAnalytics::rsi(range(1, 30)));
        // (0.12 x 25 - 1) / (25 + 1) = 7.7%
        $this->assertSame(7.7, ResearchAnalytics::impliedGrowth(25));
    }

    private function stock(): Stock
    {
        return Stock::create(['symbol' => 'ACMEPHARM', 'company_name' => 'Acme Pharma Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY', 'isin' => 'INE000A01011']);
    }

    private function docxText(BinaryFileResponse $response): string
    {
        $zip = new ZipArchive;
        $zip->open($response->getFile()->getPathname());
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        return html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * @return array<string, mixed>
     */
    private function chart(int $days, float $start, float $step): array
    {
        $timestamps = [];
        $closes = [];
        foreach (range(0, $days - 1) as $day) {
            $timestamps[] = now()->subDays($days - $day)->startOfDay()->timestamp;
            $closes[] = $start + $day * $step + ($day % 5) * $step;
        }

        return ['chart' => ['result' => [[
            'timestamp' => $timestamps,
            'indicators' => ['quote' => [[
                'open' => $closes,
                'high' => array_map(fn ($c) => $c * 1.01, $closes),
                'low' => array_map(fn ($c) => $c * 0.99, $closes),
                'close' => $closes,
                'volume' => array_fill(0, $days, 50000),
            ]]],
        ]]]];
    }

    private function table(string $id, array $periods, array $rows, string $extra = ''): string
    {
        $head = '<th></th>'.implode('', array_map(fn ($p) => "<th>{$p}</th>", $periods));
        $body = '';
        foreach ($rows as $label => $values) {
            $body .= '<tr><td class="text"><button>'.$label.'&nbsp;<span>+</span></button></td>'.implode('', array_map(fn ($v) => '<td>'.$v.'</td>', $values)).'</tr>';
        }

        return "<section id=\"{$id}\"><table class=\"data-table\"><thead><tr>{$head}</tr></thead><tbody>{$body}</tbody></table>{$extra}</section>";
    }

    private function companyPage(): string
    {
        $years = ['Mar 2021', 'Mar 2022', 'Mar 2023', 'Mar 2024', 'Mar 2025'];
        $ranges = '<table class="ranges-table"><tr><th>Compounded Sales Growth</th></tr><tr><td>5 Years:</td><td>22%</td></tr><tr><td>3 Years:</td><td>30%</td></tr><tr><td>TTM:</td><td>33%</td></tr></table>'
            .'<table class="ranges-table"><tr><th>Compounded Profit Growth</th></tr><tr><td>5 Years:</td><td>25%</td></tr><tr><td>3 Years:</td><td>28%</td></tr><tr><td>TTM:</td><td>30%</td></tr></table>';
        $top = '';
        foreach ([['Market Cap', '₹ <span class="number">4,000</span> Cr.'], ['Current Price', '₹ <span class="number">500</span>'], ['High / Low', '₹ <span class="number">560</span> / <span class="number">300</span>'], ['Stock P/E', '<span class="number">25.0</span>'], ['Book Value', '₹ <span class="number">100</span>'], ['Dividend Yield', '<span class="number">0.50</span> %'], ['ROCE', '<span class="number">22.0</span> %'], ['ROE', '<span class="number">18.0</span> %'], ['Face Value', '₹ <span class="number">10.0</span>']] as [$name, $value]) {
            $top .= "<li><span class=\"name\">{$name}</span><span class=\"nowrap value\">{$value}</span></li>";
        }

        return '<html><body><h1>Acme Pharma Ltd</h1>'
            .'<div class="company-profile"><div class="about"><p>Acme Pharma makes generic medicines. [1]</p></div></div>'
            .'<ul id="top-ratios">'.$top.'</ul>'
            .'<div class="pros"><ul><li>Company is almost debt free.</li></ul></div><div class="cons"><ul><li>Stock is trading at 5 times its book value</li></ul></div>'
            .$this->table('quarters', ['Jun 2025', 'Sep 2025'], ['Sales' => ['58', '62'], 'YoY Sales growth' => ['30%', '33%'], 'Operating Profit' => ['12', '14'], 'OPM %' => ['21%', '23%'], 'Net Profit' => ['8', '9'], 'EPS in Rs' => ['1.00', '1.13']])
            .$this->table('profit-loss', array_merge($years, ['TTM']), [
                'Sales' => ['100', '120', '150', '180', '220', '240'],
                'Operating Profit' => ['18', '22', '29', '36', '46', '52'],
                'OPM %' => ['18%', '18%', '19%', '20%', '21%', '22%'],
                'Other Income' => ['1', '1', '2', '2', '2', '2'],
                'Interest' => ['3', '3', '2', '2', '2', '2'],
                'Profit before tax' => ['12', '15', '21', '27', '35', '40'],
                'Tax %' => ['25%', '25%', '25%', '25%', '25%', ''],
                'Net Profit' => ['9', '11', '16', '20', '26', '30'],
                'EPS in Rs' => ['1.13', '1.38', '2.00', '2.50', '3.25', '3.75'],
                'Dividend Payout %' => ['10%', '10%', '10%', '10%', '10%', ''],
            ], $ranges)
            .$this->table('balance-sheet', array_merge($years, ['Sep 2025']), [
                'Equity Capital' => ['6', '6', '8', '8', '8', '8'],
                'Reserves' => ['60', '70', '120', '140', '170', '180'],
                'Borrowings' => ['20', '18', '10', '8', '5', '4'],
                'CWIP' => ['2', '3', '20', '25', '30', '35'],
                'Total Assets' => ['110', '120', '170', '195', '230', '240'],
            ])
            .$this->table('cash-flow', $years, [
                'Cash from Operating Activity' => ['10', '12', '15', '20', '25'],
                'Cash from Investing Activity' => ['-8', '-9', '-25', '-20', '-22'],
                'Cash from Financing Activity' => ['-2', '-3', '12', '-2', '-3'],
                'Free Cash Flow' => ['2', '3', '-10', '0', '3'],
            ])
            .$this->table('ratios', $years, ['Debtor Days' => ['60', '62', '64', '66', '70'], 'Inventory Days' => ['90', '92', '95', '96', '98'], 'Cash Conversion Cycle' => ['80', '82', '84', '85', '88'], 'Working Capital Days' => ['40', '41', '42', '43', '44'], 'ROCE %' => ['18%', '19%', '20%', '21%', '22%']])
            .$this->table('shareholding', ['Dec 2024', 'Mar 2025', 'Jun 2025', 'Sep 2025'], ['Promoters' => ['60.00%', '60.00%', '59.50%', '59.50%'], 'FIIs' => ['5.00%', '5.50%', '6.00%', '6.50%'], 'DIIs' => ['8.00%', '8.00%', '8.50%', '9.00%'], 'Public' => ['27.00%', '26.50%', '26.00%', '25.00%'], 'No. of Shareholders' => ['10,000', '11,000', '12,000', '13,000']])
            .'<section id="documents"><a href="https://archives.nseindia.com/annual_reports/AR_ACME_2025.pdf">Annual Report 2025</a><a href="https://nsearchives.nseindia.com/corporate/ACME_Transcript.pdf">Con. Call Updates - Transcript</a></section>'
            .'</body></html>';
    }
}
