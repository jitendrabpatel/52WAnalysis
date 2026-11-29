<?php

namespace Tests\Feature;

use App\Models\DailyVolumeGainer;
use App\Models\Stock;
use App\Models\User;
use App\Services\VolumeGainersService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VolumeGainerUnitsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_live_feeds_lakh_volume_is_stored_as_shares_with_matching_turnover(): void
    {
        app(VolumeGainersService::class)->ingestLiveSnapshot([[
            'symbol' => 'AMAGI', 'companyName' => 'Amagi Media Labs Limited', 'series' => 'EQ',
            'volume' => 49.42, 'week1AvgVolume' => 263263, 'week1volChange' => 18.77,
            'week2AvgVolume' => 239450, 'week2volChange' => 20.63, 'ltp' => 581.45, 'pChange' => 1.2, 'turnover' => 11.80,
        ]], '2026-11-26');

        $gainer = DailyVolumeGainer::sole();
        // 2,63,263 average x 18.77 = 49,41,447 shares; turnover = shares x price in ₹ lakh.
        $this->assertSame(4941447, (int) $gainer->volume);
        $this->assertEqualsWithDelta(28732.04, (float) $gainer->turnover_lakhs, 0.01);
    }

    public function test_end_of_day_figures_replace_the_live_feed_and_drop_stocks_below_their_average(): void
    {
        $surged = $this->stockWithVolumes('SURGE', [...array_fill(0, 10, 100000), 500000]);
        $faded = $this->stockWithVolumes('FADED', [...array_fill(0, 10, 100000), 50000]);
        foreach ([[$surged, 4900000, 49.0], [$faded, 4941447, 18.77]] as [$stock, $liveVolume, $liveSpurt]) {
            DB::table('daily_volume_gainers')->insert(['stock_id' => $stock->id, 'trade_date' => '2026-11-26', 'volume' => $liveVolume, 'week1_avg_volume' => 100000, 'week1_change' => $liveSpurt, 'ltp' => 100, 'turnover_lakhs' => 1, 'sessions_seen' => 1, 'confidence' => '★']);
        }

        $result = app(VolumeGainersService::class)->reconcileWithEndOfDay('2026-11-26');

        $this->assertSame(['updated' => 1, 'removed' => 1], $result);
        $row = DailyVolumeGainer::sole();
        $this->assertSame([$surged->id, 500000, 5.0, 500.0], [$row->stock_id, (int) $row->volume, (float) $row->week1_change, (float) $row->turnover_lakhs]);
    }

    public function test_the_page_shows_volume_in_lakhs_of_shares(): void
    {
        $stock = Stock::create(['symbol' => 'ACE', 'company_name' => 'Action Construction Equipment Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
        // Plain dates, as the importers store them.
        DB::table('daily_volume_gainers')->insert(['stock_id' => $stock->id, 'trade_date' => '2026-11-26', 'volume' => 3274944, 'week1_avg_volume' => 200683, 'week1_change' => 16.32, 'ltp' => 1295, 'turnover_lakhs' => 42410.52, 'sessions_seen' => 1, 'confidence' => '★']);

        $this->actingAs(User::factory()->subscribed('PRO')->create())
            ->get(route('volume-gainers.index', ['date' => '2026-11-26', 'market_category' => 'ALL']))
            ->assertOk()
            ->assertSee('32.75 L')
            ->assertSee('3,274,944 shares traded');
    }

    /**
     * @param  array<int, int>  $volumes  oldest first; the last one is on 26 Nov 2026
     */
    private function stockWithVolumes(string $symbol, array $volumes): Stock
    {
        $stock = Stock::create(['symbol' => $symbol, 'company_name' => $symbol.' Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
        foreach ($volumes as $i => $volume) {
            DB::table('ohlcv_bars')->insert(['stock_id' => $stock->id, 'bar_date' => '2026-11-'.str_pad((string) (16 + $i), 2, '0', STR_PAD_LEFT), 'open' => 100, 'high' => 101, 'low' => 99, 'close' => 100, 'volume' => $volume, 'source' => 'T']);
        }

        return $stock;
    }
}
