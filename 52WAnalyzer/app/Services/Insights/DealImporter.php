<?php

namespace App\Services\Insights;

use App\Exceptions\InsightSourceException;
use App\Models\Stock;
use App\Models\StockEvent;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Imports NSE's daily bulk-deal and block-deal files (public CSV archives).
 *
 * Raw rows are noisy: many come from algorithmic trading firms that buy and
 * sell the same stock on the same day. Rows are therefore netted per
 * client/stock/day and tagged by client type, so only real net buying or
 * selling by institutions and large investors is treated as a signal.
 */
class DealImporter
{
    private const FILES = [
        StockEvent::SOURCE_BULK_DEAL => 'https://nsearchives.nseindia.com/content/equities/bulk.csv',
        StockEvent::SOURCE_BLOCK_DEAL => 'https://nsearchives.nseindia.com/content/equities/block.csv',
    ];

    /** Clients that trade for the exchange spread or intraday, not for conviction. */
    private const TRADING_FIRM_HINTS = [
        'ALPHAGREP', 'GRAVITON', 'QUADEYE', 'TOWER RESEARCH', 'JANE STREET', 'OPTIVER', 'IMC TRADING', 'NK SECURITIES',
        'MICROCURVES', 'RESEARCH CAPITAL', 'TRADING PRIVATE', 'TRADING LLP', 'SECURITIES PRIVATE', 'SECURITIES LLP',
        'DE SHAW', 'CITADEL', 'SQUAREPOINT', 'ALGO', 'QUANT', 'HRTI', 'NSE CLEARING', 'MARKET MAKER', 'PROPRIETARY',
        'ZETA', 'WINTERFELL', 'QUBE', 'BLUEFIN',
    ];

    private const INSTITUTION_HINTS = [
        'MUTUAL FUND', 'ASSET MANAGEMENT', 'INSURANCE', 'LIFE INSURANCE', 'PENSION', 'PROVIDENT', 'SOVEREIGN', 'GOVERNMENT',
        'GOLDMAN', 'MORGAN STANLEY', 'SOCIETE GENERALE', 'JPMORGAN', 'CITIGROUP', 'NOMURA', 'BNP', 'UBS', 'BLACKROCK',
        'VANGUARD', 'ODI', 'FPI', 'FUND', 'ADIA', 'ABU DHABI', 'NORGES', 'LIC ', 'LIFE INSURANCE CORPORATION', 'HDFC', 'SBI ',
        'ICICI PRUDENTIAL', 'KOTAK', 'NIPPON', 'AXIS', 'ALTERNATIVE INVESTMENT',
        '-FDI', '-FPI', 'MAURITIUS', 'SINGAPORE', 'CAYMAN', 'LUXEMBOURG', 'INVESTMENTS', 'INVESTMENT MANAGERS', 'ASSET', 'CAPITAL PARTNERS',
    ];

    /**
     * Download both files and store events for stocks we track.
     *
     * @return array{rows: int, events: int, skipped_unknown: int}
     *
     * @throws InsightSourceException
     */
    public function import(): array
    {
        $totals = ['rows' => 0, 'events' => 0, 'skipped_unknown' => 0];

        foreach (self::FILES as $source => $url) {
            $result = $this->importCsv($source, $this->download($url));
            foreach ($totals as $key => $_) {
                $totals[$key] += $result[$key];
            }
        }

        return $totals;
    }

