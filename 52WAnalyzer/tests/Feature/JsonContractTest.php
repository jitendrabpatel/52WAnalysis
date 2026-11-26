<?php

namespace Tests\Feature;

use App\Http\Concerns\RespondsWithJson;
use App\Http\Concerns\SortsAndPaginates;
use App\Models\Stock;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class JsonContractTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_paginated_json_uses_the_standard_envelope_and_whitelists_sort_columns(): void
    {
        Stock::query()->create(['symbol' => 'AAA', 'company_name' => 'Alpha']);
        Stock::query()->create(['symbol' => 'BBB', 'company_name' => 'Beta']);

        $harness = new class
        {
            use RespondsWithJson, SortsAndPaginates;

            public function run(Request $request)
            {
                $page = $this->sortAndPaginate(Stock::query(), $request, ['symbol'], 'symbol', 'desc');

                return $this->jsonPaginated($page);
            }
        };

        $request = Request::create('/x', 'GET', ['sort' => 'password; drop', 'direction' => 'asc']);
        $payload = $harness->run($request)->getData(true);

        $this->assertTrue($payload['success']);
        $this->assertSame(['AAA', 'BBB'], array_column($payload['data'], 'symbol'));
        $this->assertSame(2, $payload['meta']['total']);
    }
}
