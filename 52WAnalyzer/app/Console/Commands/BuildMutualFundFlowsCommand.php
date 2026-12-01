<?php

namespace App\Console\Commands;

use App\Services\FundFlows\FundFlowBuilder;
use App\Services\FundFlows\FundFlowSignals;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('mutual-funds:build-flows')]
#[Description('Work out what every scheme bought and sold each month, for the Fund Flow Tracker page')]
class BuildMutualFundFlowsCommand extends Command
{
    public function handle(FundFlowBuilder $builder): int
    {
        ini_set('memory_limit', '1024M');

        $written = $builder->rebuild();
        if ($written === []) {
            $this->warn('Need at least two months of holdings to compare. Nothing built.');

            return self::SUCCESS;
        }

        foreach ($written as $month => $rows) {
            $this->line("{$month}: {$rows} scheme-stock flows");
        }
        // Warm the all-funds sector view: every stock's 360° report reads it.
        app(FundFlowSignals::class)->sectorShifts(3, null, false, [], 'in');
        $this->info('Fund flows rebuilt.');

        return self::SUCCESS;
    }
}
