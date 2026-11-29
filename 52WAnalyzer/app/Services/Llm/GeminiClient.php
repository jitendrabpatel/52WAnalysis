<?php

namespace App\Services\Llm;

use App\Exceptions\LlmException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Google Gemini over its REST API (no library needed). Returns parsed JSON, and when asked to search
 * the web (Google Search grounding) also the sources it used. Error messages never contain the key.
 */
class GeminiClient
{
    public function isConfigured(): bool
    {
        return filled(config('services.gemini.key'));
    }

    /**
     * @return array{data: array<string, mixed>, sources: array<int, array{title: string, url: string}>}
     *
     * @throws LlmException
     */
    public function json(string $system, string $user, int $maxTokens = 8192, bool $searchWeb = false): array
    {
        if (! $this->isConfigured()) {
            throw new LlmException('Gemini is not configured (GEMINI_API_KEY is missing).', true);
        }

        // JSON output mode cannot be combined with web search, so with search the model is asked to
        // reply with a JSON block that is extracted from its text.
        $body = [
            'systemInstruction' => ['parts' => [['text' => $system.($searchWeb ? ' Reply with one JSON object only, in a ```json code block.' : '')]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
            'generationConfig' => array_filter([
                'temperature' => 0.2,
                'maxOutputTokens' => $maxTokens,
                'responseMimeType' => $searchWeb ? null : 'application/json',
                'thinkingConfig' => ['thinkingBudget' => 1024],
            ]),
        ];
        if ($searchWeb) {
            $body['tools'] = [['google_search' => (object) []]];
        }

        try {
            $response = Http::timeout((int) config('services.gemini.timeout_seconds', 120))
                ->withHeaders(['x-goog-api-key' => (string) config('services.gemini.key')])
                ->acceptJson()
                ->post(rtrim((string) config('services.gemini.base_url'), '/').'/models/'.config('services.gemini.model').':generateContent', $body);
        } catch (ConnectionException) {
            throw new LlmException('Could not reach Gemini. Please try again shortly.', true);
        }

        if ($response->status() === 429) {
            throw new LlmException('Gemini is rate limited right now (free daily or per-minute allowance used up).', true);
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new LlmException('Gemini rejected the API key.', true);
        }
        if (! $response->successful()) {
            throw new LlmException('Gemini is temporarily unavailable.');
        }

        $text = implode('', array_map(fn ($part) => (string) ($part['text'] ?? ''), (array) $response->json('candidates.0.content.parts', [])));
        $data = $this->decode($text);
        if ($data === null) {
            throw new LlmException('Gemini returned an unreadable answer.');
        }

        $sources = [];
        foreach ((array) $response->json('candidates.0.groundingMetadata.groundingChunks', []) as $chunk) {
            $url = (string) ($chunk['web']['uri'] ?? '');
            if ($url !== '') {
                $sources[] = ['title' => (string) ($chunk['web']['title'] ?? parse_url($url, PHP_URL_HOST)), 'url' => $url];
            }
        }

        return ['data' => $data, 'sources' => array_slice($sources, 0, 12)];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $text): ?array
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $text, $match) === 1) {
            $text = $match[1];
        } elseif (($start = strpos($text, '{')) !== false && ($end = strrpos($text, '}')) !== false) {
            $text = substr($text, $start, $end - $start + 1);
        }
        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : null;
    }
}