    /**
     * @return array{rows: int, events: int, skipped_unknown: int}
     */
    public function importCsv(string $source, string $csv): array
    {
        $rows = $this->parse($csv);
        $stocks = Stock::query()->whereIn('symbol', array_unique(array_column($rows, 'symbol')))->get()->keyBy('symbol');

        // Net each client's day in each stock.
        $groups = [];
        foreach ($rows as $row) {
            $key = $row['date'].'|'.$row['symbol'].'|'.$row['client'];
            $groups[$key] ??= ['date' => $row['date'], 'symbol' => $row['symbol'], 'name' => $row['name'], 'client' => $row['client'], 'buy_qty' => 0.0, 'buy_value' => 0.0, 'sell_qty' => 0.0, 'sell_value' => 0.0];
            $side = $row['side'] === 'BUY' ? 'buy' : 'sell';
            $groups[$key][$side.'_qty'] += $row['quantity'];
            $groups[$key][$side.'_value'] += $row['quantity'] * $row['price'];
        }

        $events = [];
        $skipped = 0;
        foreach ($groups as $group) {
            $stock = $stocks->get($group['symbol']);
            if ($stock === null) {
                $skipped++;

                continue;
            }
            $events[] = $this->eventRow($source, $stock, $group);
        }

        foreach (array_chunk($events, 200) as $chunk) {
            StockEvent::query()->upsert($chunk, ['source', 'external_id'], ['headline', 'detail', 'sentiment', 'importance', 'sentiment_reason', 'meta', 'classified_by', 'updated_at']);
        }

        return ['rows' => count($rows), 'events' => count($events), 'skipped_unknown' => $skipped];
    }

