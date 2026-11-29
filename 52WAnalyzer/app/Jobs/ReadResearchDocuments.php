<?php

namespace App\Jobs;

use App\Models\Stock;
use App\Models\User;
use App\Services\Research\ResearchDocuments;
use App\Services\Research\ResearchReports;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads a company's annual report and call transcripts in the background (a few minutes, paced to
 * the language model's per-minute allowance), then regenerates its research report with what was
 * found.
 */
class ReadResearchDocuments implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1200;

    public int $tries = 1;

    public int $uniqueFor = 1800;

    public function __construct(public int $stockId, public ?int $userId = null) {}

    public function uniqueId(): string
    {
        return (string) $this->stockId;
    }

    public function handle(ResearchDocuments $documents, ResearchReports $reports): void
    {
        $stock = Stock::query()->find($this->stockId);
        if ($stock === null) {
            return;
        }

        $documents->read($stock);
        $reports->generate($stock, $this->userId ? User::query()->find($this->userId) : null);
    }
}
