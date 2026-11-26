<?php

namespace Tests\Feature;

use App\Models\Daily52wHigh;
use App\Models\DailyVolumeGainer;
use App\Models\DataArchive;
use App\Models\Stock;
use App\Services\DailyAnalysisService;
use App\Services\DataArchiveService;
use App\Services\NseScraperService;
use App\Services\TradingCalendarService;
use App\Services\VolumeGainersService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;

class DailyAnalysisArchiveImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_archive_volume_series_is_saved_as_stock_classification(): void
    {
        $archiveService = Mockery::mock(DataArchiveService::class);
        $archiveService->shouldReceive('archiveDay')->once()->andReturn(new DataArchive);
        $this->app->instance(DataArchiveService::class, $archiveService);
        $rowsVg = [[
            'symbol' => 'ARCHIVEETF',
            'companyName' => 'Archive ETF',
            'series' => 'ETF',
            'volume' => 100,
            'week1Change' => 2.5,
        ]];

        $result = $this->app->make(DailyAnalysisService::class)->importArchiveSnapshot(
            '2026-11-23',
            [],
            json_encode(['data' => []], JSON_THROW_ON_ERROR),
            $rowsVg,
            json_encode(['data' => $rowsVg], JSON_THROW_ON_ERROR)
        );
        $stock = Stock::where('symbol', 'ARCHIVEETF')->firstOrFail();

        $this->assertSame(1, $result['vg_count']);
        $this->assertSame('ETF', $stock->series);
        $this->assertSame('ETF', $stock->asset_class);
        $this->assertSame('ETF', $stock->marketCategoryLabel());
    }

    public function test_live_volume_series_is_saved_as_stock_classification(): void
    {
        $count = (new VolumeGainersService)->ingestLiveSnapshot([[
            'symbol' => 'LIVESME',
            'companyName' => 'Live SME Ltd',
            'series' => 'ST',
            'volume' => 100,
        ]], '2026-11-23');
        $stock = Stock::where('symbol', 'LIVESME')->firstOrFail();

        $this->assertSame(1, $count);
        $this->assertSame('ST', $stock->series);
        $this->assertSame('EQUITY', $stock->asset_class);
        $this->assertSame('SME', $stock->marketCategoryLabel());
    }

    public function test_archive_import_replaces_snapshot_rows_without_incrementing_session_counts(): void
    {
        $archiveService = Mockery::mock(DataArchiveService::class);
        $archiveService->shouldReceive('archiveDay')
            ->twice()
            ->andReturn(new DataArchive);
        $this->app->instance(DataArchiveService::class, $archiveService);

        $service = $this->app->make(DailyAnalysisService::class);
        $rows52wh = [[
            'symbol' => 'ACME',
            'company' => 'Acme Limited',
            'ltp' => 12,
            'new52WHL' => 13,
            'prevClose' => '11',
            'change' => 1,
            'pChange' => 9.09,
            'series' => 'EQ',
        ]];
        $rowsVg = [[
            'symbol' => 'ACME',
            'companyName' => 'Acme Limited',
            'volume' => 100,
            'week1Change' => 2.5,
            'week2Change' => 1.25,
            'ltp' => 12,
            'turnoverLakhs' => 3.5,
            'confidence' => '★★',
        ]];
        $raw52wh = json_encode(['data' => $rows52wh], JSON_THROW_ON_ERROR);
        $rawVg = json_encode(['data' => $rowsVg], JSON_THROW_ON_ERROR);

        $firstImport = $service->importArchiveSnapshot('2026-11-23', $rows52wh, $raw52wh, $rowsVg, $rawVg);
        $secondImport = $service->importArchiveSnapshot('2026-11-23', $rows52wh, $raw52wh, $rowsVg, $rawVg);

        $this->assertSame(1, $firstImport['52wh_count']);
        $this->assertSame(1, $firstImport['vg_count']);
        $this->assertSame(1, $secondImport['52wh_count']);
        $this->assertSame(1, $secondImport['vg_count']);
        $this->assertDatabaseCount('daily_52w_highs', 1);
        $this->assertDatabaseCount('daily_volume_gainers', 1);
        $this->assertSame(2, DailyVolumeGainer::query()->value('sessions_seen'));
        $this->assertSame('2.50', DailyVolumeGainer::query()->value('week1_change'));
        $this->assertSame(1, Daily52wHigh::query()->value('consecutive_days'));
    }

    public function test_cumulative_intraday_captures_keep_earlier_symbols_and_update_repeated_symbols(): void
    {
        $first52whRows = [[
            'symbol' => 'ACME',
            'company' => 'Acme Limited',
            'ltp' => 12,
            'new52WHL' => 13,
            'prevClose' => 11,
            'pChange' => 9.09,
            'series' => 'EQ',
        ]];
        $second52whRows = [
            [
                'symbol' => 'ACME',
                'company' => 'Acme Limited',
                'ltp' => 14,
                'new52WHL' => 15,
                'prevClose' => 13,
                'pChange' => 7.69,
                'series' => 'EQ',
            ],
            [
                'symbol' => 'BETA',
                'company' => 'Beta Limited',
                'ltp' => 20,
                'new52WHL' => 21,
                'prevClose' => 19,
                'pChange' => 5.26,
                'series' => 'EQ',
            ],
        ];
        $firstVgRows = [['symbol' => 'ACME', 'company' => 'Acme Limited', 'volume' => 100, 'ltp' => 12]];
        $secondVgRows = [
            ['symbol' => 'ACME', 'company' => 'Acme Limited', 'volume' => 200, 'ltp' => 14],
            ['symbol' => 'BETA', 'company' => 'Beta Limited', 'volume' => 300, 'ltp' => 20],
        ];

        $scraper = Mockery::mock(NseScraperService::class);
        $scraper->shouldReceive('fetch52WeekHighs')->twice()->andReturn(
            ['data' => $first52whRows, 'raw' => json_encode(['data' => $first52whRows], JSON_THROW_ON_ERROR), 'error' => null],
            ['data' => $second52whRows, 'raw' => json_encode(['data' => $second52whRows], JSON_THROW_ON_ERROR), 'error' => null],
        );
        $scraper->shouldReceive('fetchLiveVolumeGainers')->twice()->andReturn(
            ['data' => $firstVgRows, 'raw' => json_encode(['data' => $firstVgRows], JSON_THROW_ON_ERROR), 'error' => null],
            ['data' => $secondVgRows, 'raw' => json_encode(['data' => $secondVgRows], JSON_THROW_ON_ERROR), 'error' => null],
        );

        $calendar = Mockery::mock(TradingCalendarService::class);
        $calendar->shouldReceive('isTradingDay')->twice()->with('2026-11-23')->andReturn(true);
        $archiveService = new class extends DataArchiveService
        {
            public array $contents = [];

            public array $totals = [];

            public function getRawContent(string $tradeDate, string $type): ?string
            {
                return $this->contents[$tradeDate][$type] ?? null;
            }

            public function archiveDay(
                string $tradeDate,
                ?string $raw52whJson = null,
                ?string $rawVgJson = null,
                ?string $rawBhavcopyCsv = null,
                int $total52wh = 0,
                int $totalVg = 0,
                string $status = 'COMPLETE',
                ?string $notes = null
            ): DataArchive {
                $this->totals[$tradeDate] = [
                    '52wh' => $total52wh,
                    'vg' => $totalVg,
                    'status' => $status,
                ];
                if ($raw52whJson !== null) {
                    $this->contents[$tradeDate]['52wh'] = $raw52whJson;
                }
                if ($rawVgJson !== null) {
                    $this->contents[$tradeDate]['vg'] = $rawVgJson;
                }

                return new DataArchive;
            }
        };
        $service = new DailyAnalysisService($scraper, new VolumeGainersService, $archiveService, $calendar);

        $service->runDailyAnalysis('2026-11-23', ['cumulative' => true, 'intraday_only' => true]);
        $result = $service->runDailyAnalysis('2026-11-23', ['cumulative' => true, 'intraday_only' => true]);

        $this->assertDatabaseCount('daily_52w_highs', 2);
        $this->assertDatabaseCount('daily_volume_gainers', 2);
        $acmeVolumeGainer = DailyVolumeGainer::whereHas('stock', fn ($query) => $query->where('symbol', 'ACME'))->firstOrFail();
        $this->assertSame(2, $acmeVolumeGainer->sessions_seen);
        $this->assertSame('★★', $acmeVolumeGainer->confidence);
        $this->assertSame(14.0, (float) Daily52wHigh::whereHas('stock', fn ($query) => $query->where('symbol', 'ACME'))->value('ltp'));
        $this->assertSame(2, $result['52wh_count']);
        $this->assertSame(2, $result['vg_count']);
        $this->assertSame(2, $result['current_52wh_count']);
        $this->assertSame(2, $result['current_vg_count']);
        $this->assertSame(
            ['52wh' => 2, 'vg' => 2, 'status' => 'COMPLETE'],
            $archiveService->totals['2026-11-23']
        );

        $archived52wh = json_decode($archiveService->contents['2026-11-23']['52wh'], true, flags: JSON_THROW_ON_ERROR);
        $archivedVg = json_decode($archiveService->contents['2026-11-23']['vg'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['ACME', 'BETA'], array_column($archived52wh['data'], 'symbol'));
        $this->assertSame(14, $archived52wh['data'][0]['ltp']);
        $this->assertSame(['ACME', 'BETA'], array_column($archivedVg['data'], 'symbol'));
    }

    public function test_archive_day_updates_existing_timestamped_date_without_creating_a_duplicate(): void
    {
        $archive = DataArchive::create([
            'trade_date' => '2026-11-23',
            'source' => 'NSE',
            'total_52wh' => 93,
            'total_vg' => 25,
            'status' => 'COMPLETE',
            'raw_file_52wh' => 'archives/2026-11-23/52wh.json',
        ]);
        File::shouldReceive('exists')
            ->once()
            ->with(storage_path('app/archives/2026-11-23'))
            ->andReturn(true);

        $updatedArchive = app(DataArchiveService::class)->archiveDay(
            '2026-11-23',
            total52wh: 74,
            totalVg: 25
        );

        $this->assertSame($archive->id, $updatedArchive->id);
        $this->assertSame(74, $updatedArchive->total_52wh);
        $this->assertSame('archives/2026-11-23/52wh.json', $updatedArchive->raw_file_52wh);
        $this->assertDatabaseCount('data_archives', 1);
    }
}
