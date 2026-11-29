<?php

namespace App\Services\Llm;

use App\Exceptions\LlmException;
use Illuminate\Support\Facades\Cache;

/**
 * Sends research tasks to the best free model available: Gemini first (fast, large context, web
 * search with sources), then Groq's larger model. Groq's free tier allows about 8,000 tokens a
 * minute, so Groq calls are spaced out; when Gemini is out of its allowance the work still finishes,
 * just more slowly.
 */
class LlmRouter
{
    /** Groq calls each use most of a minute's token allowance. */
    private const GROQ_SPACING_SECONDS = 55;

    private const SEARCH_EXHAUSTED_KEY = 'llm.gemini_search_exhausted';

    private static ?float $lastGroqCall = null;

    public function __construct(private readonly GeminiClient $gemini, private readonly GroqClient $groq) {}

    public function isAvailable(): bool
    {
        return $this->gemini->isConfigured() || $this->groq->isConfigured();
    }

    /**
     * @return array{data: array<string, mixed>, sources: array<int, array{title: string, url: string}>, provider: string}
     *
     * @throws LlmException when no model could answer
     */
    public function json(string $system, string $user, int $maxTokens = 3000, bool $searchWeb = false): array
    {
        $failure = null;
        if ($this->gemini->isConfigured()) {
            // Web search has its own, smaller free allowance (none on some keys). When it is used up,
            // Gemini still answers without search; the search is not retried for a few hours.
            $searchWeb = $searchWeb && ! Cache::has(self::SEARCH_EXHAUSTED_KEY);
            try {
                return $this->gemini->json($system, $user, max($maxTokens, 4096), $searchWeb) + ['provider' => 'Google Gemini'.($searchWeb ? ' with Google Search' : '')];
            } catch (LlmException $exception) {
                $failure = $exception;
            }
            if ($searchWeb && str_contains($failure->getMessage(), 'rate limited')) {
                Cache::put(self::SEARCH_EXHAUSTED_KEY, true, now()->addHours(6));
                try {
                    return $this->gemini->json($system, $user, max($maxTokens, 4096)) + ['provider' => 'Google Gemini'];
                } catch (LlmException $exception) {
                    $failure = $exception;
                }
            }
        }

        if (! $this->groq->isConfigured()) {
            throw $failure ?? new LlmException('No language model is configured (set GEMINI_API_KEY or GROQ_API_KEY).', true);
        }

        // Groq's free tier: keep prompts inside its per-minute allowance and retry when it is busy.
        $user = mb_substr($user, 0, 16000);
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->paceGroq();
            try {
                $data = $this->groq->chatJson($system, $user, min($maxTokens, 3000), (string) config('services.groq.research_model'), 90);
                self::$lastGroqCall = microtime(true);

                return ['data' => $data, 'sources' => [], 'provider' => 'Groq '.config('services.groq.research_model')];
            } catch (LlmException $exception) {
                self::$lastGroqCall = microtime(true);
                $retryable = str_contains($exception->getMessage(), 'rate limited') || str_contains($exception->getMessage(), 'temporarily unavailable') || str_contains($exception->getMessage(), 'Could not reach');
                if ($attempt === 4 || ! $retryable) {
                    throw $exception;
                }
            }
        }

        throw new LlmException('No language model could answer.');
    }

    private function paceGroq(): void
    {
        if (self::$lastGroqCall === null || app()->runningUnitTests()) {
            return;
        }
        $wait = (int) ceil(self::GROQ_SPACING_SECONDS - (microtime(true) - self::$lastGroqCall));
        if ($wait > 0) {
            sleep($wait);
        }
    }
}
