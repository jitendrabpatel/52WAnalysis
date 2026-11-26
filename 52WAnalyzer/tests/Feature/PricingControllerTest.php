<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PricingControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_plan_comparison_includes_new_investment_tools_and_tiered_archive_controls(): void
    {
        $response = $this->get(route('pricing.index'));

        $response->assertOk()
            ->assertViewHas('plans', function (array $plans): bool {
                $commonFacilities = [
                    'Mutual Fund Holdings & Trend Analyzer',
                    'Stock & Mutual Fund Portfolio Manager (manual/CSV)',
                    'Personal Watchlists (10 lists, up to 100 stocks each)',
                ];

                foreach (['STARTER', 'PRO', 'ELITE'] as $tier) {
                    foreach ($commonFacilities as $facility) {
                        if ($plans[$tier]['features'][$facility] !== true) {
                            return false;
                        }
                    }
                }

                return $plans['STARTER']['features']['Historical 52W & Volume JSON Downloads'] === false
                    && $plans['PRO']['features']['Historical 52W & Volume JSON Downloads'] === true
                    && $plans['ELITE']['features']['Historical 52W & Volume JSON Downloads'] === true
                    && $plans['STARTER']['features']['Cumulative Intraday 52W & Volume Updates'] === false
                    && $plans['PRO']['features']['Cumulative Intraday 52W & Volume Updates'] === false
                    && $plans['ELITE']['features']['Cumulative Intraday 52W & Volume Updates'] === true;
            });
    }
}
