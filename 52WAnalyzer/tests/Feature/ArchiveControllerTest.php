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

    public function test_archives_are_for_the_admin_only_whatever_the_plan(): void
    {
        $elite = User::factory()->subscribed('ELITE')->create();

        foreach ([route('archives.index'), route('archives.download', ['date' => '2026-11-23', 'type' => '52wh']), route('archives.bulk-download')] as $url) {
            $this->actingAs($elite)->get($url)->assertRedirect(route('dashboard'));
        }
        auth()->logout();
        $this->get(route('archives.index'))->assertRedirect(route('login'));

        // The module is not in the menu or in Feature Access for anyone else.
        $this->actingAs($elite)->get(route('risk-calculator.index'))->assertDontSee(route('archives.index'), false);
        $this->assertNull(config('features.catalog.archives'));
    }

    public function test_admin_page_paginates_filters_and_shows_the_intraday_refresh(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (range(1, 30) as $day) {
            DataArchive::create(['trade_date' => sprintf('2026-10-%02d', $day), 'source' => 'NSE', 'total_52wh' => 0, 'total_vg' => 0, 'status' => $day === 5 ? 'PARTIAL' : 'COMPLETE']);
        }

        $this->actingAs($admin)->get(route('archives.index'))
            ->assertOk()
            ->assertSeeText('Showing 1–25 of 30 archived days · page 1 of 2')
            ->assertSee('Update 52W + Volume (Cumulative)')
            ->assertSee(route('archives.download', ['date' => '2026-10-30', 'type' => '52wh']))
            ->assertSeeText('Download all 30 matching days');

        $this->actingAs($admin)->get(route('archives.index', ['per_page' => 50]))
            ->assertSeeText('Showing 1–30 of 30 archived days · page 1 of 1');

        $this->actingAs($admin)->get(route('archives.index', ['from' => '2026-10-01', 'to' => '2026-10-10', 'status' => 'COMPLETE']))
            ->assertSeeText('Showing 1–9 of 9 archived days')
            ->assertSeeText('Download all 9 matching days');
    }

    public function test_admin_bulk_downloads_selected_or_all_matching_dates_as_one_zip(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $stock = Stock::create(['symbol' => 'ACME', 'company_name' => 'Acme Limited', 'series' => 'EQ']);
        foreach (['2026-11-20', '2026-11-23', '2026-11-24'] as $date) {
            DataArchive::create(['trade_date' => $date, 'source' => 'NSE', 'total_52wh' => 1, 'total_vg' => 0, 'status' => 'COMPLETE']);
            Daily52wHigh::create(['stock_id' => $stock->id, 'trade_date' => $date, 'ltp' => 100, 'high_price' => 101, 'prev_close' => 98, 'p_change' => 2, 'consecutive_days' => 1, 'total_appearances_30d' => 1]);
        }

        $selected = $this->actingAs($admin)->get(route('archives.bulk-download', ['dates' => ['2026-11-23', '2026-11-24'], 'types' => ['52wh', 'vg']]));
        $selected->assertOk()->assertDownload('archives_2026-11-23_to_2026-11-24.zip');
        $files = $this->zipEntries($selected->baseResponse->getFile()->getPathname());
        $this->assertEqualsCanonicalizing(['manifest.csv', '2026-11-23/52wh_2026-11-23.json', '2026-11-23/vg_2026-11-23.json', '2026-11-24/52wh_2026-11-24.json', '2026-11-24/vg_2026-11-24.json'], array_keys($files));
        $this->assertSame('ACME', json_decode($files['2026-11-24/52wh_2026-11-24.json'], true)['data'][0]['symbol']);

        $all = $this->actingAs($admin)->get(route('archives.bulk-download', ['from' => '2026-11-21']));
        $all->assertOk()->assertDownload('archives_2026-11-23_to_2026-11-24.zip');

        $this->actingAs($admin)->get(route('archives.bulk-download', ['from' => '2027-01-01']))
            ->assertRedirect()->assertSessionHas('error');
    }

    /**
     * @return array<string, string>
     */
    private function zipEntries(string $path): array
    {
        $zip = new \ZipArchive;
        $zip->open($path);
        $entries = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            $entries[$name] = (string) $zip->getFromName($name);
        }
        $zip->close();

        return $entries;
    }
}
