<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class WatchlistControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_is_redirected_to_sign_in(): void
    {
        $response = $this->get(route('watchlists.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_user_can_create_ten_watchlists_but_not_an_eleventh(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        foreach (range(1, 10) as $number) {
            $this->post(route('watchlists.store'), ['name' => "List {$number}"])
                ->assertRedirect(route('watchlists.index'));
        }

        $response = $this->post(route('watchlists.store'), ['name' => 'List 11']);

        $response->assertSessionHasErrors('name');
        $this->assertSame(10, $user->watchlists()->count());
    }

    public function test_watchlist_stops_at_one_hundred_stocks_and_accepts_duplicates(): void
    {
        $user = User::factory()->create();
        $watchlist = $user->watchlists()->create(['name' => 'Test list']);
        $stocks = collect(range(1, 101))->map(fn (int $number): Stock => Stock::create([
            'symbol' => "TEST{$number}",
            'company_name' => "Test Company {$number}",
        ]));
        $watchlist->stocks()->attach($stocks->take(100)->pluck('id'));
        $this->actingAs($user);

        $duplicateResponse = $this->post(route('watchlists.stocks.store', $watchlist), ['symbol' => 'TEST1']);
        $limitResponse = $this->post(route('watchlists.stocks.store', $watchlist), ['symbol' => 'TEST101']);

        $duplicateResponse->assertRedirect(route('watchlists.index'));
        $limitResponse->assertSessionHasErrors('symbol');
        $this->assertDatabaseCount('watchlist_stocks', 100);
    }

    public function test_user_can_add_a_lowercase_symbol_not_yet_in_the_stock_catalog(): void
    {
        $user = User::factory()->create();
        $watchlist = $user->watchlists()->create(['name' => 'New ideas']);

        $response = $this->actingAs($user)
            ->post(route('watchlists.stocks.store', $watchlist), ['symbol' => 'reliance']);

        $response->assertRedirect(route('watchlists.index'))
            ->assertSessionHas('success', 'RELIANCE added to the watchlist.');
        $this->assertDatabaseHas('stocks', [
            'symbol' => 'RELIANCE',
            'company_name' => 'RELIANCE',
            'asset_class' => 'EQUITY',
            'series' => 'EQ',
        ]);
        $this->assertDatabaseHas('watchlist_stocks', [
            'watchlist_id' => $watchlist->id,
            'stock_id' => Stock::where('symbol', 'RELIANCE')->value('id'),
        ]);
    }

    public function test_adding_a_stock_to_another_users_watchlist_does_not_create_it(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $watchlist = $owner->watchlists()->create(['name' => 'Private list']);

        $response = $this->actingAs($attacker)
            ->post(route('watchlists.stocks.store', $watchlist), ['symbol' => 'RELIANCE']);

        $response->assertNotFound();
        $this->assertDatabaseMissing('stocks', ['symbol' => 'RELIANCE']);
        $this->assertDatabaseMissing('watchlist_stocks', ['watchlist_id' => $watchlist->id]);
    }

    public function test_watchlist_rejects_symbols_with_invalid_characters(): void
    {
        $user = User::factory()->create();
        $watchlist = $user->watchlists()->create(['name' => 'Test list']);

        $response = $this->actingAs($user)
            ->post(route('watchlists.stocks.store', $watchlist), ['symbol' => 'BAD SYMBOL']);

        $response->assertSessionHasErrors('symbol');
        $this->assertDatabaseMissing('stocks', ['symbol' => 'BAD SYMBOL']);
    }

    public function test_user_cannot_delete_another_users_watchlist(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $watchlist = $owner->watchlists()->create(['name' => 'Private list']);

        $response = $this->actingAs($attacker)
            ->delete(route('watchlists.destroy', $watchlist));

        $response->assertNotFound();
        $this->assertModelExists($watchlist);
    }

    public function test_watchlists_can_be_filtered_by_stock_market_category(): void
    {
        $user = User::factory()->create();
        $watchlist = $user->watchlists()->create(['name' => 'ETF ideas']);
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
        $watchlist->stocks()->attach([$etf->id, $ordinaryStock->id]);

        $response = $this->actingAs($user)->get(route('watchlists.index', [
            'market_category' => 'ETF',
        ]));

        $response->assertOk()
            ->assertSee('BANKETF')
            ->assertDontSee('JETFREIGHT')
            ->assertDontSee('MF Trend Matrix')
            ->assertSee(route('watchlists.index'), false)
            ->assertViewHas('watchlists', function ($watchlists): bool {
                $watchlist = $watchlists->first();

                return $watchlist->stocks_count === 2 && $watchlist->stocks->count() === 1;
            });
    }
}
