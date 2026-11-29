<?php

namespace Tests\Feature;

use App\Models\Stock;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class StockTagsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_every_stock_shows_its_board_and_sector_or_unclassified(): void
    {
        $this->blade('<x-ui.stock-tags category="Main Board" sector="Financial Services" />')
            ->assertSeeInOrder(['Main Board', 'Financial Services'])
            ->assertDontSee('Unclassified');

        foreach (['null', "''", "'Unclassified'"] as $missing) {
            $this->blade("<x-ui.stock-tags category=\"Main Board\" :sector=\"{$missing}\" />")
                ->assertSeeInOrder(['Main Board', 'Unclassified'])
                ->assertSee('border-dashed', false);
        }

        $this->blade('<x-ui.stock-tags compact category="SME" :sector="null" />')->assertSee('SME · Unclassified');
    }

    public function test_sectors_can_be_filled_from_a_csv_without_overwriting_existing_ones(): void
    {
        Stock::create(['symbol' => 'MILKYMIST', 'company_name' => 'Milky Mist Dairy Food Limited', 'series' => 'EQ', 'asset_class' => 'EQUITY']);
        Stock::create(['symbol' => 'BAJAJHLDNG', 'company_name' => 'Bajaj Holdings', 'series' => 'EQ', 'asset_class' => 'EQUITY', 'sector' => 'Financial Services']);
        $file = tempnam(sys_get_temp_dir(), 'sectors');
        file_put_contents($file, 'Symbol,Sector
MILKYMIST,Fast Moving Consumer Goods
BAJAJHLDNG,Something Else
');

        $this->artisan('stocks:import-sectors', ['file' => $file])->expectsOutput('Filled 1 blank sectors.')->assertSuccessful();

        $this->assertSame(
            ['BAJAJHLDNG' => 'Financial Services', 'MILKYMIST' => 'Fast Moving Consumer Goods'],
            Stock::query()->orderBy('symbol')->pluck('sector', 'symbol')->all()
        );
        unlink($file);
        $this->artisan('stocks:import-sectors', ['file' => $file])->assertFailed();
    }
}
