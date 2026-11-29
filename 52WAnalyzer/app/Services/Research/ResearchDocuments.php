<?php

namespace App\Services\Research;

use App\Exceptions\InsightSourceException;
use App\Exceptions\LlmException;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;

/**
 * Reads a company's latest annual report, its latest earnings-call transcript and one from about a
 * year earlier (to compare guidance with results), and keeps what was found per document. Each
 * document is read once; reports use whatever has been read so far.
 */
class ResearchDocuments
{
    public function __construct(
        private readonly ScreenerFundamentals $fundamentals,
        private readonly DocumentReader $reader,
        private readonly DocumentAnalyst $analyst,
    ) {}

    /**
     * The documents worth reading for a stock.
     *
     * @return array<string, array{title: string, url: string}>
     */
    public function plan(Stock $stock): array
    {
        $documents = $this->fundamentals->forStock($stock)['documents'] ?? [];
        $calls = [];
        foreach ($documents['concalls'] ?? [] as $call) {
            if (str_contains(strtolower($call['title'].' '.$call['url']), 'transcript')) {
                $calls[$call['url']] ??= $call;
            }
        }
        $calls = array_values($calls);

        return array_filter([
            'annual_report' => $documents['annual_reports'][0] ?? null,
            'call' => $calls[0] ?? null,
            // About four quarters back, so its guidance can be checked against results.
            'older_call' => count($calls) > 1 ? $calls[min(3, count($calls) - 1)] : null,
        ]);
    }

