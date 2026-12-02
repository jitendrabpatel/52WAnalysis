<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class ArchiveImportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_nse_json_files_add_only_the_missing_stocks_after_a_preview(): void
    {
        // ACME is already stored for the day and must be kept as it is.
        $acme = DB::table('stocks')->insertGetId(['symbol' => 'ACME', 'company_name' => 'Acme Limited', 'series' => 'EQ', 'is_active' => true]);
        DB::table('daily_52w_highs')->insert(['stock_id' => $acme, 'trade_date' => '2026-11-30', 'ltp' => 999, 'consecutive_days' => 4, 'total_appearances_30d' => 4, 'is_new' => false]);

        $highs = json_encode(['data' => [
            ['symbol' => 'ACME', 'comapnyName' => 'Acme Limited', 'series' => 'EQ', 'ltp' => 100, 'pChange' => 2, 'new52WHL' => 101, 'prev52WHL' => 99, 'prevClose' => '98'],
            ['symbol' => 'NEWCO', 'comapnyName' => 'New Co Limited', 'series' => 'EQ', 'ltp' => 250.5, 'pChange' => 3.1, 'new52WHL' => 252, 'prev52WHL' => 240, 'prevClose' => '243', 'prevHLDate' => '27-Nov-2026'],
        ], 'timestamp' => '30-Nov-2026 15:30:00']);
        $volumes = json_encode(['data' => [
            ['symbol' => 'JINDRILL', 'companyName' => 'Jindal Drilling', 'volume' => '7.16 L', 'week1AvgVolume' => 69179, 'week1volChange' => 10.357, 'week2AvgVolume' => 82226, 'week2volChange' => 8.71, 'ltp' => 551.95, 'pChange' => 11.54, 'turnover' => '38.68 Cr'],
        ], 'timestamp' => '30-Nov-2026 15:30:00']);

        $preview = $this->actingAs($this->admin)->post(route('archives.import.preview'), [
            'trade_date' => '2026-11-30',
            'file_52wh' => UploadedFile::fake()->createWithContent('52wh.json', $highs),
            'file_vg' => UploadedFile::fake()->createWithContent('volume.json', $volumes),
        ])->assertOk()
            ->assertSeeText('Nothing has been saved yet')
            ->assertSee('NEWCO')
            ->assertSee('716,487')
            ->assertSeeText('Add 2 rows to 30 Nov 2026');
        $this->assertSame(1, DB::table('daily_52w_highs')->count(), 'The preview saves nothing.');

        $this->actingAs($this->admin)->post(route('archives.import.store'), ['token' => $preview->viewData('token')])
            ->assertRedirect(route('archives.index'))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, '1 52-week highs added (1 already stored, kept)') && str_contains($message, '1 volume gainers added'));

        $this->assertSame(999.0, (float) DB::table('daily_52w_highs')->where('stock_id', $acme)->value('ltp'), 'The stored row is kept.');
        $this->assertSame(250.5, (float) DB::table('daily_52w_highs')->join('stocks', 'stocks.id', '=', 'stock_id')->where('symbol', 'NEWCO')->value('ltp'));
        $volume = DB::table('daily_volume_gainers')->join('stocks', 'stocks.id', '=', 'stock_id')->where('symbol', 'JINDRILL')->first();
        // "7.16 L" in the feed: average 69,179 x 10.357 = 716,487 shares; turnover = shares x price in rupee lakh.
        $this->assertSame(716487, (int) $volume->volume);
        $this->assertEqualsWithDelta(3954.65, (float) $volume->turnover_lakhs, 0.05);
        $this->assertSame(2, (int) DB::table('data_archives')->whereDate('trade_date', '2026-11-30')->value('total_52wh'));

        // The preview cannot be confirmed twice.
        $this->actingAs($this->admin)->post(route('archives.import.store'), ['token' => $preview->viewData('token')])->assertSessionHas('error');
    }

    public function test_nse_csv_and_excel_downloads_are_read_by_their_column_names(): void
    {
        $csv = "\u{FEFF}\"SYMBOL\",\"SERIES\",\"LTP\",\"%CHNG\",\"NEW 52W/H PRICE\",\"PREV.HIGH\",\"PREV. HIGH DATE\"\n\"CSVCO\",\"EQ\",\"1,250.00\",\"2.5\",\"1,260.00\",\"1,240.00\",\"26-Nov-2026\"\n";
        $preview = $this->actingAs($this->admin)->post(route('archives.import.preview'), [
            'trade_date' => '2026-11-30',
            'file_52wh' => UploadedFile::fake()->createWithContent('52wh.csv', $csv),
        ])->assertOk()->assertSee('CSVCO')->assertSee('1,260.00');
        $this->actingAs($this->admin)->post(route('archives.import.store'), ['token' => $preview->viewData('token')])->assertRedirect();
        $this->assertSame(1260.0, (float) DB::table('daily_52w_highs')->value('high_price'));

        $path = tempnam(sys_get_temp_dir(), 'vg').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['Volume Gainers']));
        $writer->addRow(Row::fromValues(['SYMBOL', 'SECURITY', 'VOLUME (Shares)', '1 WEEK AVG. VOLUME', '1 WEEK CHANGE (No. of times)', 'LTP', '%CHNG', 'TURNOVER (₹ Lakhs)']));
        $writer->addRow(Row::fromValues(['XLCO', 'Excel Co Ltd', 500000, 100000, 5.0, 40, 6.2, 200]));
        $writer->close();

        $preview = $this->actingAs($this->admin)->post(route('archives.import.preview'), [
            'trade_date' => '2026-11-30',
            'file_vg' => new UploadedFile($path, 'volume.xlsx', null, null, true),
        ])->assertOk()->assertSee('XLCO')->assertSee('500,000');
        $this->actingAs($this->admin)->post(route('archives.import.store'), ['token' => $preview->viewData('token')])->assertRedirect();
        $this->assertSame(500000, (int) DB::table('daily_volume_gainers')->value('volume'));
    }

    public function test_filling_in_a_missed_day_recounts_later_streaks(): void
    {
        $acme = DB::table('stocks')->insertGetId(['symbol' => 'ACME', 'company_name' => 'Acme Limited', 'series' => 'EQ', 'is_active' => true]);
        // ACME was on the list on 26 and 30 Nov; 27 Nov was never downloaded, so 30 Nov shows a fresh 1-day streak.
        DB::table('daily_52w_highs')->insert([
            ['stock_id' => $acme, 'trade_date' => '2026-11-26', 'ltp' => 100, 'consecutive_days' => 1, 'total_appearances_30d' => 1, 'is_new' => true],
            ['stock_id' => $acme, 'trade_date' => '2026-11-30', 'ltp' => 104, 'consecutive_days' => 1, 'total_appearances_30d' => 2, 'is_new' => true],
        ]);

        $preview = $this->actingAs($this->admin)->post(route('archives.import.preview'), [
            'trade_date' => '2026-11-27',
            'file_52wh' => UploadedFile::fake()->createWithContent('27.json', json_encode(['data' => [['symbol' => 'ACME', 'series' => 'EQ', 'ltp' => 102, 'new52WHL' => 103]], 'timestamp' => '30-Nov-2026 09:30:00'])),
        ])->assertOk()->assertSeeText('The file says it was captured on 30 Nov 2026, but you chose 27 Nov 2026');
        $this->actingAs($this->admin)->post(route('archives.import.store'), ['token' => $preview->viewData('token')])
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, '1 streaks on later days recounted'));

        $streaks = DB::table('daily_52w_highs')->orderBy('trade_date')->pluck('consecutive_days')->all();
        $this->assertSame([1, 2, 3], array_map('intval', $streaks));
        $this->assertSame(3, (int) DB::table('daily_52w_highs')->whereDate('trade_date', '2026-11-30')->value('total_appearances_30d'));
    }

    public function test_bad_files_are_explained_and_only_admins_may_import(): void
    {
        $this->actingAs($this->admin)->from(route('archives.index'))->post(route('archives.import.preview'), [
            'trade_date' => '2026-11-30',
            'file_52wh' => UploadedFile::fake()->createWithContent('wrong.json', '{"rows": []}'),
        ])->assertRedirect(route('archives.index'))->assertSessionHasErrors(['file_52wh' => 'The JSON has no "data" list of stocks.']);

        $this->actingAs($this->admin)->post(route('archives.import.preview'), ['trade_date' => '2026-11-30'])->assertSessionHasErrors('file_52wh');

        $this->actingAs(User::factory()->subscribed('ELITE')->create())->post(route('archives.import.preview'), [
            'trade_date' => '2026-11-30',
            'file_52wh' => UploadedFile::fake()->createWithContent('a.json', '{"data": []}'),
        ])->assertRedirect(route('dashboard'));
    }
}
