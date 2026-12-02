<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PricingControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_plan_comparison_follows_config_and_splits_fund_tools_across_plans(): void
    {
        $this->get(route('pricing.index'))
            ->assertOk()
            ->assertViewHas('plans', function (array $plans): bool {
                $reports = 'Company analysis reports (financials, forensic checks, annual reports and calls)';
                $fundBasics = 'Fund Flow Tracker: unusual activity, new entries & exits, sector shifts';
                $fundAdvanced = 'Fund Flow Tracker: fund-house baskets, accumulation streaks, ownership breadth, sector drill-downs';

                return [$plans['STARTER']['monthly_price'], $plans['PRO']['monthly_price'], $plans['ELITE']['monthly_price']] === [500, 1000, 2000]
                    && $plans['STARTER']['features']["{$reports}: 5 a month"] === true
                    && $plans['PRO']['features']["{$reports}: 10 a month"] === true
                    && $plans['ELITE']['features']["{$reports}: 30 a month"] === true
                    // Mutual-fund tools are Elite only.
                    && $plans['STARTER']['features'][$fundBasics] === false
                    && $plans['PRO']['features'][$fundBasics] === false
                    && $plans['PRO']['features'][$fundAdvanced] === false
                    && $plans['ELITE']['features'][$fundBasics] === true
                    && $plans['ELITE']['features'][$fundAdvanced] === true
                    // Raw data downloads are in no plan, and trade setups are not sold without SEBI registration.
                    && collect($plans)->flatMap(fn (array $plan) => array_keys($plan['features']))->filter(fn (string $label) => str_contains(strtolower($label), 'download') || str_contains($label, 'Trade Candidates'))->isEmpty();
            });
    }
}
