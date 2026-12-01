<?php

namespace App\Console\Commands;

use App\Models\Stock;
use App\Services\Insights\MutualFundStockMatcher;
use App\Services\MutualFundTrendService;
use Carbon\Carbon;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

#[Signature('mutual-funds:import {directory : Directory containing monthly holdings CSV exports}')]
#[Description('Import monthly mutual-fund holdings CSV exports into the trend database')]
class ImportMutualFundHoldingsCommand extends Command
{
    public function handle(): int
    {
        $directory = $this->argument('directory');
        if (! is_dir($directory)) {
            $this->error("Mutual-fund export directory not found: {$directory}");

            return self::FAILURE;
        }

        $files = collect(File::allFiles($directory))
            ->filter(fn (\SplFileInfo $file): bool => $file->getExtension() === 'csv' && str_starts_with($file->getFilename(), 'holdings_')
            )
            ->sortBy(fn (\SplFileInfo $file): string => $file->getPathname())
            ->values();

        if ($files->isEmpty()) {
            $this->error("No holdings_*.csv exports found in {$directory}.");

            return self::FAILURE;
        }

        $stockIds = $this->stockIdMap();
        $totalImported = 0;

        foreach ($files as $file) {
            $imported = $this->importFile($file->getPathname(), $stockIds);
            $totalImported += $imported;
            $this->line("Imported {$imported} rows from {$file->getFilename()}.");
        }

        $this->info("Imported {$totalImported} mutual-fund holding rows from {$files->count()} monthly files.");

        $linked = app(MutualFundStockMatcher::class)->linkUnlinked();
        $this->line("Linked {$linked} more holding rows to stocks by official company name.");
        $this->call('mutual-funds:build-flows');
        $this->call('mutual-funds:warm-cache');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $stockIds
     */
    private function importFile(string $path, array $stockIds): int
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to read mutual-fund export: {$path}");
        }

        $imported = 0;
        $lineNumber = 1;
        $now = now();

        try {
            $headers = fgetcsv($handle, null, ',', '"', '');
            if ($headers === false) {
                throw new RuntimeException("Mutual-fund export is empty: {$path}");
            }

            $headers = array_map(
                static fn (string $header): string => trim(ltrim($header, "\xEF\xBB\xBF")),
                $headers
            );

            DB::transaction(function () use ($handle, $headers, $path, $stockIds, $now, &$imported, &$lineNumber): void {
                $pending = [];

                while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
                    $lineNumber++;
                    if (count($values) !== count($headers)) {
                        throw new RuntimeException("Unexpected column count at {$path}:{$lineNumber}");
                    }

                    if (count(array_filter($values, static fn (?string $value): bool => trim((string) $value) !== '')) === 0) {
                        continue;
                    }

                    $row = array_combine($headers, $values);
                    if ($row === false) {
                        throw new RuntimeException("Unable to parse CSV row at {$path}:{$lineNumber}");
                    }

                    $record = $this->makeRecord($row, $stockIds, $now, $path, $lineNumber);
                    $uniqueKey = implode("\x1f", [
                        $record['scheme_name'],
                        $record['stock_key'],
                        $record['holding_month'],
                    ]);

                    if (isset($pending[$uniqueKey])) {
                        $pending[$uniqueKey]['shares'] += $record['shares'];
                        $pending[$uniqueKey]['weight_pct'] += $record['weight_pct'];
                        $pending[$uniqueKey]['value_cr'] += $record['value_cr'];
                    } else {
                        $pending[$uniqueKey] = $record;
                    }

                    if (count($pending) >= 500) {
                        $imported += $this->upsertBatch($pending);
                        $pending = [];
                    }
                }

                if ($pending !== []) {
                    $imported += $this->upsertBatch($pending);
                }
            });
        } finally {
            fclose($handle);
        }

        return $imported;
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<string, int>  $stockIds
     * @return array<string, mixed>
     */
    private function makeRecord(
        array $row,
        array $stockIds,
        \Illuminate\Support\Carbon $now,
        string $path,
        int $lineNumber
    ): array {
        $schemeName = trim($row['scheme_name'] ?? '');
        $stockName = trim($row['stock_name'] ?? '');
        $monthLabel = trim($row['month_label'] ?? '');
        if ($schemeName === '' || $stockName === '' || $monthLabel === '') {
            throw new RuntimeException("Missing scheme, stock, or month value at {$path}:{$lineNumber}");
        }

        try {
            $holdingMonth = Carbon::createFromFormat('!M-y', $monthLabel);
        } catch (\InvalidArgumentException $exception) {
            throw new RuntimeException("Invalid month label at {$path}:{$lineNumber}", previous: $exception);
        }

        if ($holdingMonth === false) {
            throw new RuntimeException("Invalid month label at {$path}:{$lineNumber}");
        }

        $fincode = trim($row['fincode'] ?? '');
        $normalizedName = $this->normalizeStockName($stockName);

        return [
            'scheme_code' => is_numeric($row['schemecode'] ?? null) ? (int) $row['schemecode'] : null,
            'scheme_name' => $schemeName,
            'category' => trim($row['category'] ?? '') ?: 'Other',
            'amc' => trim($row['amc'] ?? '') ?: null,
            'fincode' => $fincode !== '' && $fincode !== '0' ? $fincode : null,
            'stock_id' => $stockIds[$normalizedName] ?? null,
            'stock_key' => $fincode !== '' && $fincode !== '0' ? "FC:{$fincode}" : "NAME:{$normalizedName}",
            'stock_name' => $stockName,
            'month_label' => $monthLabel,
            'holding_month' => $holdingMonth->startOfMonth()->toDateString(),
            'shares' => max(0, (int) $this->numericValue($row['shares'] ?? 0)),
            'weight_pct' => $this->numericValue($row['weight_pct'] ?? 0),
            'value_cr' => $this->numericValue($row['value_cr'] ?? 0),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $records
     */
    private function upsertBatch(array $records): int
    {
        $values = array_values($records);
        MutualFundTrendService::flushFacetCache();
        DB::table('mutual_fund_holdings')->upsert(
            $values,
            ['scheme_name', 'stock_key', 'holding_month'],
            [
                'scheme_code',
                'category',
                'amc',
                'fincode',
                'stock_id',
                'stock_name',
                'month_label',
                'shares',
                'weight_pct',
                'value_cr',
                'updated_at',
            ]
        );

        return count($values);
    }

    /**
     * @return array<string, int>
     */
    private function stockIdMap(): array
    {
        $stockIds = [];

        foreach (Stock::query()->get(['id', 'symbol', 'company_name']) as $stock) {
            foreach ([$stock->symbol, $stock->company_name] as $name) {
                if (! is_string($name) || trim($name) === '') {
                    continue;
                }

                $normalized = $this->normalizeStockName($name);
                $stockIds[$normalized] ??= (int) $stock->id;
            }
        }

        return $stockIds;
    }

    private function normalizeStockName(string $name): string
    {
        $normalized = Str::of($name)
            ->lower()
            ->replaceMatches('/[^a-z0-9]/u', '')
            ->toString();

        return preg_replace('/(limited|ltd)$/', '', $normalized) ?? $normalized;
    }

    private function numericValue(string|int|float|null $value): float
    {
        if ($value === null || trim((string) $value) === '') {
            return 0.0;
        }

        $normalized = str_replace(',', '', trim((string) $value));
        if (! is_numeric($normalized)) {
            throw new RuntimeException("Invalid numeric value in mutual-fund CSV: {$value}");
        }

        return (float) $normalized;
    }
}
