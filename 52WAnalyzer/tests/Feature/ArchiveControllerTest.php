<?php

namespace Tests\Feature;

use App\Models\Daily52wHigh;
use App\Models\DataArchive;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ArchiveControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_download_returns_synthesized_json_as_an_attachment_when_the_raw_file_is_missing(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $stock = Stock::create(['symbol' => 'ACME', 'company_name' => 'Acme Limited', 'series' => 'EQ']);
        DataArchive::create([
            'trade_date' => '2026-11-23',
            'source' => 'HISTORICAL_IMPORT',
            'total_52wh' => 1,
            'total_vg' => 0,
            'status' => 'COMPLETE',
        ]);
        Daily52wHigh::create([
            'stock_id' => $stock->id,
            'trade_date' => '2026-11-23',
            'ltp' => 100,
            'high_price' => 101,
            'prev_close' => 98,
            'p_change' => 2.04,
            'consecutive_days' => 2,
            'total_appearances_30d' => 3,
        ]);

        $response = $this->actingAs($admin)->get(route('archives.download', [
            'date' => '2026-11-23',
            'type' => '52wh',
        ]));

        $response->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="52wh_2026-11-23.json"')
            ->assertJsonPath('data.0.symbol', 'ACME');
    }

    public function test_download_returns_the_original_raw_json_payload_as_an_attachment(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        DataArchive::create([
            'trade_date' => '2026-11-23',
            'source' => 'NSE',
            'total_52wh' => 1,
            'total_vg' => 0,
            'status' => 'COMPLETE',
            'raw_file_52wh' => 'archives/2026-11-23/52wh.json',
        ]);
        $rawJson = '{"data":[{"symbol":"ACME"}]}';
        File::shouldReceive('exists')
            ->once()
            ->with(storage_path('app/archives/2026-11-23/52wh.json'))
            ->andReturn(true);
        File::shouldReceive('get')
            ->once()
            ->with(storage_path('app/archives/2026-11-23/52wh.json'))
            ->andReturn($rawJson);

        $response = $this->actingAs($admin)->get(route('archives.download', [
            'date' => '2026-11-23',
            'type' => '52wh',
        ]));

        $response->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="52wh_2026-11-23.json"')
            ->assertContent($rawJson);
    }

    public function test_download_returns_raw_bhavcopy_as_a_csv_attachment(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        DataArchive::create([
            'trade_date' => '2026-11-23',
            'source' => 'NSE',
            'total_52wh' => 0,
            'total_vg' => 0,
            'status' => 'COMPLETE',
            'raw_file_bhavcopy' => 'archives/2026-11-23/bhavcopy.csv',
        ]);
        $rawCsv = "SYMBOL,CLOSE\nACME,100\n";
        File::shouldReceive('exists')
            ->once()
            ->with(storage_path('app/archives/2026-11-23/bhavcopy.csv'))
            ->andReturn(true);
        File::shouldReceive('get')
            ->once()
            ->with(storage_path('app/archives/2026-11-23/bhavcopy.csv'))
            ->andReturn($rawCsv);

        $response = $this->actingAs($admin)->get(route('archives.download', [
            'date' => '2026-11-23',
            'type' => 'bhavcopy',
        ]));

        $response->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="bhavcopy_2026-11-23.csv"')
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->assertContent($rawCsv);
    }

    public function test_pro_archive_page_offers_file_downloads_but_not_intraday_refresh(): void
    {
        $pro = User::factory()->create([
            'role' => 'pro',
            'subscription_tier' => 'PRO',
            'subscription_status' => 'ACTIVE',
            'subscription_ends_at' => now()->addDay(),
        ]);
        DataArchive::create([
            'trade_date' => '2026-11-23',
            'source' => 'HISTORICAL_IMPORT',
            'total_52wh' => 0,
            'total_vg' => 0,
            'status' => 'COMPLETE',
        ]);

        $response = $this->actingAs($pro)->get(route('archives.index'));

        $response->assertOk()
            ->assertSee(route('archives.download', ['date' => '2026-11-23', 'type' => '52wh']))
            ->assertSee('Cumulative intraday updates require Elite')
            ->assertDontSee('id="btn-cumulative-archive-update"');
    }

    public function test_user_without_pro_access_cannot_download_archive_files(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        $response = $this->actingAs($user)->get(route('archives.download', [
            'date' => '2026-11-23',
            'type' => '52wh',
        ]));

        $response->assertRedirect(route('pricing.index', ['required_tier' => 'PRO']));
    }

    public function test_elite_archive_page_displays_the_cumulative_intraday_refresh_control(): void
    {
        $elite = User::factory()->create([
            'role' => 'elite',
            'subscription_tier' => 'ELITE',
            'subscription_status' => 'ACTIVE',
            'subscription_ends_at' => now()->addDay(),
        ]);

        $response = $this->actingAs($elite)->get(route('archives.index'));

        $response->assertOk()
            ->assertSee('Update 52W + Volume (Cumulative)')
            ->assertSee(route('api.archives.intraday-update'));
    }
}
