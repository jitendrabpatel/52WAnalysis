<?php

namespace Tests\Feature;

use App\Exceptions\LlmException;
use App\Services\Llm\GroqClient;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GroqClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.groq.key' => 'test-key-not-real', 'services.groq.model' => 'test-model', 'services.groq.max_retry_wait_seconds' => 0]);
        Http::preventStrayRequests();
    }

    private function completion(string $content): array
    {
        return ['choices' => [['message' => ['content' => $content]]]];
    }

    public function test_it_sends_a_deterministic_json_request_with_the_bearer_key_and_returns_parsed_json(): void
    {
        Http::fake(['api.groq.com/*' => Http::response($this->completion('{"sentiment": 2, "reason": "buyback"}'))]);

        $result = app(GroqClient::class)->chatJson('system prompt', 'user prompt');

        $this->assertSame(['sentiment' => 2, 'reason' => 'buyback'], $result);
        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://api.groq.com/openai/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer test-key-not-real')
                && $request['model'] === 'test-model'
                && $request['temperature'] === 0
                && $request['response_format'] === ['type' => 'json_object']
                && $request['messages'][0]['role'] === 'system'
                && $request['messages'][1]['content'] === 'user prompt';
        });
    }

    public function test_reasoning_effort_is_sent_when_configured_and_left_out_when_empty(): void
    {
        config(['services.groq.reasoning_effort' => 'low']);
        Http::fake(['api.groq.com/*' => Http::response($this->completion('{"ok": true}'))]);
        app(GroqClient::class)->chatJson('s', 'u');
        Http::assertSent(fn (Request $request): bool => $request['reasoning_effort'] === 'low');

        Http::swap(new Factory);
        Http::preventStrayRequests();
        config(['services.groq.reasoning_effort' => '']);
        Http::fake(['api.groq.com/*' => Http::response($this->completion('{"ok": true}'))]);
        app(GroqClient::class)->chatJson('s', 'u');
        Http::assertSent(fn (Request $request): bool => ! isset($request->data()['reasoning_effort']));
    }

    public function test_it_reports_a_missing_key_without_calling_the_api(): void
    {
        config(['services.groq.key' => null]);

        $this->assertFalse(app(GroqClient::class)->isConfigured());
        $this->expectException(LlmException::class);

        try {
            app(GroqClient::class)->chatJson('s', 'u');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_failures_become_safe_messages_that_never_leak_the_key_or_the_raw_response(): void
    {
        $cases = [
            [401, 'rejected the API key'],
            [429, 'rate limited'],
            [500, 'temporarily unavailable'],
            [404, 'temporarily unavailable'],
        ];

        foreach ($cases as [$status, $expected]) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['api.groq.com/*' => Http::response(['error' => ['message' => 'secret detail test-key-not-real']], $status)]);

            try {
                app(GroqClient::class)->chatJson('s', 'u');
                $this->fail("Expected an LlmException for status {$status}.");
            } catch (LlmException $exception) {
                $this->assertStringContainsString($expected, $exception->getMessage());
                $this->assertStringNotContainsString('test-key-not-real', $exception->getMessage());
                $this->assertStringNotContainsString('secret detail', $exception->getMessage());
            }
        }
    }

    public function test_a_rate_limit_is_retried_and_then_succeeds(): void
    {
        Http::fake(['api.groq.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'slow down']], 429, ['Retry-After' => '1'])
            ->push($this->completion('{"ok": true}'))]);

        $result = app(GroqClient::class)->chatJson('s', 'u');

        $this->assertSame(['ok' => true], $result);
        Http::assertSentCount(2);
    }

    public function test_a_persistent_rate_limit_gives_up_after_three_attempts(): void
    {
        Http::fake(['api.groq.com/*' => Http::response(['error' => ['message' => 'slow down']], 429)]);

        try {
            app(GroqClient::class)->chatJson('s', 'u');
            $this->fail('Expected an LlmException.');
        } catch (LlmException $exception) {
            $this->assertStringContainsString('rate limited', $exception->getMessage());
        }

        Http::assertSentCount(3);
    }

    public function test_an_answer_that_is_not_a_json_object_is_rejected(): void
    {
        Http::fake(['api.groq.com/*' => Http::response($this->completion('Sorry, I cannot help with that.'))]);

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('unreadable');
        app(GroqClient::class)->chatJson('s', 'u');
    }
}
