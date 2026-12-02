<?php

namespace App\Services\Archives;

use Illuminate\Support\Carbon;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;
use Throwable;

/**
 * Reads an NSE 52-week-high or volume-gainer file (the JSON the NSE site serves, or the CSV / Excel
 * download of the same table) into the row format the daily import uses, so a missed day can be
 * added later. Column names are matched loosely ("%CHNG", "% Change", "pChange" all mean the same).
 */
class ArchiveFileParser
{
    public const TYPES = ['52wh' => '52-week highs', 'vg' => 'Volume gainers'];

    /** Normalised column name => the row key the importer expects. */
    private const HIGH_COLUMNS = [
        'symbol' => 'symbol', 'series' => 'series',
        'comapnyname' => 'comapnyName', 'companyname' => 'comapnyName', 'company' => 'comapnyName', 'security' => 'comapnyName', 'name' => 'comapnyName',
        'ltp' => 'ltp', 'lastprice' => 'ltp', 'last' => 'ltp', 'close' => 'ltp', 'closeprice' => 'ltp',
        // "CHNG" is the change in rupees, "%CHNG" the change in per cent.
        'pchange' => 'pChange', 'change%' => 'pChange', 'pchng' => 'pChange', 'percentchange' => 'pChange', '%chng' => 'pChange', '%change' => 'pChange',
        'change' => 'change', 'chng' => 'change',
        'new52whl' => 'new52WHL', 'new52wh' => 'new52WHL', 'new52whprice' => 'new52WHL', 'new52wkhigh' => 'new52WHL', '52wh' => 'new52WHL', '52weekhigh' => 'new52WHL', 'newhigh' => 'new52WHL', 'high' => 'new52WHL',
        'prev52whl' => 'prev52WHL', 'prevhigh' => 'prev52WHL', 'prev52wh' => 'prev52WHL', 'previoushigh' => 'prev52WHL', 'prev52wkhigh' => 'prev52WHL',
        'prevclose' => 'prevClose', 'previousclose' => 'prevClose',
        'prevhldate' => 'prevHLDate', 'prevhighdate' => 'prevHLDate', 'previoushighdate' => 'prevHLDate', 'prev52whdate' => 'prevHLDate',
    ];

    private const VOLUME_COLUMNS = [
        'symbol' => 'symbol', 'series' => 'series',
        'companyname' => 'companyName', 'comapnyname' => 'companyName', 'company' => 'companyName', 'security' => 'companyName', 'name' => 'companyName',
        'volume' => 'volume', 'volumeshares' => 'volume', 'tradedvolume' => 'volume', 'todaysvolume' => 'volume',
        'week1avgvolume' => 'week1AvgVolume', '1weekavgvolume' => 'week1AvgVolume', '1weekaveragevolume' => 'week1AvgVolume', '1wavgvolume' => 'week1AvgVolume',
        'week1volchange' => 'week1volChange', '1weekchange' => 'week1volChange', '1weekchangenooftimes' => 'week1volChange', '1weekvolchange' => 'week1volChange', '1wchange' => 'week1volChange',
        'week2avgvolume' => 'week2AvgVolume', '2weeksavgvolume' => 'week2AvgVolume', '2weekavgvolume' => 'week2AvgVolume', '2weeksaveragevolume' => 'week2AvgVolume',
        'week2volchange' => 'week2volChange', '2weekschange' => 'week2volChange', '2weekschangenooftimes' => 'week2volChange', '2weekchange' => 'week2volChange',
        'ltp' => 'ltp', 'lastprice' => 'ltp', 'close' => 'ltp',
        'pchange' => 'pChange', '%chng' => 'pChange', '%change' => 'pChange', 'pchng' => 'pChange', 'percentchange' => 'pChange',
        'turnover' => 'turnover', 'turnoverlakhs' => 'turnover', 'turnoverlacs' => 'turnover', 'turnovercr' => 'turnoverCrore', 'turnovercrores' => 'turnoverCrore',
    ];

