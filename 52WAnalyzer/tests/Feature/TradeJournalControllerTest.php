<?php

namespace Tests\Feature;

use App\Models\Daily52wHigh;
use App\Models\Stock;
use App\Models\TradeJournal;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class TradeJournalControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_open_journal_trade_shows_mark_to_market_from_latest_archive_quote(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $stock = Stock::create(['symbol' => 'JSONJOURNAL', 'company_name' => 'JSON Journal Ltd', 'series' => 'EQ']);
        Daily52wHigh::create([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 120,
            'p_change' => 2,
        ]);
        TradeJournal::create([
            'stock_id' => $stock->id,
            'entry_date' => '2026-11-20',
            'entry_price' => 100,
            'stop_loss' => 95,
            'quantity' => 5,
            'status' => 'OPEN',
        ]);

        $response = $this->actingAs($admin)->get(route('journal.index'));

        $response->assertOk()
            ->assertSee('JSONJOURNAL')
            ->assertSee('120.00')
            ->assertViewHas('trades', function ($trades): bool {
                $trade = $trades->getCollection()->first();

                return $trade->market_price === 120.0
                    && $trade->market_price_date === '2026-11-23'
                    && $trade->unrealized_pnl === 100.0;
            });
    }

    public function test_trade_journal_can_filter_by_market_category(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $etf = Stock::create([
            'symbol' => 'BANKETF',
            'company_name' => 'Mirae Asset Nifty Bank ETF',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $ordinaryStock = Stock::create([
            'symbol' => 'JETFREIGHT',
            'company_name' => 'Jet Freight Logistics',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);

        foreach ([$etf, $ordinaryStock] as $stock) {
            TradeJournal::create([
                'stock_id' => $stock->id,
                'entry_date' => '2026-11-20',
                'entry_price' => 100,
                'stop_loss' => 95,
                'quantity' => 1,
                'status' => 'OPEN',
            ]);
        }

        $response = $this->actingAs($admin)->get(route('journal.index', [
            'market_category' => 'ETF',
        ]));

        $response->assertOk()
            ->assertSee('BANKETF')
            ->assertDontSee('JETFREIGHT')
            ->assertViewHas('trades', fn ($trades): bool => $trades->total() === 1);
    }
}