    /**
     * @return array<string, mixed>
     */
    private function eventRow(string $source, Stock $stock, array $group): array
    {
        $buyQty = $group['buy_qty'];
        $sellQty = $group['sell_qty'];
        $netQty = $buyQty - $sellQty;
        $direction = $netQty > 0 ? 'BUY' : ($netQty < 0 ? 'SELL' : 'FLAT');
        $dominant = $netQty >= 0 ? 'buy' : 'sell';
        $avgPrice = $group[$dominant.'_qty'] > 0 ? $group[$dominant.'_value'] / $group[$dominant.'_qty'] : 0.0;
        $netValueCr = abs($netQty) * $avgPrice / 10_000_000;
        $grossValueCr = ($group['buy_value'] + $group['sell_value']) / 10_000_000;

        $larger = max($buyQty, $sellQty);
        $roundTrip = $buyQty > 0 && $sellQty > 0 && ($larger > 0 && min($buyQty, $sellQty) / $larger >= 0.8);
        $clientType = $this->clientType($group['client']);

        [$sentiment, $importance, $reason] = $this->score($direction, $clientType, $roundTrip, $netValueCr, $stock);

        $label = $source === StockEvent::SOURCE_BLOCK_DEAL ? 'Block deal' : 'Bulk deal';
        $headline = $roundTrip
            ? "{$label}: {$group['client']} bought and sold ".$this->shares(min($buyQty, $sellQty)).' shares the same day (no net position)'
            : "{$label}: {$group['client']} net ".($direction === 'BUY' ? 'bought' : 'sold').' '.$this->shares(abs($netQty)).' shares at about ₹'.number_format($avgPrice, 2).' (₹'.number_format($netValueCr, 2).' Cr)';

        return [
            'stock_id' => $stock->id,
            'sector' => null,
            'source' => $source,
            'category' => 'deal',
            'headline' => mb_substr($headline, 0, 500),
            'detail' => null,
            'url' => null,
            'publisher' => 'NSE',
            'event_date' => Carbon::parse($group['date'])->toDateString(),
            'published_at' => null,
            'sentiment' => $sentiment,
            'importance' => $importance,
            'sentiment_reason' => $reason,
            'classified_by' => 'rules',
            'meta' => json_encode([
                'client' => $group['client'],
                'client_type' => $clientType,
                'direction' => $direction,
                'net_quantity' => $netQty,
                'net_value_cr' => round($netValueCr, 2),
                'gross_value_cr' => round($grossValueCr, 2),
                'avg_price' => round($avgPrice, 2),
                'round_trip' => $roundTrip,
                'pct_of_market_cap' => $stock->market_cap_cr > 0 ? round($netValueCr / (float) $stock->market_cap_cr * 100, 3) : null,
            ]),
            'external_id' => sha1($source.'|'.$group['date'].'|'.$group['symbol'].'|'.$group['client']),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /**
     * @return array{0: int, 1: int, 2: string}
     */
    private function score(string $direction, string $clientType, bool $roundTrip, float $valueCr, Stock $stock): array
    {
        $size = match (true) {
            $valueCr >= 100 => 5,
            $valueCr >= 25 => 4,
            $valueCr >= 5 => 3,
            $valueCr >= 1 => 2,
            default => 1,
        };

        if ($roundTrip || $direction === 'FLAT') {
            return [0, 1, 'Bought and sold the same day: no net position, so no signal.'];
        }
        if ($clientType === 'trading_firm') {
            return [0, 1, 'Trading firms deal intraday for the spread, so this says little about conviction.'];
        }

        $verb = $direction === 'BUY' ? 'buying' : 'selling';
        $sign = $direction === 'BUY' ? 1 : -1;

        if ($clientType === 'institution') {
            return [$sign * ($valueCr >= 25 ? 2 : 1), max(2, $size), "Net {$verb} by an institution or large fund."];
        }

        return [$valueCr >= 5 ? $sign : 0, min($size, 4), "Net {$verb} by a large investor."];
    }

    public function clientType(string $client): string
    {
        $upper = mb_strtoupper($client);
        foreach (self::TRADING_FIRM_HINTS as $hint) {
            if (str_contains($upper, $hint)) {
                return 'trading_firm';
            }
        }
        foreach (self::INSTITUTION_HINTS as $hint) {
            if (str_contains($upper, $hint)) {
                return 'institution';
            }
        }

        return 'other';
    }

    /**
     * @return list<array{date: string, symbol: string, name: string, client: string, side: string, quantity: float, price: float}>
     */
    private function parse(string $csv): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
        $header = array_map(static fn (string $cell): string => mb_strtolower(trim($cell)), str_getcsv((string) array_shift($lines), ',', '"', '\\'));
        $index = array_flip($header);
        $required = ['date', 'symbol', 'client name', 'buy/sell', 'quantity traded'];
        foreach ($required as $column) {
            if (! isset($index[$column])) {
                throw new InsightSourceException('The deals file is not in the expected format.');
            }
        }
        $priceColumn = collect($header)->first(fn (string $name): bool => str_starts_with($name, 'trade price'));

        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, ',', '"', '\\');
            $quantity = (float) str_replace(',', '', (string) ($cells[$index['quantity traded']] ?? 0));
            $price = (float) str_replace(',', '', (string) ($cells[$index[$priceColumn]] ?? 0));
            $side = mb_strtoupper(trim((string) ($cells[$index['buy/sell']] ?? '')));
            $date = $this->parseDate((string) ($cells[$index['date']] ?? ''));
            if ($quantity <= 0 || $price <= 0 || ! in_array($side, ['BUY', 'SELL'], true) || $date === null) {
                continue;
            }

            $rows[] = [
                'date' => $date,
                'symbol' => mb_strtoupper(trim((string) ($cells[$index['symbol']] ?? ''))),
                'name' => trim((string) ($cells[$index['security name']] ?? '')),
                'client' => trim((string) ($cells[$index['client name']] ?? '')),
                'side' => $side,
                'quantity' => $quantity,
                'price' => $price,
            ];
        }

        return $rows;
    }

    private function parseDate(string $value): ?string
    {
        try {
            return Carbon::createFromFormat('d-M-Y', trim($value))->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function shares(float $quantity): string
    {
        return number_format($quantity);
    }

    /**
     * @throws InsightSourceException
     */
    private function download(string $url): string
    {
        try {
            $response = Http::timeout(20)->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; InvestingIQ/1.0)'])->get($url);
        } catch (ConnectionException) {
            throw new InsightSourceException('Could not reach the exchange deals file.');
        }

        if (! $response->successful() || ! str_contains($response->body(), 'Symbol')) {
            throw new InsightSourceException('The exchange deals file is not available right now.');
        }

        return $response->body();
    }
}
