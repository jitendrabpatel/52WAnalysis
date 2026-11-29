<?php

namespace App\Services\Insights;

use App\Exceptions\InsightSourceException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Completes the stock directory from NSE's public equity list and Nifty
 * Indices' industry classification: adds listed stocks that are missing
 * (the directory was built from 52-week-high and volume lists, so many large
 * companies were absent), and fills blank names, ISINs and sectors.
 *
 * It only ever fills blanks: a name that differs from the bare symbol, or a
 * sector that is already set, is treated as curated and left alone.
 */
class StockDirectoryImporter
{
    private const EQUITY_LIST_URL = 'https://nsearchives.nseindia.com/content/equities/EQUITY_L.csv';

    private const SECTOR_LIST_URL = 'https://www.niftyindices.com/IndexConstituent/ind_niftytotalmarket_list.csv';

    /** Series that are ordinary tradable company shares. */
    private const COMPANY_SERIES = ['EQ', 'BE', 'BZ', 'SM', 'ST'];

    private const ISIN_PATTERN = '/^[A-Z]{2}[A-Z0-9]{9}[0-9]$/';

    /**
     * @return array{listed: int, created: int, names_filled: int, isins_filled: int, sectors_filled: int}
     *
     * @throws InsightSourceException
     */
    public function import(): array
    {
        $result = $this->importCsv($this->download(self::EQUITY_LIST_URL, 'SYMBOL', 'The exchange equity list')) + ['sectors_filled' => 0];

        // Every Nifty index file (broad, sectoral, thematic, strategy, SME) lists its companies'
        // official industry; together they classify far more stocks than any single list.
        $files = config('stock_sectors.files', []) ?: [basename(self::SECTOR_LIST_URL)];
        foreach ($files as $file) {
            try {
                $result['sectors_filled'] += $this->importSectorsCsv($this->download(config('stock_sectors.base_url', dirname(self::SECTOR_LIST_URL).'/').$file, 'Industry', 'The Nifty industry list'));
            } catch (InsightSourceException) {
                // Sectors are a bonus: the stocks, names and ISINs above are already saved.
            }
        }

        return $result;
    }

    /**
     * @return array{listed: int, created: int, names_filled: int, isins_filled: int}
     *
     * @throws InsightSourceException
     */
    public function importCsv(string $csv): array
    {
        $rows = $this->rows($csv, ['symbol', 'name of company', 'isin number']);

        $listed = [];
        foreach ($rows as $row) {
            $symbol = mb_strtoupper(trim($row['symbol']));
            if ($symbol !== '') {
                $listed[$symbol] = [
                    'name' => trim($row['name of company']),
                    'isin' => trim($row['isin number']),
                    'series' => mb_strtoupper(trim($row['series'] ?? 'EQ')),
                ];
            }
        }

        $created = $namesFilled = $isinsFilled = 0;
        DB::transaction(function () use ($listed, &$created, &$namesFilled, &$isinsFilled): void {
            $existing = DB::table('stocks')->whereIn('symbol', array_keys($listed))->get(['id', 'symbol', 'company_name', 'isin'])->keyBy('symbol');

            foreach ($listed as $symbol => $official) {
                $stock = $existing->get($symbol);

                if ($stock === null) {
                    if (in_array($official['series'], self::COMPANY_SERIES, true) && $official['name'] !== '') {
                        DB::table('stocks')->insert([
                            'symbol' => $symbol,
                            'company_name' => $official['name'],
                            'series' => $official['series'],
                            'asset_class' => 'EQUITY',
                            'is_active' => true,
                            'isin' => preg_match(self::ISIN_PATTERN, $official['isin']) ? $official['isin'] : null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $created++;
                    }

                    continue;
                }

                $updates = [];
                $nameIsPlaceholder = blank($stock->company_name) || mb_strtolower($stock->company_name) === mb_strtolower($stock->symbol);
                if ($nameIsPlaceholder && $official['name'] !== '') {
                    $updates['company_name'] = $official['name'];
                    $namesFilled++;
                }
                if (blank($stock->isin) && preg_match(self::ISIN_PATTERN, $official['isin'])) {
                    $updates['isin'] = $official['isin'];
                    $isinsFilled++;
                }
                if ($updates !== []) {
                    DB::table('stocks')->where('id', $stock->id)->update($updates + ['updated_at' => now()]);
                }
            }
        });

        return ['listed' => count($listed), 'created' => $created, 'names_filled' => $namesFilled, 'isins_filled' => $isinsFilled];
    }

    /**
     * Fill blank sectors from a Nifty Indices constituent file (Company Name, Industry, Symbol, ...).
     *
     * @throws InsightSourceException
     */
    public function importSectorsCsv(string $csv): int
    {
        $filled = 0;
        // Index files spell a few sectors differently ("Oil Gas & ..." vs "Oil, Gas & ..."): reuse the spelling already stored.
        $compact = fn (string $name): string => preg_replace('/[^a-z0-9]/', '', mb_strtolower($name)) ?? $name;
        $known = DB::table('stocks')->whereNotNull('sector')->where('sector', '!=', '')->distinct()->pluck('sector')
            ->mapWithKeys(fn (string $sector): array => [$compact($sector) => $sector])->all();

        foreach ($this->rows($csv, ['industry', 'symbol']) as $row) {
            $symbol = mb_strtoupper(trim($row['symbol']));
            $industry = trim($row['industry']);
            $industry = $known[$compact($industry)] ??= $industry;
            if ($symbol === '' || $industry === '') {
                continue;
            }

            $filled += DB::table('stocks')
                ->where('symbol', $symbol)
                ->where(fn ($query) => $query->whereNull('sector')->orWhere('sector', ''))
                ->update(['sector' => $industry, 'updated_at' => now()]);
        }

        return $filled;
    }

    /**
     * Parse a CSV into rows keyed by lower-cased, trimmed header names.
     *
     * @param  list<string>  $required
     * @return list<array<string, string>>
     *
     * @throws InsightSourceException
     */
    private function rows(string $csv, array $required): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
        $header = array_map(static fn (string $cell): string => mb_strtolower(trim($cell)), str_getcsv((string) array_shift($lines), ',', '"', '\\'));
        foreach ($required as $column) {
            if (! in_array($column, $header, true)) {
                throw new InsightSourceException('The stock list is not in the expected format.');
            }
        }

        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, ',', '"', '\\');
            $rows[] = array_combine($header, array_pad(array_map('strval', array_slice($cells, 0, count($header))), count($header), ''));
        }

        return $rows;
    }

    /**
     * @throws InsightSourceException
     */
    private function download(string $url, string $mustContain, string $what): string
    {
        try {
            $response = Http::timeout(30)->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; InvestingIQ/1.0)'])->get($url);
        } catch (ConnectionException) {
            throw new InsightSourceException("Could not reach {$what}.");
        }

        if (! $response->successful() || ! str_contains($response->body(), $mustContain)) {
            throw new InsightSourceException("{$what} is not available right now.");
        }

        return $response->body();
    }
}
