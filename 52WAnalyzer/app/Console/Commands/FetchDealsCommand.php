<?php

namespace App\Console\Commands;

use App\Exceptions\InsightSourceException;
use App\Services\Insights\DealImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('insights:fetch-deals')]
#[Description("Download today's NSE bulk and block deals (the exchange files only hold the latest day, so run this daily)")]
class FetchDealsCommand extends Command
{
    public function handle(DealImporter $deals): int
    {
        try {
            $result = $deals->import();
        } catch (InsightSourceException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Read {$result['rows']} deal rows into {$result['events']} events ({$result['skipped_unknown']} for stocks we do not track).");

        return self::SUCCESS;
    }
}