    /**
     * @return array{type: string, rows: list<array<string, mixed>>, unreadable: int, file_date: ?string, raw: string}
     */
    public function parse(string $path, string $originalName, string $type): array
    {
        if (! array_key_exists($type, self::TYPES)) {
            throw new RuntimeException('Unknown file type.');
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $raw = (string) file_get_contents($path);
        [$records, $fileDate, $fromJson] = match ($extension) {
            'json', 'txt' => $this->jsonRecords($raw),
            'csv' => [$this->csvRecords($path), null, false],
            'xlsx' => [$this->xlsxRecords($path), null, false],
            default => throw new RuntimeException('Upload a .json, .csv or .xlsx file.'),
        };

        $rows = [];
        $unreadable = 0;
        foreach ($records as $record) {
            $row = $this->mapRow($record, $type, $fromJson);
            if ($row === null) {
                $unreadable++;

                continue;
            }
            $rows[$row['symbol']] = $row;
        }

        if ($rows === []) {
            throw new RuntimeException('No '.strtolower(self::TYPES[$type]).' rows were found. Check that this is the right file and that it has a SYMBOL column.');
        }

        return ['type' => $type, 'rows' => array_values($rows), 'unreadable' => $unreadable, 'file_date' => $fileDate, 'raw' => $raw];
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: ?string, 2: bool}
     */
    private function jsonRecords(string $raw): array
    {
        try {
            $payload = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RuntimeException('The file is not valid JSON.');
        }
        $records = is_array($payload) && isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : (is_array($payload) && array_is_list($payload) ? $payload : null);
        if ($records === null) {
            throw new RuntimeException('The JSON has no "data" list of stocks.');
        }

        $fileDate = null;
        if (is_array($payload) && is_string($payload['timestamp'] ?? null)) {
            try {
                $fileDate = Carbon::parse(str_replace('-', ' ', substr($payload['timestamp'], 0, 11)))->toDateString();
            } catch (Throwable) {
                $fileDate = null;
            }
        }

        return [array_values(array_filter($records, 'is_array')), $fileDate, true];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function csvRecords(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new RuntimeException('The file could not be opened.');
        }
        // NSE downloads start with a byte-order mark; left in, it keeps the quotes around "SYMBOL".
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }
        $rows = [];
        while (($cells = fgetcsv($handle, escape: '\\')) !== false) {
            $rows[] = $cells;
        }
        fclose($handle);

        return $this->withHeaders($rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function xlsxRecords(string $path): array
    {
        $reader = new XlsxReader;
        try {
            $reader->open($path);
            $rows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
                break;
            }
        } catch (Throwable) {
            throw new RuntimeException('The Excel file could not be read.');
        } finally {
            $reader->close();
        }

        return $this->withHeaders($rows);
    }

    /**
     * The first row that has a SYMBOL column is the header; rows after it become keyed records.
     *
     * @param  list<array<int, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function withHeaders(array $rows): array
    {
        $header = null;
        $records = [];
        foreach ($rows as $cells) {
            $cells = array_map(fn ($cell) => $cell instanceof \DateTimeInterface ? $cell->format('Y-m-d') : (is_string($cell) ? trim(preg_replace('/^\xEF\xBB\xBF/', '', $cell)) : $cell), $cells);
            if ($header === null) {
                if (in_array('symbol', array_map(fn ($cell) => $this->normalise((string) $cell), $cells), true)) {
                    $header = array_map(fn ($cell) => (string) $cell, $cells);
                }

                continue;
            }
            if (array_filter($cells, fn ($cell) => $cell !== null && $cell !== '') === []) {
                continue;
            }
            $record = [];
            foreach ($header as $index => $name) {
                $record[$name] = $cells[$index] ?? null;
            }
            $records[] = $record;
        }

        return $records;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>|null
     */
    private function mapRow(array $record, string $type, bool $fromJson): ?array
    {
        $columns = $type === '52wh' ? self::HIGH_COLUMNS : self::VOLUME_COLUMNS;
        $row = [];
        foreach ($record as $name => $value) {
            $key = $columns[$this->normalise((string) $name)] ?? null;
            if ($key !== null && ! array_key_exists($key, $row)) {
                $row[$key] = is_string($value) ? trim($value) : $value;
            }
        }

        $symbol = strtoupper(trim((string) ($row['symbol'] ?? '')));
        if ($symbol === '' || preg_match('/^[A-Z0-9&._-]+$/', $symbol) !== 1) {
            return null;
        }
        $row['symbol'] = $symbol;
        foreach (['ltp', 'pChange', 'change', 'new52WHL', 'prev52WHL', 'prevClose', 'week1AvgVolume', 'week1volChange', 'week2AvgVolume', 'week2volChange'] as $numeric) {
            if (array_key_exists($numeric, $row)) {
                $row[$numeric] = $this->number($row[$numeric]);
            }
        }

        if ($type === '52wh') {
            return ($row['ltp'] ?? null) > 0 || ($row['new52WHL'] ?? null) > 0 ? $row : null;
        }

        return $this->normaliseVolume($row, $fromJson);
    }

    /**
     * Shares and rupee-lakh turnover, whichever way the file wrote them. NSE's JSON gives today's
     * volume as text in lakhs ("7.16 L"); the average times the spurt multiple is exact, so it wins.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function normaliseVolume(array $row, bool $fromJson): ?array
    {
        $average = (float) ($row['week1AvgVolume'] ?? 0);
        $multiple = (float) ($row['week1volChange'] ?? 0);
        $shares = $average > 0 && $multiple > 0
            ? (int) round($average * $multiple)
            : $this->quantity($row['volume'] ?? null, $fromJson ? 100000 : 1);
        $ltp = (float) ($row['ltp'] ?? 0);

        $turnoverLakh = match (true) {
            $shares > 0 && $ltp > 0 => round($shares * $ltp / 100000, 2),
            isset($row['turnoverCrore']) => $this->number($row['turnoverCrore']) * 100,
            isset($row['turnover']) => $this->quantity($row['turnover'], 1, lakhs: true),
            default => null,
        };

        if (! ($shares > 0) && ! ($multiple > 0)) {
            return null;
        }

        unset($row['turnoverCrore']);

        return ['volume' => $shares ?: null, 'turnover' => $turnoverLakh] + $row;
    }

    /**
     * "7.16 L" => 716000; "4.29 K" => 4290; "1.2 Cr" => 12000000. A bare number is multiplied by
     * $bareFactor. With $lakhs the result is in lakhs instead ("38.68 Cr" => 3868).
     */
    private function quantity(mixed $value, float $bareFactor, bool $lakhs = false): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value * $bareFactor;
        }
        if (preg_match('/^\s*([\d.,]+)\s*(K|L|Lac|Lakh|Lakhs|Cr|Crore)?\s*$/i', (string) $value, $match) !== 1) {
            return null;
        }
        $number = (float) str_replace(',', '', $match[1]);
        $unit = strtoupper(substr($match[2] ?? '', 0, 1));
        $shares = match ($unit) {
            'K' => $number * 1000,
            'L' => $number * 100000,
            'C' => $number * 10000000,
            default => $number * $bareFactor,
        };

        return $lakhs ? ($unit === '' ? $number : round($shares / 100000, 2)) : $shares;
    }

    private function number(mixed $value): ?float
    {
        if ($value === null || $value === '' || $value === '-') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $clean = str_replace([',', '%', '₹', ' '], '', (string) $value);

        return is_numeric($clean) ? (float) $clean : null;
    }

    private function normalise(string $name): string
    {
        return strtolower(str_replace(['₹', '(', ')', '.', ' ', '_', '-', '/'], '', $name));
    }
}
