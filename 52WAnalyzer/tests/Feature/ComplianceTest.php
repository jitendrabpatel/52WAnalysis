<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Compliance;
use App\Services\Research\ResearchReports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ComplianceTest extends TestCase
{
    use RefreshDatabase;

    private string $recentDate;

    private string $oldDate;

    protected function setUp(): void
    {
        parent::setUp();

        $acme = DB::table('stocks')->insertGetId(['symbol' => 'ACME', 'company_name' => 'Acme Limited', 'series' => 'EQ', 'is_active' => true]);
        $oldco = DB::table('stocks')->insertGetId(['symbol' => 'OLDCO', 'company_name' => 'Old Company', 'series' => 'EQ', 'is_active' => true]);
        $this->recentDate = Carbon::now()->subWeekdays(2)->toDateString();
        $this->oldDate = Carbon::now()->subDays(120)->startOfWeek()->toDateString();

        $day = Carbon::parse($this->recentDate)->subWeekdays(59);
        $bars = [];
        for ($index = 0; $index < 60; $index++) {
            $close = 100.0 + $index;
            $bars[] = ['stock_id' => $acme, 'bar_date' => $day->toDateString(), 'open' => $close, 'close' => $close, 'high' => $close + 1, 'low' => $close - 1, 'volume' => $index === 59 ? 300000 : 100000, 'source' => 'test'];
            $day = $day->addWeekday();
        }
        DB::table('ohlcv_bars')->insert($bars);
        DB::table('daily_52w_highs')->insert([
            ['stock_id' => $acme, 'trade_date' => $this->recentDate, 'ltp' => 159, 'p_change' => 1, 'consecutive_days' => 2, 'total_appearances_30d' => 2, 'is_new' => false],
            ['stock_id' => $oldco, 'trade_date' => $this->oldDate, 'ltp' => 50, 'p_change' => 1, 'consecutive_days' => 1, 'total_appearances_30d' => 1, 'is_new' => true],
        ]);
    }

    public function test_without_registration_users_get_a_factual_screener_and_education_examples(): void
    {
        $user = User::factory()->subscribed('ELITE')->create();

        $this->actingAs($user)->get(route('trading-engine.candidates', ['grade' => 'A', 'max_risk' => 4]))
            ->assertOk()
            ->assertSeeText('Factual screener')
            ->assertSeeText('Breakout Screener')
            ->assertSee('ACME')
            ->assertDontSeeText('Trade plan (₹)')
            ->assertDontSeeText('Starts at 40')
            ->assertDontSeeText('ATR below entry')
            ->assertSee('label="Education examples (3+ months old)"', false);

        // Data more than three months old may show the rule-based plan, labelled as an education example.
        $this->actingAs($user)->get(route('trading-engine.candidates', ['date' => $this->oldDate]))
            ->assertOk()
            ->assertSeeText('Education example.')
            ->assertSeeText('Flat 5% (too little price history)');

        // The risk calculator offers no ready-made stops either.
        $this->actingAs($user)->get(route('risk-calculator.index'))
            ->assertViewHas('topCandidates', fn ($candidates): bool => $candidates->isEmpty());
    }

    public function test_the_admin_sees_plans_marked_as_an_internal_view(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('trading-engine.candidates'))
            ->assertOk()
            ->assertSeeText('Internal view.')
            ->assertSeeText('Trade plan (₹)')
            ->assertSeeText('Starts at 40');
        $this->assertSame(0, DB::table('recommendation_logs')->count(), 'Nothing is logged outside registered mode.');
    }

    public function test_registered_mode_needs_a_registration_number(): void
    {
        config(['compliance.mode' => 'registered', 'compliance.research_analyst.registration_number' => null]);

        $this->assertFalse(app(Compliance::class)->isRegistered());
        $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->get(route('trading-engine.candidates'))
            ->assertOk()
            ->assertSeeText('Factual screener');
    }

    public function test_registered_mode_onboards_clients_then_shows_plans_with_disclosures_and_logs_them(): void
    {
        $this->registered();
        app(Compliance::class)->setHeldSymbols(['acme']);
        $client = User::factory()->subscribed('ELITE')->create();

        $this->actingAs($client)->get(route('trading-engine.candidates'))
            ->assertRedirect(route('client-onboarding.show', ['return' => '/trading-engine/candidates']));

        $this->actingAs($client)->post(route('client-onboarding.store'), ['full_name' => 'Asha Rao', 'pan' => 'BAD', 'date_of_birth' => '1990-01-01'])
            ->assertSessionHasErrors(['pan', 'accept_terms', 'acknowledge_ai']);

        $this->actingAs($client)->post(route('client-onboarding.store'), [
            'full_name' => 'Asha Rao', 'pan' => 'abcde1234f', 'date_of_birth' => '1990-01-01',
            'accept_terms' => '1', 'acknowledge_ai' => '1', 'return' => '/trading-engine/candidates',
        ])->assertRedirect('/trading-engine/candidates');

        $agreement = DB::table('client_agreements')->first();
        $this->assertNotSame('ABCDE1234F', $agreement->pan, 'The PAN is stored encrypted.');
        $this->assertSame('ABCDE1234F', Crypt::decryptString($agreement->pan));

        $this->actingAs($client)->get(route('trading-engine.candidates'))
            ->assertOk()
            ->assertSeeText('Trade plan (₹)')
            ->assertSeeText('SEBI Registered Research Analyst · Reg. No. INH000099999')
            ->assertSeeText('Research Analyst holds a position')
            ->assertSeeText('in no way guarantee performance');

        $log = DB::table('recommendation_logs')->first();
        $this->assertSame('trade_plan', $log->kind);
        $this->assertSame($this->recentDate, $log->reference);
        $this->assertSame('INH000099999', $log->ra_registration_number);
        $this->assertSame(64, strlen($log->content_hash));

        $this->actingAs(User::factory()->create(['role' => 'admin']))->get(route('admin.compliance.index'))
            ->assertOk()
            ->assertSeeText('Registered Research Analyst')
            ->assertSeeText('Trade plan');
    }

    public function test_research_reports_hide_opinions_from_users_unless_registered(): void
    {
        $payload = [
            'compliance_version' => ResearchReports::COMPLIANCE_VERSION,
            'cover' => ['rating' => 'Buy', 'target' => 500, 'upside_pct' => 20],
            'sections' => [['number' => 15, 'title' => 'Valuation', 'blocks' => [
                ['type' => 'paragraph', 'text' => 'P/E of 25.'],
                ['type' => 'callout', 'opinion' => true, 'title' => 'Valuation view: UNDERVALUED', 'text' => ''],
                ['type' => 'metrics', 'admin' => true, 'items' => [['Probability-weighted value (admin only)', '₹500']]],
            ]]],
        ];
        $reports = app(ResearchReports::class);
        $client = User::factory()->subscribed('PRO')->create();

        $analytics = $reports->visibleTo($payload, $client);
        $this->assertSame(['P/E of 25.'], array_column($analytics['sections'][0]['blocks'], 'text'));
        $this->assertNull($analytics['cover']['rating']);

        // Reports saved before opinions were flagged lose all AI judgement for users.
        $legacy = $reports->visibleTo(['sections' => [['number' => 20, 'title' => 'Verdict', 'blocks' => [['type' => 'paragraph', 'ai' => true, 'text' => 'Looks cheap.'], ['type' => 'callout', 'title' => 'Technical verdict: Bullish', 'text' => '']]]], 'cover' => []], $client);
        $this->assertSame(['Technical trend: Uptrend'], array_column($legacy['sections'][0]['blocks'], 'title'));

        $this->registered();
        DB::table('client_agreements')->insert(['user_id' => $client->id, 'full_name' => 'Client', 'pan' => Crypt::encryptString('ABCDE1234F'), 'date_of_birth' => '1990-01-01', 'terms_version' => config('compliance.client_terms_version'), 'ai_use_acknowledged' => true, 'accepted_at' => now()]);
        $registered = $reports->visibleTo($payload, $client);
        $this->assertCount(3, $registered['sections'][0]['blocks']);
        $this->assertSame('Probability-weighted value', $registered['sections'][0]['blocks'][2]['items'][0][0]);
        $this->assertSame('Buy', $registered['cover']['rating']);
    }

    public function test_admin_declares_holdings_and_exports_the_log(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->put(route('admin.compliance.holdings'), ['symbols' => "reliance, tcs\nACME"])->assertRedirect();
        $this->assertSame(['RELIANCE', 'TCS', 'ACME'], app(Compliance::class)->heldSymbols());

        $csv = $this->actingAs($admin)->get(route('admin.compliance.export'))->assertOk()->streamedContent();
        $this->assertStringStartsWith('id,published_at,kind,symbol,reference,ra_registration_number,content_hash,payload', $csv);

        $this->actingAs(User::factory()->subscribed('ELITE')->create())->get(route('admin.compliance.index'))->assertRedirect(route('dashboard'));
    }

    private function registered(): void
    {
        config([
            'compliance.mode' => 'registered',
            'compliance.research_analyst.name' => 'Acme Research LLP',
            'compliance.research_analyst.registration_number' => 'INH000099999',
            'compliance.research_analyst.compliance_officer.name' => 'R. Mehta',
            'compliance.research_analyst.compliance_officer.email' => 'compliance@example.com',
        ]);
    }
}
