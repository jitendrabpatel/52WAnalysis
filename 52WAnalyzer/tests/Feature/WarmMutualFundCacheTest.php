<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WarmMutualFundCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_warm_up_prepares_the_default_view_so_the_page_skips_the_heavy_comparison(): void
    {
        $stockId = DB::table('stocks')->insertGetId(['symbol' => 'ACME', 'company_name' => 'Acme Limited', 'series' => 'EQ', 'is_active' => true]);
        foreach (['2026-08-31' => 100, '2026-09-30' => 150, '2026-10-31' => 200] as $month => $shares) {
            DB::table('mutual_fund_holdings')->insert([
                'scheme_code' => 101, 'scheme_name' => 'Alpha Flexi Cap Fund', 'category' => 'Flexi Cap', 'amc' => 'Alpha AMC',
                'stock_id' => $stockId, 'stock_key' => 'acme', 'stock_name' => 'Acme Limited', 'month_label' => date('M-y', strtotime($month)),
                'holding_month' => $month, 'shares' => $shares, 'weight_pct' => 1, 'value_cr' => 1,
            ]);
        }

        $this->artisan('mutual-funds:warm-cache')->expectsOutputToContain('MF Trends default views prepared')->assertSuccessful();

        $holdingQueries = 0;
        DB::listen(function ($query) use (&$holdingQueries): void {
            // The heavy month-on-month comparison groups the holdings; small lookups are fine.
            $sql = strtolower($query->sql);
            $holdingQueries += str_contains($sql, 'mutual_fund_holdings') && str_contains($sql, 'group by') ? 1 : 0;
        });
        $this->actingAs(User::factory()->subscribed('ELITE')->create())->get(route('mutual-funds.index'))
            ->assertOk()
            ->assertSeeText('Acme');
        $this->assertSame(0, $holdingQueries, 'The page should be served from the prepared cache.');
    }

    public function test_warm_up_with_too_little_history_does_nothing(): void
    {
        $this->artisan('mutual-funds:warm-cache')->expectsOutputToContain('nothing to prepare')->assertSuccessful();
    }

    public function test_every_page_carries_the_slow_page_progress_display(): void
    {
        $this->get(route('risk-calculator.index'))
            ->assertOk()
            ->assertSee('data-page-progress-bar', false)
            ->assertSee('data-page-progress-card', false);
    }
}
