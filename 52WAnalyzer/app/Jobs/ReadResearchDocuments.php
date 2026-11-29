<?php

namespace App\Jobs;

use App\Models\Stock;
use App\Models\User;
use App\Services\Research\ResearchAnalyst;
use App\Services\Research\ResearchDocuments;
use App\Services\Research\ResearchReportBuilder;
use App\Services\Research\ResearchReports;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * The slow part of a research report, in the background: read the company's annual report and
 * call transcripts, run the AI analyst pass over all the facts, then regenerate the report.
 */
class ReadResearchDocuments implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public int $uniqueFor = 2400;

    public function __construct(public int $stockId, public ?int $userId = null) {}

    public function uniqueId(): string
    {
        return (string) $this->stockId;
    }

    public static function busyKey(int $stockId): string
    {
        return 'research.analysing.'.$stockId;
    }

    public function handle(ResearchDocuments $documents, ResearchAnalyst $analyst, ResearchReportBuilder $builder, ResearchReports $reports): void
    {
        $stock = Stock::query()->find($this->stockId);
        if ($stock === null) {
            Cache::forget(self::busyKey($this->stockId));

            return;
        }

        try {
            $documents->read($stock);
            if ($analyst->needsAnalysis($stock)) {
                $analyst->analyse($stock, $builder->analysisFacts($stock));
            }
            $reports->generate($stock, $this->userId ? User::query()->find($this->userId) : null);
        } finally {
            Cache::forget(self::busyKey($this->stockId));
        }
    }
}
