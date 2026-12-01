<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SiteSearchTest extends TestCase
{
    use RefreshDatabase;

    private int $stockId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stockId = DB::table('stocks')->insertGetId(['symbol' => 'TEMPSENS', 'company_name' => 'Tempsens Instruments (India) Limited', 'series' => 'EQ', 'sector' => 'Capital Goods', 'is_active' => true]);
        $otherId = DB::table('stocks')->insertGetId(['symbol' => 'OTHERCO', 'company_name' => 'Other Company Limited', 'series' => 'EQ', 'sector' => 'Capital Goods', 'is_active' => true]);
        // TEMPSENS last made a 52-week high two sessions before the latest list.
        DB::table('daily_52w_highs')->insert([
            ['stock_id' => $this->stockId, 'trade_date' => '2026-11-24', 'ltp' => 500, 'consecutive_days' => 2, 'total_appearances_30d' => 3, 'is_new' => false],
            ['stock_id' => $otherId, 'trade_date' => '2026-11-26', 'ltp' => 100, 'consecutive_days' => 1, 'total_appearances_30d' => 1, 'is_new' => true],
        ]);
        DB::table('daily_volume_gainers')->insert(['stock_id' => $this->stockId, 'trade_date' => '2026-11-26', 'volume' => 500000, 'week1_change' => 3.4, 'ltp' => 510, 'p_change' => 4.5]);
    }

    public function test_a_stock_shows_where_it_appears_with_links_that_land_on_its_data(): void
    {
        $user = User::factory()->subscribed('STARTER')->create();

        $this->actingAs($user)->get(route('search', ['q' => 'tempsens']))
            ->assertOk()
            ->assertSeeText('Last made a 52-week high on 24 Nov 2026')
            ->assertSeeText('Volume gainer on 26 Nov 2026 (volume 3.4× its 1-week average)')
            // The dashboard opens on the day it was on the list, not the latest day where it is absent.
            ->assertSee(e(route('dashboard', ['search' => 'TEMPSENS', 'date' => '2026-11-24', 'category' => 'MAIN_BOARD'])), false)
            ->assertSee(e(route('volume-gainers.index', ['search' => 'TEMPSENS', 'date' => '2026-11-26', 'category' => 'MAIN_BOARD'])), false)
            ->assertSee(e(route('insights.stock', 'TEMPSENS')), false)
            // Company reports come with every paid plan.
            ->assertSee(e(route('research.show', 'TEMPSENS')), false)
            ->assertSeeText('Capital Goods');
    }

    public function test_guests_are_asked_to_sign_in_for_member_features(): void
    {
        $this->get(route('search', ['q' => 'TEMPSENS']))
            ->assertOk()
            ->assertSeeText('Tempsens Instruments')
            ->assertDontSee(e(route('dashboard', ['search' => 'TEMPSENS', 'date' => '2026-11-24', 'category' => 'MAIN_BOARD'])), false)
            ->assertSee(route('login'), false);
    }

    public function test_pages_are_found_by_name_and_suggested_in_the_search_box(): void
    {
        $user = User::factory()->subscribed('STARTER')->create();

        $this->actingAs($user)->get(route('search', ['q' => 'volume']))
            ->assertOk()
            ->assertSee(e(route('volume-gainers.index')), false);

        $this->actingAs($user)->getJson(route('api.instrument-suggestions', ['term' => 'volume']))
            ->assertOk()
            ->assertJsonFragment(['type' => 'page', 'label' => 'Volume Gainers', 'url' => route('volume-gainers.index')]);
    }

    public function test_an_empty_or_unknown_term_says_so(): void
    {
        $this->get(route('search'))->assertOk()->assertSeeText('Type at least two characters.');
        $this->get(route('search', ['q' => 'zzzz']))->assertOk()->assertSeeText('Nothing found for');
    }
}
