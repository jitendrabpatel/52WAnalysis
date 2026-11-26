<?php

namespace App\Services\Insights;

/**
 * Sorts an exchange filing by what it says it is about. Routine paperwork is
 * settled here and never sent to the language model; anything that could move
 * the share price is left unscored (sentiment null) for the model to judge.
 */
class AnnouncementRules
{
    /**
     * Subject pattern, category, importance, fixed sentiment (null = needs judging), reason.
     *
     * @var list<array{0: string, 1: string, 2: int, 3: int|null, 4: string}>
     */
    private const RULES = [
        // Pure paperwork that would otherwise trip the keyword rules below (e.g. "insider trading" window notices).
        ['/trading window|closure of trading|loss of share certificate|duplicate share/i', 'general', 1, 0, 'Routine filing.'],
        // Ownership changes
        ['/shareholding pattern/i', 'shareholding', 3, 0, 'Quarterly shareholding pattern filed; compare it with the previous quarter.'],
        ['/sast|substantial acquisition|regulation 29|regulation 31|encumbrance|pledge|invocation/i', 'shareholding', 4, null, ''],
        ['/insider|pit\)|disclosure of trades|promoter/i', 'shareholding', 3, null, ''],
        // Money events
        ['/buy-?back/i', 'buyback', 4, null, ''],
        ['/dividend|record date|bonus|stock split|sub-?division/i', 'dividend', 3, null, ''],
        ['/alteration of capital|fund ?raising|qip|rights issue|preferential|issue of securities|allotment|warrants|debenture|ncd|fccb/i', 'fundraise', 3, null, ''],
        // Business events
        ['/bagging|receiving of orders|order|contract|letter of award|loi|loa\b/i', 'order', 4, null, ''],
        ['/outcome of board meeting|financial results?|quarterly results|unaudited|audited results/i', 'results', 4, null, ''],
        ['/board meeting|intimation of board|prior intimation/i', 'board_meeting', 3, 0, 'A board meeting has been scheduled.'],
        ['/acquisition|amalgamation|merger|demerger|scheme of arrangement|takeover|open offer|joint venture|divest/i', 'deal', 4, null, ''],
        ['/change in directors|key managerial|resignation|appointment|cessation|auditor|chief executive|chief financial|managing director|company secretary/i', 'management', 4, null, ''],
        ['/credit rating|rating/i', 'rating', 3, null, ''],
        ['/penalty|fine|show[- ]cause|notice from|sebi order|adjudication|investigation|search and seizure|default|insolvency|nclt/i', 'regulatory', 4, null, ''],
        ['/press release|investor presentation|corporate presentation/i', 'general', 2, null, ''],
        // Routine paperwork: no signal. Checked last so specific subjects win.
        ['/trading window|closure of trading|loss of share certificate|duplicate share|reg(ulation)?\.? ?74|certificate under|compliance (certificate|report)|copy of newspaper|newspaper publication|analysts?\/(institutional )?investor meet|investor meet|con\. ?call|earnings call|transcript|schedule of|general updates?|clarification on|updates$/i', 'general', 1, 0, 'Routine filing.'],
    ];

    /**
     * Subjects that are about mutual-fund paperwork, not companies.
     */
    public function isNoise(string $text): bool
    {
        return (bool) preg_match('/declaration of nav|\bnav\b as on|net asset value|\bidcw\b|scheme information document|nfo\b/i', $text);
    }

    /**
     * @return array{category: string, importance: int, sentiment: int|null, reason: string}
     */
    public function classify(string $subject): array
    {
        foreach (self::RULES as [$pattern, $category, $importance, $sentiment, $reason]) {
            if (preg_match($pattern, $subject)) {
                return ['category' => $category, 'importance' => $importance, 'sentiment' => $sentiment, 'reason' => $reason];
            }
        }

        return ['category' => 'general', 'importance' => 2, 'sentiment' => null, 'reason' => ''];
    }
}
