<?php

namespace App\Console\Commands;

use App\Exceptions\InsightSourceException;
use App\Services\Insights\MutualFundStockMatcher;
use App\Services\Insights\StockDirectoryImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('stocks:sync-names')]
#[Description('Add missing listed stocks and fill blank names, ISINs and sectors from official lists (never overwrites curated values)')]
class SyncStockDirectoryCommand extends Command
{
    public function handle(StockDirectoryImporter $directory, MutualFundStockMatcher $matcher): int
    {
        try {
            $result = $directory->import();
        } catch (InsightSourceException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $linked = $matcher->linkUnlinked();
        $this->info("Exchange list has {$result['listed']} equities. Added {$result['created']} missing stocks; filled {$result['names_filled']} names, {$result['isins_filled']} ISINs and {$result['sectors_filled']} sectors; linked {$linked} fund holdings to stocks.");

        return self::SUCCESS;
    }
}