    /**
     * Whether any planned document still needs reading.
     */
    public function needsReading(Stock $stock): bool
    {
        if (! $this->analyst->isAvailable()) {
            return false;
        }
        foreach ($this->plan($stock) as $kind => $document) {
            $status = DB::table('research_documents')->where('stock_id', $stock->id)->where('url_hash', hash('sha256', $document['url']))->where('kind', $kind)->value('status');
            if (! in_array($status, ['done', 'failed'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mark the planned documents as waiting to be read (shown as progress on the report page).
     */
    public function queue(Stock $stock): void
    {
        foreach ($this->plan($stock) as $kind => $document) {
            DB::table('research_documents')->updateOrInsert(
                ['stock_id' => $stock->id, 'url_hash' => hash('sha256', $document['url']), 'kind' => $kind],
                ['url' => $document['url'], 'title' => mb_substr($document['title'], 0, 300), 'updated_at' => now(), 'created_at' => now()],
            );
            DB::table('research_documents')->where('stock_id', $stock->id)->where('url_hash', hash('sha256', $document['url']))->where('kind', $kind)
                ->whereNotIn('status', ['done'])->update(['status' => 'pending', 'error' => null]);
        }
    }

    /**
     * Read every planned document not read yet.
     */
    public function read(Stock $stock): void
    {
        $company = $stock->company_name ?: $stock->symbol;
        $fundamentals = $this->fundamentals->forStock($stock) ?? [];

        foreach ($this->plan($stock) as $kind => $document) {
            $where = ['stock_id' => $stock->id, 'url_hash' => hash('sha256', $document['url']), 'kind' => $kind];
            if (DB::table('research_documents')->where($where)->value('status') === 'done') {
                continue;
            }
            DB::table('research_documents')->updateOrInsert($where, ['url' => $document['url'], 'title' => mb_substr($document['title'], 0, 300), 'status' => 'reading', 'error' => null, 'updated_at' => now(), 'created_at' => now()]);

            try {
                $pages = $this->reader->pages($document['url']);
                $analysis = match ($kind) {
                    'annual_report' => $this->analyst->annualReport($this->reader, $pages, $company),
                    'call' => $this->analyst->callTranscript($this->reader, $pages, $company),
                    default => $this->analyst->guidanceCheck($this->reader, $pages, $company, $this->actuals($fundamentals)),
                };
                DB::table('research_documents')->where($where)->update(['status' => 'done', 'analysis' => json_encode($analysis, JSON_UNESCAPED_UNICODE), 'pages' => count($pages), 'analysed_at' => now(), 'updated_at' => now()]);
            } catch (InsightSourceException|LlmException $exception) {
                DB::table('research_documents')->where($where)->update(['status' => 'failed', 'error' => mb_substr($exception->getMessage(), 0, 300), 'updated_at' => now()]);
            }
        }
    }

    /**
     * What has been read for the current documents, by kind.
     *
     * @return array<string, array{title: string, url: string, analysis: array<string, mixed>}>
     */
    public function findings(Stock $stock): array
    {
        $findings = [];
        foreach ($this->plan($stock) as $kind => $document) {
            $row = DB::table('research_documents')->where('stock_id', $stock->id)->where('url_hash', hash('sha256', $document['url']))->where('kind', $kind)->where('status', 'done')->first(['analysis']);
            if ($row !== null) {
                $findings[$kind] = ['title' => $document['title'], 'url' => $document['url'], 'analysis' => json_decode((string) $row->analysis, true) ?: []];
            }
        }

        return $findings;
    }

    /**
     * Reading progress for the report page.
     *
     * @return array{total: int, done: int, reading: bool, failed: array<int, string>}
     */
    public function progress(Stock $stock): array
    {
        $rows = DB::table('research_documents')->where('stock_id', $stock->id)->whereIn('url_hash', array_map(fn ($d) => hash('sha256', $d['url']), $this->plan($stock)))->get(['kind', 'title', 'status', 'error']);

        return [
            'total' => $rows->count(),
            'done' => $rows->where('status', 'done')->count(),
            'reading' => $rows->contains(fn ($row) => in_array($row->status, ['pending', 'reading'], true)),
            'failed' => $rows->where('status', 'failed')->map(fn ($row) => $row->title.': '.$row->error)->values()->all(),
        ];
    }

    /**
     * Reported quarterly and yearly results, for checking older guidance.
     *
     * @return array<string, mixed>
     */
    private function actuals(array $fundamentals): array
    {
        $quarters = $fundamentals['quarters'] ?? ['periods' => [], 'rows' => []];
        $annual = $fundamentals['annual'] ?? ['periods' => [], 'rows' => []];
        // Label every period with its Indian financial-year name ("Dec 2025 = Q3 FY26"), so the model
        // can tell which results came after the call it is checking.
        $name = function (string $period): string {
            if (preg_match('/^([A-Z][a-z]{2}) (\d{4})/', trim($period), $match) !== 1) {
                return trim($period);
            }
            $month = (int) date('n', strtotime('1 '.$match[1].' 2000'));
            $year = (int) $match[2];
            $fiscalYear = $month >= 4 ? $year + 1 : $year;
            $quarter = intdiv(($month + 8) % 12, 3) + 1;

            return trim($period).' = Q'.$quarter.' FY'.substr((string) $fiscalYear, -2);
        };
        $pick = function (array $table, array $labels, int $last, bool $quarterly) use ($name): array {
            $out = [];
            $periods = array_slice($table['periods'], -$last);
            foreach ($labels as $label) {
                if (isset($table['rows'][$label])) {
                    $out[$label] = array_combine(array_map(fn (string $period) => $quarterly ? $name($period) : str_replace('Mar ', 'FY ending Mar ', $period), $periods), array_slice($table['rows'][$label], -$last));
                }
            }

            return $out;
        };

        return [
            'quarterly_results_oldest_first' => $pick($quarters, ['Sales', 'Revenue', 'YoY Sales growth', 'Operating Profit', 'OPM %', 'Net Profit'], 8, true),
            'yearly_results' => $pick($annual, ['Sales', 'Revenue', 'OPM %', 'Net Profit'], 3, false),
            'latest_reported_quarter' => $name((string) (end($quarters['periods']) ?: '')),
        ];
    }
}
