<?php

namespace Tests\Feature;

use App\Models\Daily52wHigh;
use App\Models\DailyVolumeGainer;
use App\Models\OhlcvBar;
use App\Models\SimulationRun;
use App\Models\Stock;
use App\Models\User;
use App\Services\FeatureAccess;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SimulationLabTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Migrations seed these modules on hold; these tests exercise them while live.
        app(FeatureAccess::class)->reset('simulation_lab');
    }

    private function stock(string $symbol): Stock
    {
        return Stock::create(['symbol' => $symbol, 'company_name' => $symbol.' Ltd', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
    }

    /**
     * @param  array<string, float>  $prices  date => close (also used as high and low)
     * @param  array<string, int>  $volumes  date => volume
     */
    private function bars(Stock $stock, array $prices, array $volumes = []): void
    {
        foreach ($prices as $date => $price) {
            OhlcvBar::create([
                'stock_id' => $stock->id, 'bar_date' => $date,
                'open' => $price, 'high' => $price, 'low' => $price, 'close' => $price,
                'volume' => $volumes[$date] ?? 1000, 'source' => 'TEST',
            ]);
        }
    }

    private function signal(Stock $stock, string $date, float $price = 100, string $table = '52wh'): void
    {
        $model = $table === 'vg' ? DailyVolumeGainer::class : Daily52wHigh::class;
        $model::create(['stock_id' => $stock->id, 'trade_date' => $date, 'ltp' => $price, 'p_change' => 2]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'universe' => '52WH',
            'from_date' => '2026-11-10',
            'to_date' => '2026-11-18',
            'capital' => 10000,
            'hold_sessions' => 1,
        ], $overrides);
    }

    /**
     * One stock that signals on 11-17 and falls 10% the next day.
     */
    private function seedFallingStock(): Stock
    {
        $stock = $this->stock('FALLER');
        $this->signal($stock, '2026-11-17');
        $this->bars($stock, ['2026-11-16' => 99, '2026-11-17' => 100, '2026-11-18' => 90]);

        return $stock;
    }

    public function test_guests_and_unsubscribed_users_cannot_open_the_lab(): void
    {
        $this->get(route('simulation-lab.index'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create())
            ->get(route('simulation-lab.index'))
            ->assertRedirect(route('pricing.index', ['required_tier' => 'STARTER']));
    }

    public function test_opening_the_lab_issues_the_monthly_allowance_once(): void
    {
        $user = User::factory()->subscribed()->create();

        $this->actingAs($user)->get(route('simulation-lab.index'))->assertOk()->assertSee('Simulation Lab');
        $this->actingAs($user)->get(route('simulation-lab.index'))->assertOk();

        $this->assertSame(10, $user->fresh()->credit_balance);
    }

    public function test_quote_is_free_and_reports_cost_and_signal_count(): void
    {
        $this->seedFallingStock();
        $user = User::factory()->subscribed()->create(['credit_balance' => 5]);

        $response = $this->actingAs($user)->postJson(route('simulation-lab.quote'), $this->payload());

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.cost', 2)
            ->assertJsonPath('data.signal_count', 1)
            ->assertJsonPath('data.affordable', true);
        $this->assertSame(5, $user->fresh()->credit_balance);
    }

    public function test_running_charges_once_applies_the_stop_loss_and_reopening_is_free(): void
    {
        $this->seedFallingStock();
        $user = User::factory()->subscribed()->create(['credit_balance' => 10]);

        $response = $this->actingAs($user)->post(route('simulation-lab.run'), $this->payload(['stop_loss_pct' => 5]));

        $run = SimulationRun::query()->firstOrFail();
        $response->assertRedirect(route('simulation-lab.show', $run));
        $this->assertSame(8, $user->fresh()->credit_balance);
        $this->assertSame(2, $run->credits_spent);
        $this->assertSame(1, $run->result['summary']['losses']);
        $this->assertEquals(-1000, $run->result['summary']['total_pnl']);
        $this->assertSame('Stop Loss', array_key_first($run->result['exit_reasons']));

        $this->actingAs($user)->post(route('simulation-lab.run'), $this->payload(['stop_loss_pct' => 5]))
            ->assertRedirect(route('simulation-lab.show', $run));

        $this->assertSame(8, $user->fresh()->credit_balance);
        $this->assertSame(1, SimulationRun::query()->count());
        $this->assertSame(1, $user->creditTransactions()->where('type', 'spend')->count());
    }

    public function test_run_without_enough_credits_is_blocked_and_nothing_is_stored(): void
    {
        $this->seedFallingStock();
        $user = User::factory()->subscribed()->create(['credit_balance' => 1]);

        $this->actingAs($user)->post(route('simulation-lab.run'), $this->payload())
            ->assertRedirect(route('credits.index'))
            ->assertSessionHas('error');

        $this->assertSame(1, $user->fresh()->credit_balance);
        $this->assertSame(0, SimulationRun::query()->count());
    }

    public function test_runs_that_match_no_signals_are_not_charged(): void
    {
        $this->seedFallingStock();
        $user = User::factory()->subscribed()->create(['credit_balance' => 10]);

        $this->actingAs($user)->post(route('simulation-lab.run'), $this->payload(['universe' => 'VG']))
            ->assertSessionHas('warning');

        $this->assertSame(10, $user->fresh()->credit_balance);
        $this->assertSame(0, SimulationRun::query()->count());
    }

    public function test_admin_runs_are_free(): void
    {
        $this->seedFallingStock();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post(route('simulation-lab.run'), $this->payload())->assertRedirect();

        $this->assertSame(0, SimulationRun::query()->firstOrFail()->credits_spent);
    }

    public function test_volume_filter_keeps_only_signals_with_a_volume_surge(): void
    {
        $dates = ['2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13', '2026-11-16', '2026-11-17', '2026-11-18'];
        $surge = $this->stock('SURGE');
        $quiet = $this->stock('QUIET');
        foreach ([$surge, $quiet] as $stock) {
            $this->signal($stock, '2026-11-17');
            $this->bars($stock, array_fill_keys($dates, 100.0));
        }
        OhlcvBar::query()->where('stock_id', $surge->id)->whereDate('bar_date', '2026-11-17')->update(['volume' => 5000]);
        $user = User::factory()->subscribed()->create(['credit_balance' => 10]);

        $response = $this->actingAs($user)->postJson(route('simulation-lab.quote'), $this->payload([
            'min_volume_ratio' => 2, 'volume_avg_sessions' => 5,
        ]));

        $response->assertJsonPath('data.signal_count', 1)
            ->assertJsonPath('data.filtered.volume', 1)
            ->assertJsonPath('data.cost', 3);
    }

    public function test_reemergence_filter_requires_a_prior_appearance_after_a_long_gap(): void
    {
        $returning = $this->stock('RETURNING');
        $streaking = $this->stock('STREAKING');
        $fresh = $this->stock('FRESH');
        $this->signal($returning, '2026-11-10');
        $this->signal($returning, '2026-11-17');
        $this->signal($streaking, '2026-11-16');
        $this->signal($streaking, '2026-11-17');
        $this->signal($fresh, '2026-11-17');
        foreach ([$returning, $streaking, $fresh] as $stock) {
            $this->bars($stock, ['2026-11-10' => 100, '2026-11-16' => 100, '2026-11-17' => 100, '2026-11-18' => 100]);
        }
        $user = User::factory()->subscribed()->create(['credit_balance' => 10]);

        $response = $this->actingAs($user)->postJson(route('simulation-lab.quote'), $this->payload([
            'from_date' => '2026-11-17', 'reemergence_min_gap' => 5,
        ]));

        // Only RETURNING reappears after 5 quiet-or-more sessions.
        $response->assertJsonPath('data.signal_count', 1)->assertJsonPath('data.filtered.reemergence', 2);
    }

    public function test_optimizer_sweep_ranks_combinations_and_is_priced_by_combination(): void
    {
        $this->seedFallingStock();
        $user = User::factory()->subscribed()->create(['credit_balance' => 10]);

        $this->actingAs($user)->post(route('simulation-lab.run'), $this->payload([
            'sweep_hold' => '1, 2', 'sweep_stop_loss' => '5, 20',
        ]))->assertRedirect();

        $run = SimulationRun::query()->firstOrFail();
        $this->assertCount(4, $run->result['sweep']);
        $this->assertSame(4, $run->credits_spent); // base 2 + 4 combinations / 2
        $this->assertSame(6, $user->fresh()->credit_balance);
        $this->assertNotNull($run->result['best_combination']);
    }

    public function test_oversized_sweeps_are_rejected(): void
    {
        $this->seedFallingStock();
        $user = User::factory()->subscribed()->create(['credit_balance' => 10]);

        $this->actingAs($user)->postJson(route('simulation-lab.quote'), $this->payload([
            'sweep_hold' => '1,2,3,4', 'sweep_stop_loss' => '1,2,3,4', 'sweep_target' => '5,6',
        ]))->assertStatus(422)->assertJsonValidationErrors('sweep_hold');
    }

    public function test_runs_are_private_to_their_owner_and_exportable(): void
    {
        $this->seedFallingStock();
        $owner = User::factory()->subscribed()->create(['credit_balance' => 10]);
        $other = User::factory()->subscribed()->create();
        $this->actingAs($owner)->post(route('simulation-lab.run'), $this->payload());
        $run = SimulationRun::query()->firstOrFail();

        $this->actingAs($owner)->get(route('simulation-lab.show', $run))->assertOk()->assertSee('FALLER');
        $this->actingAs($owner)->get(route('simulation-lab.export', $run))->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->actingAs($other)->get(route('simulation-lab.show', $run))->assertNotFound();
    }

    public function test_credit_purchase_is_disabled_by_default_and_priced_server_side_when_sandboxed(): void
    {
        $user = User::factory()->subscribed()->create();

        $this->actingAs($user)->post(route('credits.purchase'), ['pack' => 'trader-100', 'amount' => 1])
            ->assertSessionHas('error');
        $this->assertSame(0, $user->fresh()->credit_balance);

        config(['credits.sandbox_payments' => true]);
        $this->actingAs($user)->post(route('credits.purchase'), ['pack' => 'trader-100', 'amount' => 1])
            ->assertRedirect(route('credits.index'));

        $this->assertSame(100, $user->fresh()->credit_balance);
        $this->assertDatabaseHas('payments', ['user_id' => $user->id, 'plan_tier' => 'CREDITS', 'amount' => 699]);
    }

    public function test_unknown_credit_packs_are_rejected(): void
    {
        config(['credits.sandbox_payments' => true]);
        $user = User::factory()->subscribed()->create();

        $this->actingAs($user)->post(route('credits.purchase'), ['pack' => 'free-million'])->assertSessionHas('error');

        $this->assertSame(0, $user->fresh()->credit_balance);
    }
}
