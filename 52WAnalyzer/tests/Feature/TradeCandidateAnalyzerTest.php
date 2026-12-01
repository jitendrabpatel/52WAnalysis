<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ArchiveMarketDataService;
use App\Services\TradeCandidateAnalyzer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TradeCandidateAnalyzerTest extends TestCase
{
    use RefreshDatabase;

    private string $signalDate;

    /** @var list<string> */
    private array $laterDates = [];

    protected function setUp(): void
    {
        parent::setUp();

        // ACME climbs one rupee a session for 59 sessions (close 100..158, high/low ±1), then breaks
        // out to a new high at 160 on four times its usual volume, closing near the day's high.
        $acme = DB::table('stocks')->insertGetId(['symbol' => 'ACME', 'company_name' => 'Acme Limited', 'series' => 'EQ', 'is_active' => true]);
        $thin = DB::table('stocks')->insertGetId(['symbol' => 'THINCO', 'company_name' => 'Thin Company', 'series' => 'EQ', 'is_active' => true]);
        $day = Carbon::parse('2026-08-03');
        $bars = [];
        for ($index = 0; $index < 60; $index++) {
            $close = $index === 59 ? 160.0 : 100.0 + $index;
            $bars[] = ['stock_id' => $acme, 'bar_date' => $day->toDateString(), 'open' => $close, 'close' => $close,
                'high' => $index === 59 ? 160.5 : $close + 1, 'low' => $index === 59 ? 157.0 : $close - 1,
                'volume' => $index === 59 ? 400000 : 100000, 'source' => 'test'];
            $this->signalDate = $day->toDateString();
            $day = $day->addWeekday();
        }
        // Afterwards it reaches 1R on the first session and 2R on the second.
        foreach ([[165.0, 159.0], [169.0, 163.0]] as [$high, $low]) {
            $bars[] = ['stock_id' => $acme, 'bar_date' => $day->toDateString(), 'open' => $low, 'close' => $high - 1, 'high' => $high, 'low' => $low, 'volume' => 150000, 'source' => 'test'];
            $this->laterDates[] = $day->toDateString();
            $day = $day->addWeekday();
        }
        DB::table('ohlcv_bars')->insert($bars);

        DB::table('daily_52w_highs')->insert([
            ['stock_id' => $acme, 'trade_date' => $this->signalDate, 'ltp' => 160, 'p_change' => 2, 'consecutive_days' => 3, 'total_appearances_30d' => 3, 'is_new' => false],
            ['stock_id' => $thin, 'trade_date' => $this->signalDate, 'ltp' => 50, 'p_change' => 1, 'consecutive_days' => 1, 'total_appearances_30d' => 1, 'is_new' => true],
            // A later session, so the signal date above counts as a past one.
            ['stock_id' => $thin, 'trade_date' => $this->laterDates[1], 'ltp' => 52, 'p_change' => 1, 'consecutive_days' => 1, 'total_appearances_30d' => 2, 'is_new' => false],
        ]);
    }

    public function test_the_plan_uses_a_technical_stop_and_explains_its_score(): void
    {
        $marketData = app(ArchiveMarketDataService::class);
        $candidates = app(TradeCandidateAnalyzer::class)->analyse($marketData->candidatesFor($this->signalDate)->values(), $this->signalDate)->keyBy(fn (object $c): string => $c->stock->symbol);
        $acme = $candidates['ACME'];

        // ATR = (13 sessions × 2 + 3.5 on the breakout day) / 14 = 2.107; two ATRs (155.79) is closer than the swing low (147.26).
        $this->assertSame('2 × ATR below entry', $acme->stop_method);
        $this->assertEqualsWithDelta(155.79, $acme->stop_loss, 0.01);
        $this->assertEqualsWithDelta(2.63, $acme->risk_pct, 0.01);
        $this->assertEqualsWithDelta(168.43, $acme->target_2r, 0.01);
        $this->assertNull($acme->rr_ratio, 'A stock at its highs has no prior high above it.');
        $this->assertSame(4.0, $acme->volume_ratio);

        $this->assertSame('A', $acme->grade);
        $this->assertSame(100, $acme->score);
        $reasons = array_column($acme->reasons, 'text');
        $this->assertContains('Uptrend: price above a rising 20-day over 50-day average', $reasons);
        $this->assertContains('Volume 4.0× the 20-day average', $reasons);
        $this->assertContains('Closed near the day’s high', $reasons);

        // It reached 2R two sessions later.
        $this->assertSame(['status' => 'target', 'label' => '2R target hit', 'return_pct' => 5.3, 'sessions' => 2], $acme->outcome);

        // Without price history the plan falls back to a flat 5% stop and says so.
        $thin = $candidates['THINCO'];
        $this->assertSame('Flat 5% (too little price history)', $thin->stop_method);
        $this->assertContains('Little history', $thin->flags);
        $this->assertSame('C', $thin->grade);
    }

    public function test_past_sessions_show_outcomes_and_filters_narrow_the_list(): void
    {
        // Trade plans are recommendations: the admin sees them in analytics mode (see ComplianceTest for users).
        $user = User::factory()->create(['role' => 'admin']);

        $this->actingAs($user)->get(route('trading-engine.candidates', ['date' => $this->signalDate]))
            ->assertOk()
            ->assertSeeText('Past session: outcomes shown')
            ->assertSeeText('2R target hit')
            ->assertSeeText('2 × ATR below entry')
            ->assertSee('THINCO');

        $this->actingAs($user)->get(route('trading-engine.candidates', ['date' => $this->signalDate, 'grade' => 'A']))
            ->assertOk()
            ->assertSee('ACME')
            ->assertDontSee('THINCO');

        $this->actingAs($user)->get(route('trading-engine.candidates', ['date' => $this->signalDate, 'max_risk' => 2]))
            ->assertOk()
            ->assertDontSee('ACME');

        // The latest session has no outcomes yet.
        $this->actingAs($user)->get(route('trading-engine.candidates'))
            ->assertOk()
            ->assertSeeText('Latest session')
            ->assertDontSeeText('Since the signal');
    }
}
