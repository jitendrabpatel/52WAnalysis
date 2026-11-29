<?php

namespace App\Services\Research;

use App\Exceptions\LlmException;
use App\Services\Llm\GroqClient;

/**
 * Turns passages from annual reports and call transcripts into structured findings with the
 * language model. The model may only use the text it is given; anything not stated is left out.
 *
 * Calls are spaced out to stay inside the API's per-minute token allowance (8,000 on the free
 * tier), and retried after a pause when the API says it is busy.
 */
class DocumentAnalyst
{
    private const RULES = 'You are a careful Indian equity research analyst reading company documents. '
        .'Use ONLY the document text provided. Quote numbers exactly as written, with units. '
        .'If something is not stated in the text, leave the field out or use an empty list; never guess or use outside knowledge. '
        .'Describe; do not give investment advice, ratings or price targets. Keep each item to one or two short sentences. Reply with JSON only.';

    private static ?float $lastCallAt = null;

    public function __construct(private readonly GroqClient $groq) {}

    public function isAvailable(): bool
    {
        return $this->groq->isConfigured();
    }

    /**
     * @param  array<int, string>  $pages
     * @return array<string, mixed>
     */
    public function annualReport(DocumentReader $reader, array $pages, string $company): array
    {
        $business = $this->ask(
            'From this annual report of '.$company.' (Management Discussion & Analysis and business pages), return JSON: '
            .'{"business_overview":"","segments":[{"name":"","detail":""}],"products":[""],"customers":"","geography":"","value_chain":"","'
            .'industry":{"size":"","growth":"","drivers":[""],"headwinds":[""],"regulation":""},"competitive_position":"","market_share_claims":[""],'
            .'"capacity_and_capex":[""],"strategy":[""],"chairman_or_md_message":[""],"risks":[""]}',
            $reader->passages($pages, 'business', 13000),
        );

        $governance = $this->ask(
            'From these annual report pages of '.$company.' (auditor\'s report, notes, corporate governance, shareholding), return JSON: '
            .'{"auditor":{"name":"","opinion":"","key_audit_matters":[""]},"related_party_transactions":{"finding":"","concern":"none|watch|flag"},'
            .'"contingent_liabilities":{"finding":"","concern":"none|watch|flag"},"promoter_pledge":{"finding":"","concern":"none|watch|flag"},'
            .'"auditor_remarks":{"finding":"","concern":"none|watch|flag"},"board_and_management":"","remuneration":"","litigation_or_penalties":[""]}. '
            .'Use concern "flag" only for a qualified opinion, large or rising pledges, material litigation or unusual related-party dealings; "watch" for anything worth monitoring.',
            // The auditor's report gets its own share, so related-party and liability notes cannot crowd it out.
            $reader->passages($pages, 'auditor', 3500).'

'.$reader->passages($pages, 'governance', 6500),
        );

        return ['business' => $business, 'governance' => $governance];
    }

    /**
     * @param  array<int, string>  $pages
     * @return array<string, mixed>
     */
    public function callTranscript(DocumentReader $reader, array $pages, string $company): array
    {
        $text = $reader->opening($pages, 10000)."\n\n--- Selected later passages ---\n".$reader->passages(array_slice($pages, 4), 'call', 4000);

        return $this->ask(
            'This is an earnings-call transcript of '.$company.'. Return JSON: {"period":"quarter and year discussed","highlights":[""],'
            .'"guidance":[{"metric":"","statement":"","timeframe":""}],"analyst_concerns":[""],"management_tone":"confident|cautious|mixed and one sentence why",'
            .'"hidden_signals":["things said in passing that matter"],"growth_triggers":[{"name":"","what":"","quantified_impact":"","timeline":"","conviction":"HIGH|MEDIUM|OPTIONALITY"}]}. '
            .'conviction: HIGH if already in order book, capex under way or policy in force; MEDIUM if guided but not contracted; OPTIONALITY otherwise.',
            $text,
        );
    }

    /**
     * Guidance given in an older call, checked against what was reported since.
     *
     * @param  array<int, string>  $pages
     * @param  array<string, mixed>  $actuals  reported figures since that call
     * @return array<string, mixed>
     */
    public function guidanceCheck(DocumentReader $reader, array $pages, string $company, array $actuals): array
    {
        $older = $reader->opening($pages, 6000)."\n\n".$reader->passages(array_slice($pages, 3), 'call', 3000);

        return $this->ask(
            'Below is an OLDER earnings-call transcript of '.$company.', followed by the results actually reported since (JSON). '
            .'List the specific forward-looking statements management made in that call and compare each with the results reported for the quarters AFTER that call. '
            .'Quarters are named in Indian financial years (April to March): "Dec 2025 = Q3 FY26". '
            .'Verdict rules: "Too early to tell" when the promised timeframe has not yet passed by the latest reported quarter, or the reported numbers cannot show it; '
            .'"Missed" only when the timeframe has passed and the results fall clearly short; "Partly delivered" when they fall somewhat short; "Delivered" when met. Return JSON: '
            .'{"call_period":"","checks":[{"promise":"what management said, quoted closely","actual":"what the reported numbers show, naming the quarters","verdict":"Delivered|Partly delivered|Missed|Too early to tell"}],"credibility":"one sentence"}. '
            .'Use only the transcript and the reported results given.',
            $older."\n\n--- Reported results since (₹ crore) ---\n".json_encode($actuals, JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function ask(string $task, string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->pace();
            try {
                $reply = $this->groq->chatJson(self::RULES, $task."\n\n--- Document text ---\n".$text, 1600);
                self::$lastCallAt = microtime(true);

                return $reply;
            } catch (LlmException $exception) {
                self::$lastCallAt = microtime(true);
                // Retry when the API is busy or briefly unavailable; give up on a bad key or a bad answer.
                $retryable = str_contains($exception->getMessage(), 'rate limited') || str_contains($exception->getMessage(), 'temporarily unavailable') || str_contains($exception->getMessage(), 'Could not reach');
                if ($attempt === 4 || ! $retryable) {
                    throw $exception;
                }
                $this->pause(45);
            }
        }

        return [];
    }

    /** Keep calls about 50 seconds apart: each uses most of a minute's token allowance. */
    private function pace(): void
    {
        if (self::$lastCallAt !== null) {
            $this->pause((int) ceil(50 - (microtime(true) - self::$lastCallAt)));
        }
    }

    private function pause(int $seconds): void
    {
        if ($seconds > 0 && ! app()->runningUnitTests()) {
            sleep($seconds);
        }
    }
}
