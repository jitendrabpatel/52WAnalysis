<?php

namespace App\Services\Insights;

/**
 * Keyword-based classifier. It is the safety net used when the language model
 * is unavailable, and it never invents anything: it only reports what the
 * headline's own words indicate.
 */
class HeadlineRules
{
    /**
     * Each rule: pattern, sentiment contribution, importance, category, explanation.
     *
     * @var list<array{0: string, 1: int, 2: int, 3: string, 4: string}>
     */
    private const RULES = [
        // Shareholder-friendly actions
        ['/\bbuy-?back\b/i', 1, 4, 'buyback', 'Share buyback'],
        ['/\b(bonus issue|bonus shares|stock split|share split)\b/i', 1, 3, 'dividend', 'Bonus or split'],
        ['/\b(special |interim |final )?dividend\b/i', 1, 3, 'dividend', 'Dividend announced'],
        // Business momentum
        ['/\b(bags?|wins?|secures?|receives?|lands?|gets?|bagged|won) .{0,40}\b(order|orders|contract|contracts|mandate)\b/i', 1, 4, 'order', 'Order or contract win'],
        ['/\border book\b.{0,30}\b(record|rises?|jumps?|at)\b/i', 1, 3, 'order', 'Healthy order book'],
        ['/\b(profit|net profit|pat|ebitda|revenue|sales)\b.{0,25}\b(jumps?|surges?|soars?|rises?|climbs?|grows?|up|doubles?|record)\b/i', 1, 4, 'results', 'Earnings growth'],
        ['/\b(beats?|tops?|ahead of) (street )?(estimates|expectations|forecasts)\b/i', 1, 4, 'results', 'Results beat estimates'],
        ['/\b(capacity expansion|new plant|commissions?|expands?|capex)\b/i', 1, 3, 'expansion', 'Expansion'],
        ['/\b(usfda|fda|cdsco|regulator)\b.{0,25}\b(approval|nod|clears?)\b/i', 1, 4, 'regulatory', 'Regulatory approval'],
        ['/\b(upgrade[sd]?|raises? target|target price (raised|hiked)|buy rating|outperform|overweight)\b/i', 1, 3, 'rating', 'Analyst upgrade'],
        ['/\b(hits?|touch(es)?|scales?) (a )?(fresh )?(52-week|record|all-time) high\b/i', 1, 2, 'general', 'Price at a high'],
        // Concerns
        ['/\b(profit|net profit|pat|ebitda|revenue|sales)\b.{0,25}\b(falls?|drops?|declines?|slumps?|plunges?|dips?|down|slides?|tumbles?)\b/i', -1, 4, 'results', 'Earnings decline'],
        ['/\b(net loss|loss widens|swings? to (a )?loss|turns? loss-?making)\b/i', -2, 4, 'results', 'Loss reported'],
        ['/\b(misses?|below|lags?) (street )?(estimates|expectations|forecasts)\b/i', -1, 4, 'results', 'Results miss estimates'],
        ['/\b(resigns?|resignation|steps? down|quits?|exits?)\b.{0,50}\b(ceo|cfo|md|managing director|chairman|auditor|cmd|coo)\b/i', -2, 5, 'management', 'Senior leadership exit'],
        ['/\b(ceo|cfo|md|managing director|chairman|auditor|cmd|coo)\b.{0,50}\b(resigns?|resignation|steps? down|quits?|exits?)\b/i', -2, 5, 'management', 'Senior leadership exit'],
        ['/\b(resign|resigns|resignation)\b/i', -1, 4, 'management', 'Resignation'],
        ['/\b(fraud|scam|forgery|embezzlement|money laundering)\b/i', -2, 5, 'regulatory', 'Fraud allegation'],
        ['/\b(sebi|rbi|ed|cbi|income tax)\b.{0,40}\b(probe|raid|raids|order|penalty|fine[sd]?|notice|ban|bars?|summons?)\b/i', -1, 4, 'regulatory', 'Regulatory action'],
        ['/\b(penalty|show[- ]cause notice|non-?compliance)\b/i', -1, 3, 'regulatory', 'Penalty or notice'],
        ['/\b(default[s]?|insolvency|bankruptcy|nclt|debt restructuring|rating (cut|downgrade))\b/i', -2, 5, 'regulatory', 'Credit stress'],
        ['/\b(downgrade[sd]?|cuts? target|target price (cut|lowered)|sell rating|underperform|underweight)\b/i', -1, 3, 'rating', 'Analyst downgrade'],
        ['/\b(qip|rights issue|preferential (issue|allotment)|fund[- ]?raise|raises? (rs|₹)|ipo of subsidiary|stake sale)\b/i', -1, 3, 'fundraise', 'Fundraise / possible dilution'],
        ['/\b(shares?|stock) (tumbles?|plunges?|crashes?|slumps?|sinks?|falls? sharply|hit)\b/i', -1, 2, 'general', 'Sharp price fall'],
        ['/\b(promoter|promoters)\b.{0,30}\b(sell|sells|sold|pledge|pledges|offload|offloads|stake sale)\b/i', -1, 4, 'management', 'Promoter selling or pledging'],
        ['/\b(promoter|promoters)\b.{0,30}\b(buy|buys|bought|acquires?|raises stake|increases stake)\b/i', 1, 4, 'management', 'Promoter buying'],
        // Neutral but important events
        ['/\b(q[1-4]|quarterly|quarter|half[- ]yearly|annual) results?\b/i', 0, 3, 'results', 'Results event'],
        ['/\b(board meeting|board to consider|record date)\b/i', 0, 3, 'results', 'Board meeting / record date'],
        ['/\b(acquisition|acquires?|merger|demerger|amalgamation|takeover|open offer)\b/i', 0, 4, 'deal', 'Corporate deal'],
    ];

    /**
     * @return array{sentiment: int, importance: int, category: string, reason: string}
     */
    public function classify(string $headline): array
    {
        $sentiment = 0;
        $importance = 2;
        $category = 'general';
        $reasons = [];
        $topImportance = 0;

        foreach (self::RULES as [$pattern, $score, $weight, $ruleCategory, $reason]) {
            if (! preg_match($pattern, $headline)) {
                continue;
            }

            $sentiment += $score;
            $importance = max($importance, $weight);
            $reasons[] = $reason;
            if ($weight > $topImportance) {
                $topImportance = $weight;
                $category = $ruleCategory;
            }
        }

        return [
            'sentiment' => max(-2, min(2, $sentiment)),
            'importance' => $importance,
            'category' => $category,
            'reason' => $reasons === [] ? 'No clear positive or negative signal in the headline.' : implode('; ', array_unique($reasons)).' (keyword match).',
        ];
    }
}
