<?php

namespace App\Console\Commands;

use App\Services\DailyAnalysisService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use JsonException;
use RuntimeException;

#[Signature('archives:import-json {directory? : Directory containing date-named archive folders}')]
#[Description('Import downloaded 52-week-high and volume-gainer JSON archives')]
class ImportArchiveJsonCommand extends Command
{
    public function handle(DailyAnalysisService $dailyService): int
    {
        $directory = $this->argument('directory') ?: storage_path('app/archives');
        if (! is_dir($directory)) {
            $this->error("Archive directory not found: {$directory}");

            return self::FAILURE;
        }

        $dateDirectories = collect(File::directories($directory))
            ->filter(fn (string $path): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', basename($path)) === 1)
            ->sort()
            ->values();

        if ($dateDirectories->isEmpty()) {
            $this->error("No date-named archive folders found in {$directory}.");

            return self::FAILURE;
        }

        $importedDates = 0;
        $total52wh = 0;
        $totalVg = 0;

        foreach ($dateDirectories as $dateDirectory) {
            $tradeDate = basename($dateDirectory);
            $dateStamp = str_replace('-', '', $tradeDate);
            $file52wh = "{$dateDirectory}\\52wh_{$dateStamp}.json";
            $fileVg = "{$dateDirectory}\\volume_gainers_{$dateStamp}.json";

            if (! File::exists($file52wh) || ! File::exists($fileVg)) {
                throw new RuntimeException("Both 52WH and VG JSON files are required for {$tradeDate}.");
            }

            $raw52wh = File::get($file52wh);
            $rawVg = File::get($fileVg);
            $rows52wh = $this->decodeRows($raw52wh, $file52wh);
            $rowsVg = $this->decodeRows($rawVg, $fileVg);

            $result = $dailyService->importArchiveSnapshot(
                $tradeDate,
                $rows52wh,
                $raw52wh,
                $rowsVg,
                $rawVg
            );

            $importedDates++;
            $total52wh += $result['52wh_count'];
            $totalVg += $result['vg_count'];
        }

        $this->info("Imported {$importedDates} archive dates ({$total52wh} 52-week highs, {$totalVg} volume gainers).");

        return self::SUCCESS;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function decodeRows(string $contents, string $path): array
    {
        try {
            $payload = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Invalid JSON archive: {$path}", previous: $exception);
        }

        if (! is_array($payload) || ! isset($payload['data']) || ! is_array($payload['data'])) {
            throw new RuntimeException("Archive JSON must contain a data array: {$path}");
        }

        foreach ($payload['data'] as $row) {
            if (! is_array($row)) {
                throw new RuntimeException("Archive JSON contains a non-object row: {$path}");
            }
        }

        return array_values($payload['data']);
    }
}
