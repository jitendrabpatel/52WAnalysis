<?php

namespace App\Console\Commands;

use App\Exceptions\InsightSourceException;
use App\Services\Insights\StockDirectoryImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('stocks:import-sectors {file : CSV with a Symbol column and an Industry (or Sector) column}')]
#[Description('Fill blank stock sectors from a CSV you supply (never overwrites a sector already set)')]
class ImportStockSectorsCommand extends Command
{
    public function handle(StockDirectoryImporter $directory): int
    {
        $path = (string) $this->argument('file');
        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Cannot read {$path}.");

            return self::FAILURE;
        }

        $csv = (string) file_get_contents($path);
        // Accept "Sector" as the heading too; the importer reads the Nifty "Industry" heading.
        $firstLine = strtok($csv, "\n");
        if (stripos($firstLine, 'industry') === false) {
            $csv = preg_replace('/\bsector\b/i', 'Industry', $firstLine, 1).substr($csv, strlen($firstLine));
        }

        try {
            $filled = $directory->importSectorsCsv($csv);
        } catch (InsightSourceException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Filled {$filled} blank sectors.");

        return self::SUCCESS;
    }
}
