<?php

namespace App\Services;

use App\Models\DataArchive;
use Illuminate\Support\Facades\File;
use UnexpectedValueException;

class DataArchiveService
{
    /**
     * Store raw daily snapshot files on disk and register in data_archives table.
     */
    public function archiveDay(
        string $tradeDate,
        ?string $raw52whJson = null,
        ?string $rawVgJson = null,
        ?string $rawBhavcopyCsv = null,
        int $total52wh = 0,
        int $totalVg = 0,
        string $status = 'COMPLETE',
        ?string $notes = null
    ): DataArchive {
        $dateStamp = date_create($tradeDate)->format('Ymd');
        $dirPath = storage_path("app/archives/{$tradeDate}");

        if (! File::exists($dirPath)) {
            File::makeDirectory($dirPath, 0755, true);
        }

        $existingArchive = $this->findByDate($tradeDate);
        $file52wh = $existingArchive?->raw_file_52wh;
        if ($raw52whJson) {
            $file52wh = "archives/{$tradeDate}/52wh_{$dateStamp}.json";
            File::put(storage_path("app/{$file52wh}"), $raw52whJson);
        }

        $fileVg = $existingArchive?->raw_file_vg;
        if ($rawVgJson) {
            $fileVg = "archives/{$tradeDate}/volume_gainers_{$dateStamp}.json";
            File::put(storage_path("app/{$fileVg}"), $rawVgJson);
        }

        $fileBhav = $existingArchive?->raw_file_bhavcopy;
        if ($rawBhavcopyCsv) {
            $fileBhav = "archives/{$tradeDate}/bhavcopy_{$dateStamp}.csv";
            File::put(storage_path("app/{$fileBhav}"), $rawBhavcopyCsv);
        }

        $attributes = [
            'source' => 'NSE',
            'total_52wh' => $total52wh,
            'total_vg' => $totalVg,
            'status' => $status,
            'raw_file_52wh' => $file52wh,
            'raw_file_vg' => $fileVg,
            'raw_file_bhavcopy' => $fileBhav,
            'notes' => $notes,
        ];

        if ($existingArchive) {
            $existingArchive->fill($attributes)->save();

            return $existingArchive;
        }

        return DataArchive::create([
            'trade_date' => $tradeDate,
            ...$attributes,
        ]);
    }

    /**
     * Retrieve list of archives with pagination / ordering.
     */
    public function getArchives(int $limit = 60)
    {
        return DataArchive::orderBy('trade_date', 'desc')->paginate($limit);
    }

    /**
     * Find single archive by date.
     */
    public function findByDate(string $tradeDate): ?DataArchive
    {
        return DataArchive::whereDate('trade_date', $tradeDate)->first();
    }

    /**
     * Read raw archived content from disk.
     */
    public function getRawContent(string $tradeDate, string $type): ?string
    {
        $archive = $this->findByDate($tradeDate);
        if (! $archive) {
            return null;
        }

        $relPath = match ($type) {
            '52wh' => $archive->raw_file_52wh,
            'vg' => $archive->raw_file_vg,
            'bhavcopy' => $archive->raw_file_bhavcopy,
            default => null,
        };

        if ($relPath && File::exists(storage_path("app/{$relPath}"))) {
            return File::get(storage_path("app/{$relPath}"));
        }

        return null;
    }

    public function mergeSnapshotJson(?string $existingRaw, string $currentRaw): string
    {
        $currentPayload = json_decode($currentRaw, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($currentPayload) || ! isset($currentPayload['data']) || ! is_array($currentPayload['data'])) {
            throw new UnexpectedValueException('Snapshot JSON must contain a data array.');
        }

        $rowsBySymbol = [];
        $mergeRows = static function (array $rows, string $source) use (&$rowsBySymbol): void {
            foreach ($rows as $index => $row) {
                if (! is_array($row)) {
                    throw new UnexpectedValueException('Snapshot JSON contains a non-object row.');
                }

                $symbol = strtoupper(trim((string) ($row['symbol'] ?? '')));
                $key = $symbol !== '' ? $symbol : "__{$source}_{$index}";
                $rowsBySymbol[$key] = $row;
            }
        };

        if ($existingRaw !== null && $existingRaw !== '') {
            $existingPayload = json_decode($existingRaw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($existingPayload) || ! isset($existingPayload['data']) || ! is_array($existingPayload['data'])) {
                throw new UnexpectedValueException('Existing archive JSON must contain a data array.');
            }

            $mergeRows($existingPayload['data'], 'existing');
        }

        $mergeRows($currentPayload['data'], 'current');
        $currentPayload['data'] = array_values($rowsBySymbol);
        $currentPayload['count'] = count($currentPayload['data']);

        return json_encode(
            $currentPayload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }
}
