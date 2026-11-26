<?php

namespace Tests\Feature;

use App\Models\MarketIndex;
use App\Models\Stock;
use App\Services\NiftyIndexConstituentService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NiftyIndexConstituentSyncTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_sync_imports_official_constituents_and_replaces_each_index_membership(): void
    {
        $reliance = Stock::create([
            'symbol' => 'RELIANCE',
            'company_name' => 'Reliance Industries',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        Stock::create([
            'symbol' => 'TATAMOTORS',
            'company_name' => 'Tata Motors',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        Http::preventStrayRequests();
        $this->fakeOfficialNiftyPages();

        $this->artisan('stock-indexes:sync')
            ->expectsOutputToContain('Updated 4 indices')
            ->assertSuccessful();

        $this->assertDatabaseHas('market_indices', [
            'slug' => 'nifty-50',
            'name' => 'NIFTY 50',
            'category' => 'Broad Based',
        ]);
        $this->assertDatabaseHas('index_stock', [
            'market_index_id' => MarketIndex::where('slug', 'nifty-50')->value('id'),
            'stock_id' => $reliance->id,
        ]);
        $this->assertDatabaseHas('index_stock', [
            'market_index_id' => MarketIndex::where('slug', 'nifty-auto')->value('id'),
            'stock_id' => Stock::where('symbol', 'TATAMOTORS')->value('id'),
        ]);
        $this->assertDatabaseMissing('index_stock', [
            'market_index_id' => MarketIndex::where('slug', 'nifty-energy')->value('id'),
            'stock_id' => $reliance->id,
        ]);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/IndexConstituent/nifty50.csv'));
    }

    public function test_failed_upstream_request_keeps_last_known_memberships(): void
    {
        $stock = Stock::create([
            'symbol' => 'RELIANCE',
            'company_name' => 'Reliance Industries',
            'series' => 'EQ',
            'asset_class' => 'EQUITY',
        ]);
        $index = MarketIndex::create([
            'name' => 'NIFTY 50',
            'slug' => 'nifty-50',
            'category' => 'Broad Based',
            'constituent_url' => 'https://www.niftyindices.com/IndexConstituent/nifty50.csv',
        ]);
        $index->stocks()->attach($stock);
        Http::preventStrayRequests();
        Http::fake([
            'www.niftyindices.com/indices/equity/broad-based-indices' => Http::response('Unavailable', 503),
            'www.niftyindices.com/indices/equity/sectoral-indices' => Http::response('<a href="/indices/equity/sectoral-indices/nifty-auto">Nifty Auto</a>'),
            'www.niftyindices.com/indices/equity/thematic-indices' => Http::response('<a href="/indices/equity/thematic-indices/nifty-energy">Nifty Energy</a>'),
            'www.niftyindices.com/indices/equity/strategy-indices' => Http::response('<a href="/indices/equity/strategy-indices/nifty-100-equal-weight">Nifty 100 Equal Weight</a>'),
        ]);

        try {
            app(NiftyIndexConstituentService::class)->sync();
            $this->fail('A failed upstream response should stop the refresh.');
        } catch (RequestException) {
            $this->assertDatabaseHas('index_stock', [
                'market_index_id' => $index->id,
                'stock_id' => $stock->id,
            ]);
        }
    }

    private function fakeOfficialNiftyPages(): void
    {
        $directories = [
            '/indices/equity/broad-based-indices' => '<a href="/indices/equity/broad-based-indices/nifty-50">Nifty 50</a>',
            '/indices/equity/sectoral-indices' => '<a href="/indices/equity/sectoral-indices/nifty-auto">Nifty Auto</a>',
            '/indices/equity/thematic-indices' => '<a href="/indices/equity/thematic-indices/nifty-energy">Nifty Energy</a>',
            '/indices/equity/strategy-indices' => '<a href="/indices/equity/strategy-indices/nifty-100-equal-weight">Nifty 100 Equal Weight</a>',
        ];
        $details = [
            '/indices/equity/broad-based-indices/nifty-50' => ['NIFTY 50', 'nifty50.csv'],
            '/indices/equity/sectoral-indices/nifty-auto' => ['Nifty Auto', 'niftyauto.csv'],
            '/indices/equity/thematic-indices/nifty-energy' => ['Nifty Energy', 'niftyenergy.csv'],
            '/indices/equity/strategy-indices/nifty-100-equal-weight' => ['Nifty 100 Equal Weight', 'nifty100.csv'],
        ];

        Http::fake(function (Request $request) use ($directories, $details) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (isset($directories[$path])) {
                return Http::response($directories[$path]);
            }

            if (isset($details[$path])) {
                [$name, $file] = $details[$path];

                return Http::response("<html><title>{$name}</title><a href=\"/IndexConstituent/{$file}\">Index Constituent</a></html>");
            }

            return match ($path) {
                '/IndexConstituent/nifty50.csv' => Http::response("\xEF\xBB\xBFSymbol,Company Name\nRELIANCE,Reliance Industries\nUNLISTED,Unknown Company\n"),
                '/IndexConstituent/niftyauto.csv' => Http::response("Symbol,Company Name\nTATAMOTORS,Tata Motors\n"),
                '/IndexConstituent/niftyenergy.csv' => Http::response("Symbol,Company Name\nUNLISTED,Unknown Company\n"),
                '/IndexConstituent/nifty100.csv' => Http::response("Symbol,Company Name\nRELIANCE,Reliance Industries\n"),
                default => Http::response('Unexpected URL', 404),
            };
        });
    }
}
