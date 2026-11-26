<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DailyAnalysisService;
use App\Services\NseScraperService;
use App\Services\SystemSyncService;
use App\Services\TradingCalendarService;
use App\Services\VolumeGainersService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class ApiControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_elite_intraday_update_runs_a_cumulative_capture_for_today(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23 10:00:00', 'Asia/Kolkata'));
        config(['cache.default' => 'array']);
        $admin = User::factory()->create(['role' => 'admin']);
        $calendar = Mockery::mock(TradingCalendarService::class);
        $calendar->shouldReceive('isTradingDay')->once()->with('2026-11-23')->andReturn(true);
        $analysis = Mockery::mock(DailyAnalysisService::class);
        $analysis->shouldReceive('runDailyAnalysis')
            ->once()
            ->with('2026-11-23', ['cumulative' => true, 'intraday_only' => true])
            ->andReturn([
                'trade_date' => '2026-11-23',
                '52wh_count' => 2,
                'current_52wh_count' => 2,
                'vg_count' => 3,
                'current_vg_count' => 3,
                'status' => 'COMPLETE',
            ]);
        $this->instance(DailyAnalysisService::class, $analysis);
        $this->instance(TradingCalendarService::class, $calendar);
        $this->instance(NseScraperService::class, Mockery::mock(NseScraperService::class));
        $this->instance(VolumeGainersService::class, Mockery::mock(VolumeGainersService::class));
        $this->instance(SystemSyncService::class, Mockery::mock(SystemSyncService::class));

        $response = $this->actingAs($admin)->postJson(route('api.archives.intraday-update'));

        $response->assertOk()
            ->assertJsonFragment([
                'success' => true,
                'message' => "Captured 2 52-week highs and 3 volume gainers. Today's cumulative archive now contains 2 52-week highs and 3 volume gainers.",
            ])
            ->assertJsonPath('data.52wh_count', 2)
            ->assertJsonPath('data.vg_count', 3);
    }

    public function test_non_elite_user_is_redirected_before_intraday_capture(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        $response = $this->actingAs($user)->postJson(route('api.archives.intraday-update'));

        $response->assertRedirect(route('pricing.index', ['required_tier' => 'ELITE']));
    }

    public function test_intraday_update_returns_conflict_while_global_sync_is_running(): void
    {
        config(['cache.default' => 'array']);
        $admin = User::factory()->create(['role' => 'admin']);
        $calendar = Mockery::mock(TradingCalendarService::class);
        $calendar->shouldReceive('isTradingDay')->once()->andReturn(true);
        $analysis = Mockery::mock(DailyAnalysisService::class);
        $analysis->shouldNotReceive('runDailyAnalysis');
        $this->instance(DailyAnalysisService::class, $analysis);
        $this->instance(TradingCalendarService::class, $calendar);
        $this->instance(NseScraperService::class, Mockery::mock(NseScraperService::class));
        $this->instance(VolumeGainersService::class, Mockery::mock(VolumeGainersService::class));
        $this->instance(SystemSyncService::class, Mockery::mock(SystemSyncService::class));
        $lock = Cache::lock(SystemSyncService::GLOBAL_SYNC_LOCK_KEY, 180);
        $lock->get();

        try {
            $response = $this->actingAs($admin)->postJson(route('api.archives.intraday-update'));

            $response->assertStatus(409)
                ->assertJsonFragment([
                    'success' => false,
                    'message' => 'An intraday snapshot is already running. Please wait and try again.',
                ]);
        } finally {
            $lock->release();
        }
    }

    public function test_intraday_update_returns_unprocessable_when_the_market_is_closed(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23 10:00:00', 'Asia/Kolkata'));
        config(['cache.default' => 'array']);
        $admin = User::factory()->create(['role' => 'admin']);
        $calendar = Mockery::mock(TradingCalendarService::class);
        $calendar->shouldReceive('isTradingDay')->once()->andReturn(false);
        $analysis = Mockery::mock(DailyAnalysisService::class);
        $analysis->shouldNotReceive('runDailyAnalysis');
        $this->instance(DailyAnalysisService::class, $analysis);
        $this->instance(TradingCalendarService::class, $calendar);
        $this->instance(NseScraperService::class, Mockery::mock(NseScraperService::class));
        $this->instance(VolumeGainersService::class, Mockery::mock(VolumeGainersService::class));
        $this->instance(SystemSyncService::class, Mockery::mock(SystemSyncService::class));

        $response = $this->actingAs($admin)->postJson(route('api.archives.intraday-update'));

        $response->assertUnprocessable()
            ->assertJsonFragment([
                'success' => false,
                'message' => 'NSE is closed on 2026-11-23; no intraday snapshot was captured.',
            ]);
    }

    public function test_intraday_update_reports_partial_feed_results_even_when_older_data_exists(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23 10:00:00', 'Asia/Kolkata'));
        config(['cache.default' => 'array']);
        $admin = User::factory()->create(['role' => 'admin']);
        $calendar = Mockery::mock(TradingCalendarService::class);
        $calendar->shouldReceive('isTradingDay')->once()->andReturn(true);
        $analysis = Mockery::mock(DailyAnalysisService::class);
        $analysis->shouldReceive('runDailyAnalysis')->once()->andReturn([
            'trade_date' => '2026-11-23',
            '52wh_count' => 10,
            'current_52wh_count' => 1,
            'vg_count' => 20,
            'current_vg_count' => 0,
            'status' => 'COMPLETE',
        ]);
        $this->instance(DailyAnalysisService::class, $analysis);
        $this->instance(TradingCalendarService::class, $calendar);
        $this->instance(NseScraperService::class, Mockery::mock(NseScraperService::class));
        $this->instance(VolumeGainersService::class, Mockery::mock(VolumeGainersService::class));
        $this->instance(SystemSyncService::class, Mockery::mock(SystemSyncService::class));

        $response = $this->actingAs($admin)->postJson(route('api.archives.intraday-update'));

        $response->assertUnprocessable()
            ->assertJsonFragment([
                'success' => false,
                'message' => "Captured 1 52-week highs and 0 volume gainers. Today's cumulative archive now contains 10 52-week highs and 20 volume gainers. One or both current NSE feeds returned no rows; previous data was retained.",
            ]);
    }
}
