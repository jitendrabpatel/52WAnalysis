<?php

namespace Tests\Feature;

use App\Services\Llm\LlmRouter;
use App\Services\Research\ResearchAnalyst;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LlmRouterTest extends TestCase
{
    public function test_gemini_is_used_first_and_its_web_sources_are_returned(): void
    {
        config(['services.gemini.key' => 'gemini-test', 'services.groq.key' => 'groq-test']);
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [['text' => "Here you go:\n```json\n{\"industry\": \"growing\"}\n```"]]],
                'groundingMetadata' => ['groundingChunks' => [['web' => ['uri' => 'https://example.com/report', 'title' => 'Industry report']]]],
            ]],
        ])]);

        $reply = app(LlmRouter::class)->json('system', 'user', 2000, true);

        $this->assertSame(['industry' => 'growing'], $reply['data']);
        $this->assertSame([['title' => 'Industry report', 'url' => 'https://example.com/report']], $reply['sources']);
        $this->assertStringContainsString('Gemini', $reply['provider']);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'gemini-3.5-flash:generateContent')
            && $request->header('x-goog-api-key')[0] === 'gemini-test'
            && isset($request['tools'][0]['google_search']));
    }

    public function test_scenario_values_use_the_share_count_and_cap_distorted_multiples(): void
    {
        $facts = ['valuation' => ['shares_crore' => 1.5, 'price_rs' => 100, 'book_value_per_share_rs' => 50]];
        $priced = app(ResearchAnalyst::class)->priceScenarios([
            ['case' => 'Bear', 'probability' => 30, 'revenue_cr' => 100, 'pat_margin_pct' => -5, 'valuation_method' => 'PB', 'multiple' => 1.2],
            ['case' => 'Base', 'probability' => 50, 'revenue_cr' => 150, 'pat_margin_pct' => 10, 'valuation_method' => 'PE', 'multiple' => 600],
        ], $facts);

        // Bear: valued on book, 50 x 1.2 = 60. Base: 15 cr profit / 1.5 cr shares = EPS 10, P/E capped at 60 = 600.
        $this->assertEquals([60, 'PB', false], [$priced[0]['value'], $priced[0]['method'], $priced[0]['multiple_capped']]);
        $this->assertEquals([10, 60, true, 600], [$priced[1]['eps'], $priced[1]['multiple'], $priced[1]['multiple_capped'], $priced[1]['value']]);

        // Re-pricing stored scenarios keeps the method and the analyst's original multiple.
        $again = app(ResearchAnalyst::class)->priceScenarios($priced, $facts);
        $this->assertEquals([60, 'PB', 600.0], [$again[0]['value'], $again[0]['method'], $again[1]['multiple_asked']]);
    }

    public function test_when_gemini_web_search_is_out_of_allowance_gemini_answers_without_it(): void
    {
        config(['services.gemini.key' => 'gemini-test', 'services.groq.key' => 'groq-test']);
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*' => fn (Request $request) => isset($request['tools'])
            ? Http::response(['error' => ['message' => 'quota']], 429)
            : Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"industry": "growing"}']]]]]])]);

        $first = app(LlmRouter::class)->json('system', 'user', 2000, true);
        $second = app(LlmRouter::class)->json('system', 'user', 2000, true);

        $this->assertSame([['industry' => 'growing'], 'Google Gemini'], [$first['data'], $first['provider']]);
        $this->assertSame('Google Gemini', $second['provider']);
        // The exhausted search is not tried again on the next call.
        Http::assertSentCount(3);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'api.groq.com'));
    }

    public function test_when_gemini_is_out_of_allowance_groqs_larger_model_answers(): void
    {
        config(['services.gemini.key' => 'gemini-test', 'services.groq.key' => 'groq-test']);
        Http::preventStrayRequests();
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'quota']], 429),
            'api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => '{"answer": 42}']]]]),
        ]);

        $reply = app(LlmRouter::class)->json('system', 'user');

        $this->assertSame(['answer' => 42], $reply['data']);
        $this->assertSame('Groq openai/gpt-oss-120b', $reply['provider']);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'api.groq.com') && $request['model'] === 'openai/gpt-oss-120b');
    }
}
