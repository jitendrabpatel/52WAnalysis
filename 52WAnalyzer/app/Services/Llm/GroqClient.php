<?php

namespace App\Services\Llm;

use App\Exceptions\LlmException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Minimal client for Groq's OpenAI-compatible chat API. It only ever returns
 * parsed JSON, and error messages never contain the API key or raw responses.
 */
class GroqClient
{
    public function isConfigured(): bool
    {
        return filled(config('services.groq.key'));
    }

    /**
     * Ask the model for a JSON object. Temperature is 0 so the same input
     * gives the same classification.
     *
     * @return array<string, mixed>
     *
     * @throws LlmException
     */
    public function chatJson(string $system, string $user, int $maxTokens = 1500, ?string $model = null, ?int $timeoutSeconds = null): array
    {
        if (! $this->isConfigured()) {
            throw new LlmException('The sentiment model is not configured (GROQ_API_KEY is missing).', true);
        }

        $attempts = 3;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = Http::withToken((string) config('services.groq.key'))
                    ->timeout($timeoutSeconds ?? (int) config('services.groq.timeout_seconds', 30))
                    ->acceptJson()
                    ->post(rtrim((string) config('services.groq.base_url'), '/').'/chat/completions', array_filter([
                        'model' => $model ?? config('services.groq.model'),
                        'temperature' => 0,
                        'max_tokens' => $maxTokens,
                        'reasoning_effort' => config('services.groq.reasoning_effort') ?: null,
                        'response_format' => ['type' => 'json_object'],
                        'messages' => [
                            ['role' => 'system', 'content' => $system],
                            ['role' => 'user', 'content' => $user],
                        ],
                    ], static fn (mixed $value): bool => $value !== null));
            } catch (ConnectionException) {
                throw new LlmException('Could not reach the sentiment model. Please try again shortly.', true);
            }

            // Rate limited: wait as long as Groq asks (within reason) and try again.
            if ($response->status() === 429 && $attempt < $attempts) {
                $wait = (int) ceil((float) $response->header('Retry-After') ?: 6 * $attempt);
                $limit = (int) config('services.groq.max_retry_wait_seconds', 20);
                sleep(min($wait, $limit));

                continue;
            }

            break;
        }

        if ($response->status() === 401) {
            throw new LlmException('The sentiment model rejected the API key.', true);
        }
        if ($response->status() === 429) {
            throw new LlmException('The sentiment model is rate limited right now. Please try again in a minute.', true);
        }
        if (! $response->successful()) {
            throw new LlmException('The sentiment model is temporarily unavailable.');
        }

        $decoded = json_decode((string) $response->json('choices.0.message.content'), true);
        if (! is_array($decoded)) {
            throw new LlmException('The sentiment model returned an unreadable answer.');
        }

        return $decoded;
    }
}
