<?php

namespace Tests\Feature;

use App\Models\Portfolio;
use App\Models\PortfolioTransaction;
use App\Models\Stock;
use App\Models\User;
use App\Services\Insights\DailyPortfolioScan;
use App\Services\Insights\TrackedStocks;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TrackedStocksTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    private function userOn(?string $tier): User
    {
        return $tier === null ? User::factory()->create() : User::factory()->subscribed($tier)->create();
    }

    /**
     * Gives the user $count stocks; stock number N is bought for N * 100 rupees, so higher numbers are the largest positions.
     *
     * @return list<Stock>
     */
    private function holdings(User $user, int $count): array
    {
        $portfolio = Portfolio::query()->firstOrCreate(['user_id' => $user->id, 'name' => 'Main'], ['portfolio_type' => 'EQUITY', 'currency' => 'INR']);
        $stocks = [];
        foreach (range(1, $count) as $number) {
            $stock = Stock::create(['symbol' => "STK{$user->id}X{$number}", 'company_name' => "Stock {$number} Limited", 'series' => 'EQ', 'asset_class' => 'EQUITY']);
            PortfolioTransaction::create([
                'portfolio_id' => $portfolio->id, 'stock_id' => $stock->id, 'asset_type' => 'EQUITY', 'transaction_type' => 'BUY', 'instrument_key' => 'STOCK:'.$stock->id,
                'instrument_name' => $stock->company_name, 'symbol' => $stock->symbol, 'transaction_date' => now()->subMonth()->toDateString(), 'quantity' => 1, 'unit_price' => $number * 100, 'amount' => $number * 100,
            ]);
            $stocks[] = $stock;
        }

        return $stocks;
    }

    public function test_each_plan_step_adds_twenty_tracked_stocks(): void
    {
        $tracking = app(TrackedStocks::class);

        $this->assertSame(20, $tracking->limitFor($this->userOn(null)));
        $this->assertSame(40, $tracking->limitFor($this->userOn('STARTER')));
        $this->assertSame(60, $tracking->limitFor($this->userOn('PRO')));
        $this->assertSame(80, $tracking->limitFor($this->userOn('ELITE')));
        $this->assertSame('STARTER', $tracking->upgradeTierFor($this->userOn(null)));
        $this->assertSame('PRO', $tracking->upgradeTierFor($this->userOn('STARTER')));
        $this->assertNull($tracking->upgradeTierFor($this->userOn('ELITE')));
    }

    public function test_by_default_the_twenty_largest_holdings_are_tracked(): void
    {
        $user = $this->userOn(null);
        $stocks = $this->holdings($user, 25);

        $tracked = app(TrackedStocks::class)->trackedFor($user);

        $this->assertCount(20, $tracked);
        $this->assertTrue($tracked->contains('id', $stocks[24]->id), 'The largest position is tracked.');
        $this->assertFalse($tracked->contains('id', $stocks[0]->id), 'The smallest position falls outside the limit.');
    }

    public function test_a_higher_plan_tracks_more_of_the_same_holdings(): void
    {
        $user = $this->userOn('STARTER');
        $this->holdings($user, 45);

        $this->assertCount(40, app(TrackedStocks::class)->trackedFor($user));
    }

    public function test_the_daily_scan_only_covers_tracked_stocks(): void
    {
        $user = $this->userOn(null);
        $this->holdings($user, 25);

        $this->assertCount(20, app(DailyPortfolioScan::class)->stocksFor($user));
    }

    public function test_users_can_swap_which_stocks_are_tracked_but_never_pass_their_limit(): void
    {
        $user = $this->userOn(null);
        $stocks = $this->holdings($user, 21);
        $tracking = app(TrackedStocks::class);
        $smallest = $stocks[0];

        $this->actingAs($user)->post(route('insights.stock.track', $smallest->symbol))
            ->assertRedirect()
            ->assertSessionHas('warning', fn (string $message): bool => str_contains($message, 'keeps 20 stocks') && str_contains($message, 'upgrade to STARTER'));
        $this->assertFalse($tracking->isTracked($user, $smallest));

        $this->actingAs($user)->post(route('insights.stock.track', $stocks[20]->symbol))->assertSessionHas('success');
        $this->assertFalse($tracking->isTracked($user, $stocks[20]));
        $this->assertCount(19, $tracking->trackedFor($user));

        $this->actingAs($user)->post(route('insights.stock.track', $smallest->symbol))->assertSessionHas('success');
        $this->assertTrue($tracking->isTracked($user, $smallest));
        $this->assertCount(20, $tracking->trackedFor($user));
    }

    public function test_only_held_stocks_can_be_tracked(): void
    {
        $user = $this->userOn(null);
        $this->holdings($user, 2);
        $stranger = Stock::create(['symbol' => 'NOTHELD', 'company_name' => 'Not Held Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);

        $this->actingAs($user)->post(route('insights.stock.track', $stranger->symbol))->assertSessionHas('warning');
        $this->assertFalse(app(TrackedStocks::class)->isTracked($user, $stranger));
    }

    public function test_live_scans_are_refused_for_stocks_outside_the_tracked_set_but_open_to_admins(): void
    {
        $user = $this->userOn(null);
        $stocks = $this->holdings($user, 21);
        Http::fake();

        $this->actingAs($user)->postJson(route('insights.stock.scan', $stocks[0]->symbol))
            ->assertForbidden()
            ->assertJsonPath('state', 'locked');
        $this->actingAs($user)->post(route('insights.stock.refresh', $stocks[0]->symbol))->assertSessionHas('warning');
        Http::assertNothingSent();

        $this->actingAs($user)->get(route('insights.stock', $stocks[0]->symbol))
            ->assertOk()
            ->assertSee('Showing the latest stored readings')
            ->assertSee('upgrade to STARTER');

        $this->assertTrue(app(TrackedStocks::class)->mayScan(User::factory()->create(['role' => 'admin']), $stocks[0]));
    }

    public function test_the_portfolio_page_shows_the_allowance_and_an_upgrade_prompt(): void
    {
        $user = $this->userOn(null);
        $this->holdings($user, 22);

        $this->actingAs($user)->get(route('portfolio.index'))
            ->assertOk()
            ->assertSee('20 of 20')
            ->assertSee('You hold 22 stocks')
            ->assertSee('Upgrade to Starter')
            ->assertSee('+ Track');
    }
}
