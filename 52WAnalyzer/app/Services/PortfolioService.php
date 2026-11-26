<?php

namespace App\Services;

use App\Models\Daily52wHigh;
use App\Models\DailyVolumeGainer;
use App\Models\OhlcvBar;
use App\Models\Portfolio;
use App\Models\PortfolioTransaction;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PortfolioService
{
    private const MAX_CSV_ROWS = 2000;

    /**
     * @param  array<string, mixed>  $input
     */
    public function recordTransaction(Portfolio $portfolio, array $input): PortfolioTransaction
    {
        return DB::transaction(function () use ($portfolio, $input): PortfolioTransaction {
            $lockedPortfolio = Portfolio::query()
                ->whereKey($portfolio->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $attributes = $this->transactionAttributes($lockedPortfolio, $input);

            if ($attributes['external_id'] !== null && $lockedPortfolio->transactions()
                ->where('external_id', $attributes['external_id'])
                ->exists()) {
                throw ValidationException::withMessages([
                    'external_id' => 'This transaction ID is already recorded in this portfolio.',
                ]);
            }

            $this->assertLedgerValid($lockedPortfolio, [$attributes]);

            return $lockedPortfolio->transactions()->create($attributes);
        });
    }

    /**
     * @return array{imported: int, skipped: int}
     */
    public function importTransactions(Portfolio $portfolio, UploadedFile $file): array
    {
        $path = $file->getRealPath();
        if ($path === false) {
            throw new RuntimeException('Unable to resolve the uploaded portfolio CSV path.');
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read the uploaded portfolio CSV.');
        }

        $rows = [];
        $lineNumber = 1;
        $fileHash = hash_file('sha256', $path);
        if ($fileHash === false) {
            fclose($handle);

            throw new RuntimeException('Unable to fingerprint the uploaded portfolio CSV.');
        }

        try {
            $headers = fgetcsv($handle, null, ',', '"', '');
            if ($headers === false) {
                throw ValidationException::withMessages([
                    'file' => 'The uploaded portfolio CSV is empty.',
                ]);
            }

            $headers = array_map(
                static fn (string $header): string => mb_strtolower(trim(ltrim($header, "\xEF\xBB\xBF"))),
                $headers
            );
            if (count(array_unique($headers)) !== count($headers)) {
                throw ValidationException::withMessages([
                    'file' => 'The CSV header contains duplicate column names.',
                ]);
            }

            $missingHeaders = array_diff(['date', 'action', 'asset_type'], $headers);
            if ($missingHeaders !== []) {
                throw ValidationException::withMessages([
                    'file' => 'The CSV must include date, action, and asset_type columns.',
                ]);
            }

            while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $lineNumber++;
                if (count(array_filter($values, static fn (?string $value): bool => trim((string) $value) !== '')) === 0) {
                    continue;
                }

                if ($lineNumber > self::MAX_CSV_ROWS + 1) {
                    throw ValidationException::withMessages([
                        'file' => 'A CSV import can contain at most '.self::MAX_CSV_ROWS.' transactions.',
                    ]);
                }

                if (count($values) !== count($headers)) {
                    throw ValidationException::withMessages([
                        'file' => "CSV row {$lineNumber} has a different number of values than the header.",
                    ]);
                }

                $row = array_combine($headers, array_map('trim', $values));
                if ($row === false) {
                    throw ValidationException::withMessages([
                        'file' => "Unable to parse CSV row {$lineNumber}.",
                    ]);
                }

                try {
                    $input = $this->validateCsvRow($row);
                    $attributes = $this->transactionAttributes($portfolio, $input);
                } catch (ValidationException $exception) {
                    $message = (string) collect($exception->errors())->flatten()->first();
                    throw ValidationException::withMessages([
                        'file' => str_contains($message, 'CSV row ')
                            ? $message
                            : "CSV row {$lineNumber}: {$message}",
                    ]);
                }

                $attributes['external_id'] ??= 'CSV-'.substr(hash('sha256', $fileHash.':'.$lineNumber), 0, 60);
                $attributes['_line'] = $lineNumber;
                $rows[] = $attributes;
            }
        } finally {
            fclose($handle);
        }

        if ($rows === []) {
            throw ValidationException::withMessages([
                'file' => 'The portfolio CSV does not contain any transactions.',
            ]);
        }

        return DB::transaction(function () use ($portfolio, $rows): array {
            $lockedPortfolio = Portfolio::query()
                ->whereKey($portfolio->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $externalIds = array_column($rows, 'external_id');
            $existingExternalIds = $lockedPortfolio->transactions()
                ->whereIn('external_id', $externalIds)
                ->pluck('external_id')
                ->flip();
            $seenExternalIds = [];
            $pending = [];
            $skipped = 0;

            foreach ($rows as $row) {
                $lineNumber = $row['_line'];
                unset($row['_line']);
                $externalId = $row['external_id'];

                if (isset($seenExternalIds[$externalId]) || $existingExternalIds->has($externalId)) {
                    $skipped++;

                    continue;
                }

                $seenExternalIds[$externalId] = true;
                $row['_line'] = $lineNumber;
                $pending[] = $row;
            }

            if ($pending === []) {
                return ['imported' => 0, 'skipped' => $skipped];
            }

            try {
                $this->assertLedgerValid($lockedPortfolio, $pending);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages([
                    'file' => collect($exception->errors())->flatten()->first(),
                ]);
            }

            $now = now();
            $insertRows = array_map(static function (array $row) use ($lockedPortfolio, $now): array {
                unset($row['_line']);

                return [
                    ...$row,
                    'portfolio_id' => $lockedPortfolio->getKey(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }, $pending);

            foreach (array_chunk($insertRows, 500) as $chunk) {
                DB::table('portfolio_transactions')->insert($chunk);
            }

            return ['imported' => count($pending), 'skipped' => $skipped];
        });
    }

    public function importPrices(Portfolio $portfolio, User $user, UploadedFile $file): int
    {
        $path = $file->getRealPath();
        if ($path === false) {
            throw new RuntimeException('Unable to resolve the uploaded price CSV path.');
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read the uploaded price CSV.');
        }

        $rows = [];
        $lineNumber = 1;

        try {
            $headers = fgetcsv($handle, null, ',', '"', '');
            if ($headers === false) {
                throw ValidationException::withMessages([
                    'file' => 'The uploaded price CSV is empty.',
                ]);
            }

            $headers = array_map(
                static fn (string $header): string => mb_strtolower(trim(ltrim($header, "\xEF\xBB\xBF"))),
                $headers
            );
            if (count(array_unique($headers)) !== count($headers)) {
                throw ValidationException::withMessages([
                    'file' => 'The price CSV header contains duplicate column names.',
                ]);
            }

            if (array_diff(['asset_type', 'price', 'price_date'], $headers) !== []) {
                throw ValidationException::withMessages([
                    'file' => 'The price CSV must include asset_type, price, and price_date columns.',
                ]);
            }

            while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $lineNumber++;
                if (count(array_filter($values, static fn (?string $value): bool => trim((string) $value) !== '')) === 0) {
                    continue;
                }

                if ($lineNumber > self::MAX_CSV_ROWS + 1) {
                    throw ValidationException::withMessages([
                        'file' => 'A price import can contain at most '.self::MAX_CSV_ROWS.' rows.',
                    ]);
                }

                if (count($values) !== count($headers)) {
                    throw ValidationException::withMessages([
                        'file' => "Price CSV row {$lineNumber} has a different number of values than the header.",
                    ]);
                }

                $row = array_combine($headers, array_map('trim', $values));
                if ($row === false) {
                    throw ValidationException::withMessages([
                        'file' => "Unable to parse price CSV row {$lineNumber}.",
                    ]);
                }

                $assetType = mb_strtoupper(trim((string) ($row['asset_type'] ?? '')));
                $validated = Validator::make(
                    [
                        'asset_type' => $assetType,
                        'symbol' => $row['symbol'] ?? null,
                        'scheme_code' => $row['scheme_code'] ?? null,
                        'scheme_name' => $row['scheme_name'] ?? null,
                        'price' => $row['price'] ?? null,
                        'price_date' => $row['price_date'] ?? null,
                    ],
                    [
                        'asset_type' => ['required', Rule::in(['EQUITY', 'MUTUAL_FUND'])],
                        'symbol' => [Rule::requiredIf($assetType === 'EQUITY'), 'nullable', 'string', 'max:30'],
                        'scheme_code' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
                        'scheme_name' => [Rule::requiredIf($assetType === 'MUTUAL_FUND'), 'nullable', 'string', 'max:255'],
                        'price' => ['required', 'numeric', 'gt:0'],
                        'price_date' => ['required', 'date', 'before_or_equal:today'],
                    ]
                )->validate();

                if ($assetType === 'EQUITY') {
                    $symbol = mb_strtoupper(trim((string) $validated['symbol']));
                    $stock = Stock::query()->where('symbol', $symbol)->first();
                    if (! $stock) {
                        throw ValidationException::withMessages([
                            'file' => "Price CSV row {$lineNumber} contains a symbol that is not in the stock database.",
                        ]);
                    }

                    $instrumentKey = 'STOCK:'.$stock->getKey();
                    $instrumentName = $stock->company_name ?: $stock->symbol;
                } else {
                    $schemeName = trim((string) $validated['scheme_name']);
                    $schemeCode = isset($validated['scheme_code']) && $validated['scheme_code'] !== ''
                        ? (int) $validated['scheme_code']
                        : null;
                    $instrumentKey = $schemeCode !== null
                        ? 'MF:CODE:'.$schemeCode
                        : 'MF:NAME:'.sha1(mb_strtolower($schemeName));
                    $instrumentName = $schemeName;
                }

                $assetKey = $assetType.':'.$instrumentKey;
                if (isset($rows[$assetKey])) {
                    throw ValidationException::withMessages([
                        'file' => "Price CSV row {$lineNumber} repeats an asset already listed in this file.",
                    ]);
                }

                $rows[$assetKey] = [
                    'asset_type' => $assetType,
                    'instrument_key' => $instrumentKey,
                    'instrument_name' => $instrumentName,
                    'price' => $validated['price'],
                    'price_date' => $validated['price_date'],
                ];
            }
        } finally {
            fclose($handle);
        }

        if ($rows === []) {
            throw ValidationException::withMessages([
                'file' => 'The price CSV does not contain any price rows.',
            ]);
        }

        return DB::transaction(function () use ($portfolio, $user, $rows): int {
            $lockedPortfolio = Portfolio::query()
                ->whereKey($portfolio->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $heldAssets = $lockedPortfolio->transactions()
                ->select('asset_type', 'instrument_key')
                ->selectRaw("SUM(CASE WHEN transaction_type = 'BUY' THEN quantity WHEN transaction_type = 'SELL' THEN -quantity ELSE 0 END) AS units")
                ->groupBy('asset_type', 'instrument_key')
                ->havingRaw("SUM(CASE WHEN transaction_type = 'BUY' THEN quantity WHEN transaction_type = 'SELL' THEN -quantity ELSE 0 END) > 0.000001")
                ->get()
                ->mapWithKeys(static fn (PortfolioTransaction $transaction): array => [
                    $transaction->asset_type.':'.$transaction->instrument_key => true,
                ]);

            foreach ($rows as $assetKey => $row) {
                if (! $heldAssets->has($assetKey)) {
                    throw ValidationException::withMessages([
                        'file' => "Price provided for an asset not currently held in this portfolio: {$row['instrument_name']}.",
                    ]);
                }
            }

            $now = now();
            $records = array_map(static fn (array $row): array => [
                ...$row,
                'user_id' => $user->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ], array_values($rows));

            DB::table('portfolio_asset_prices')->upsert(
                $records,
                ['user_id', 'asset_type', 'instrument_key'],
                ['instrument_name', 'price', 'price_date', 'updated_at']
            );

            return count($records);
        });
    }

    public function deleteTransaction(Portfolio $portfolio, PortfolioTransaction $transaction): void
    {
        DB::transaction(function () use ($portfolio, $transaction): void {
            $lockedPortfolio = Portfolio::query()
                ->whereKey($portfolio->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $ownedTransaction = $lockedPortfolio->transactions()
                ->whereKey($transaction->getKey())
                ->firstOrFail();
            $remaining = $lockedPortfolio->transactions()
                ->where('instrument_key', $ownedTransaction->instrument_key)
                ->where('id', '!=', $ownedTransaction->getKey())
                ->get();

            $this->assertRowsValid($remaining->map(static fn (PortfolioTransaction $row): array => [
                'transaction_date' => $row->transaction_date->toDateString(),
                'transaction_type' => $row->transaction_type,
                'quantity' => $row->quantity,
                'sequence' => (int) $row->id,
            ])->all());
            $ownedTransaction->delete();
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function transactionAttributes(Portfolio $portfolio, array $input): array
    {
        $assetType = $input['asset_type'];
        if ($portfolio->portfolio_type !== 'MIXED' && $portfolio->portfolio_type !== $assetType) {
            throw ValidationException::withMessages([
                'asset_type' => 'This portfolio only accepts '.($portfolio->portfolio_type === 'EQUITY' ? 'equity' : 'mutual-fund').' transactions.',
            ]);
        }

        $stockId = null;
        $symbol = null;
        $schemeCode = null;
        if ($assetType === 'EQUITY') {
            $symbol = mb_strtoupper(trim((string) ($input['symbol'] ?? '')));
            $stock = Stock::query()->where('symbol', $symbol)->first();
            if (! $stock) {
                throw ValidationException::withMessages([
                    'symbol' => 'Choose a stock symbol that exists in the stock database.',
                ]);
            }

            $stockId = $stock->getKey();
            $instrumentKey = 'STOCK:'.$stockId;
            $instrumentName = $stock->company_name ?: $stock->symbol;
        } else {
            $instrumentName = trim((string) ($input['scheme_name'] ?? ''));
            if ($instrumentName === '') {
                throw ValidationException::withMessages([
                    'scheme_name' => 'Enter a mutual-fund scheme name.',
                ]);
            }

            $schemeCode = isset($input['scheme_code']) && $input['scheme_code'] !== ''
                ? (int) $input['scheme_code']
                : null;
            $instrumentKey = $schemeCode !== null
                ? 'MF:CODE:'.$schemeCode
                : 'MF:NAME:'.sha1(mb_strtolower($instrumentName));
        }

        return [
            'asset_type' => $assetType,
            'transaction_type' => $input['transaction_type'],
            'instrument_key' => $instrumentKey,
            'instrument_name' => $instrumentName,
            'stock_id' => $stockId,
            'symbol' => $symbol,
            'scheme_code' => $schemeCode,
            'transaction_date' => $input['transaction_date'],
            'quantity' => isset($input['quantity']) && $input['quantity'] !== '' ? $input['quantity'] : null,
            'unit_price' => isset($input['unit_price']) && $input['unit_price'] !== '' ? $input['unit_price'] : null,
            'amount' => isset($input['amount']) && $input['amount'] !== '' ? $input['amount'] : null,
            'fees' => isset($input['fees']) && $input['fees'] !== '' ? $input['fees'] : 0,
            'external_id' => isset($input['external_id']) && $input['external_id'] !== '' ? $input['external_id'] : null,
            'notes' => $input['notes'] ?? null,
        ];
    }

    /**
     * @return array{
     *     positions: list<array<string, mixed>>,
     *     transactions: Collection<int, PortfolioTransaction>,
     *     summary: array<string, float|int>,
     *     allocation: array<string, float>,
     *     sectors: array<string, float>,
     *     look_through: array{matched_fund_value: float, overlap_value: float, stocks: list<array<string, mixed>>}
     * }
     */
    public function analyze(Portfolio $portfolio, User $user): array
    {
        $transactions = $portfolio->transactions()
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();
        $states = [];
        $realizedPnl = 0.0;
        $dividendIncome = 0.0;
        $feesPaid = 0.0;

        foreach ($transactions as $transaction) {
            $key = $transaction->instrument_key;
            $states[$key] ??= [
                'asset_type' => $transaction->asset_type,
                'instrument_key' => $key,
                'instrument_name' => $transaction->instrument_name,
                'symbol' => $transaction->symbol,
                'stock_id' => $transaction->stock_id ? (int) $transaction->stock_id : null,
                'scheme_code' => $transaction->scheme_code ? (int) $transaction->scheme_code : null,
                'quantity' => 0.0,
                'cost_basis' => 0.0,
                'realized_pnl' => 0.0,
                'dividend_income' => 0.0,
                'fees' => 0.0,
                'sector' => null,
            ];
            $state = &$states[$key];
            $fees = (float) $transaction->fees;
            $feesPaid += $fees;
            $state['fees'] += $fees;

            if ($transaction->transaction_type === 'BUY') {
                $quantity = (float) $transaction->quantity;
                $state['quantity'] += $quantity;
                $state['cost_basis'] += $quantity * (float) $transaction->unit_price + $fees;
            } elseif ($transaction->transaction_type === 'SELL') {
                $quantity = (float) $transaction->quantity;
                $averageCost = $state['cost_basis'] / $state['quantity'];
                $realized = $quantity * ((float) $transaction->unit_price - $averageCost) - $fees;
                $state['quantity'] -= $quantity;
                $state['cost_basis'] -= $quantity * $averageCost;
                $state['realized_pnl'] += $realized;
                $realizedPnl += $realized;
            } elseif ($transaction->transaction_type === 'DIVIDEND') {
                $dividend = (float) $transaction->amount - $fees;
                $state['dividend_income'] += $dividend;
                $dividendIncome += $dividend;
            }

            unset($state);
        }

        $positions = array_values(array_filter(
            $states,
            static fn (array $state): bool => $state['quantity'] > 0.000001
        ));
        $keys = array_column($positions, 'instrument_key');
        $stockIds = array_values(array_unique(array_filter(array_column($positions, 'stock_id'))));
        $manualPrices = $user->portfolioAssetPrices()
            ->whereIn('instrument_key', $keys)
            ->get()
            ->keyBy('instrument_key');
        $quotes = $this->latestQuotes($stockIds);
        $highs = $this->latestStockRows(Daily52wHigh::query(), $stockIds, 'trade_date', ['ltp', 'p_change', 'consecutive_days']);
        $volumeGainers = $this->latestStockRows(DailyVolumeGainer::query(), $stockIds, 'trade_date', ['ltp', 'week1_change', 'week2_change']);
        $stocks = Stock::query()
            ->with('marketIndices:id,name')
            ->whereIn('id', $stockIds)
            ->get(['id', 'sector', 'symbol', 'company_name', 'series', 'asset_class'])
            ->keyBy('id');

        foreach ($positions as &$position) {
            $stock = $position['stock_id'] ? $stocks->get($position['stock_id']) : null;
            $position['sector'] = $position['stock_id']
                ? ($stock?->sector ?: 'Unclassified')
                : ($position['asset_type'] === 'MUTUAL_FUND' ? 'Mutual funds' : 'Unclassified');
            $position['market_category_key'] = $stock?->marketCategoryKey();
            $position['market_category'] = $stock?->marketCategoryLabel();
            $position['index_names'] = $stock?->marketIndices->pluck('name')->all() ?? [];
            $manualPrice = $manualPrices->get($position['instrument_key']);
            $quote = $position['stock_id'] ? $quotes->get($position['stock_id']) : null;
            $high = $position['stock_id'] ? $highs->get($position['stock_id']) : null;
            $volume = $position['stock_id'] ? $volumeGainers->get($position['stock_id']) : null;

            if ($manualPrice) {
                $position['current_price'] = (float) $manualPrice->price;
                $position['price_date'] = $manualPrice->price_date->toDateString();
                $position['price_source'] = 'Manual override';
            } elseif ($quote) {
                $position['current_price'] = (float) $quote->price;
                $position['price_date'] = $quote->price_date;
                $position['price_source'] = 'OHLCV close';
            } elseif ($high && (float) $high->ltp > 0) {
                $position['current_price'] = (float) $high->ltp;
                $position['price_date'] = $high->trade_date;
                $position['price_source'] = '52-week archive';
            } elseif ($volume && (float) $volume->ltp > 0) {
                $position['current_price'] = (float) $volume->ltp;
                $position['price_date'] = $volume->trade_date;
                $position['price_source'] = 'Volume archive';
            } else {
                $position['current_price'] = null;
                $position['price_date'] = null;
                $position['price_source'] = null;
            }

            $position['market_value'] = $position['current_price'] === null
                ? null
                : $position['quantity'] * $position['current_price'];
            $position['average_cost'] = $position['cost_basis'] / $position['quantity'];
            $position['unrealized_pnl'] = $position['market_value'] === null
                ? null
                : $position['market_value'] - $position['cost_basis'];
            $position['high_signal'] = $high;
            $position['volume_signal'] = $volume;
        }
        unset($position);

        usort(
            $positions,
            static fn (array $left, array $right): int => ($right['market_value'] ?? -1) <=> ($left['market_value'] ?? -1)
        );

        $marketValue = 0.0;
        $costBasis = 0.0;
        $pricedCostBasis = 0.0;
        $unrealizedPnl = 0.0;
        $unpricedPositions = 0;
        $allocation = ['EQUITY' => 0.0, 'MUTUAL_FUND' => 0.0];
        $sectors = [];
        foreach ($positions as $position) {
            $costBasis += $position['cost_basis'];
            if ($position['market_value'] === null) {
                $unpricedPositions++;

                continue;
            }

            $marketValue += $position['market_value'];
            $pricedCostBasis += $position['cost_basis'];
            $unrealizedPnl += $position['unrealized_pnl'];
            $allocation[$position['asset_type']] += $position['market_value'];
            $sectors[$position['sector']] = ($sectors[$position['sector']] ?? 0.0) + $position['market_value'];
        }

        $lookThrough = $this->lookThrough($positions);
        arsort($sectors);

        $topFiveValue = array_sum(array_map(
            static fn (array $position): float => (float) ($position['market_value'] ?? 0),
            array_slice($positions, 0, 5)
        ));

        return [
            'positions' => $positions,
            'transactions' => $portfolio->transactions()
                ->with('stock:id,symbol')
                ->orderByDesc('transaction_date')
                ->orderByDesc('id')
                ->limit(20)
                ->get(),
            'summary' => [
                'market_value' => $marketValue,
                'cost_basis' => $costBasis,
                'priced_cost_basis' => $pricedCostBasis,
                'realized_pnl' => $realizedPnl,
                'unrealized_pnl' => $unrealizedPnl,
                'dividend_income' => $dividendIncome,
                'total_return' => $realizedPnl + $unrealizedPnl + $dividendIncome,
                'fees_paid' => $feesPaid,
                'unpriced_positions' => $unpricedPositions,
                'position_count' => count($positions),
                'top_five_concentration_pct' => $marketValue > 0 ? $topFiveValue / $marketValue * 100 : 0.0,
            ],
            'allocation' => $allocation,
            'sectors' => $sectors,
            'look_through' => $lookThrough,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function validateCsvRow(array $row): array
    {
        $assetType = mb_strtoupper(trim((string) ($row['asset_type'] ?? '')));
        $transactionType = mb_strtoupper(trim((string) ($row['action'] ?? '')));
        $validated = Validator::make(
            [
                'asset_type' => $assetType,
                'transaction_type' => $transactionType,
                'transaction_date' => $row['date'] ?? null,
                'symbol' => $row['symbol'] ?? null,
                'scheme_code' => $row['scheme_code'] ?? null,
                'scheme_name' => $row['scheme_name'] ?? null,
                'quantity' => $row['quantity'] ?? null,
                'unit_price' => $row['unit_price'] ?? null,
                'amount' => $row['amount'] ?? null,
                'fees' => $row['fees'] ?? null,
                'external_id' => $row['external_id'] ?? null,
                'notes' => $row['notes'] ?? null,
            ],
            [
                'asset_type' => ['required', Rule::in(['EQUITY', 'MUTUAL_FUND'])],
                'transaction_type' => ['required', Rule::in(['BUY', 'SELL', 'DIVIDEND'])],
                'transaction_date' => ['required', 'date', 'before_or_equal:today'],
                'symbol' => [Rule::requiredIf($assetType === 'EQUITY'), 'nullable', 'string', 'max:30'],
                'scheme_code' => ['nullable', 'integer', 'min:1'],
                'scheme_name' => [Rule::requiredIf($assetType === 'MUTUAL_FUND'), 'nullable', 'string', 'max:255'],
                'quantity' => [Rule::requiredIf(in_array($transactionType, ['BUY', 'SELL'], true)), 'nullable', 'numeric', 'gt:0'],
                'unit_price' => [Rule::requiredIf(in_array($transactionType, ['BUY', 'SELL'], true)), 'nullable', 'numeric', 'gt:0'],
                'amount' => [Rule::requiredIf($transactionType === 'DIVIDEND'), 'nullable', 'numeric', 'gt:0'],
                'fees' => ['nullable', 'numeric', 'min:0'],
                'external_id' => ['nullable', 'string', 'max:100'],
                'notes' => ['nullable', 'string', 'max:2000'],
            ]
        )->validate();

        if ($assetType === 'EQUITY' && ! Stock::query()->where('symbol', mb_strtoupper(trim((string) $validated['symbol'])))->exists()) {
            throw ValidationException::withMessages([
                'file' => 'The stock symbol is not in the stock database.',
            ]);
        }

        return $validated;
    }

    /**
     * @param  list<array<string, mixed>>  $additions
     */
    private function assertLedgerValid(Portfolio $portfolio, array $additions): void
    {
        $transactionsByInstrument = collect($additions)->groupBy('instrument_key');

        foreach ($transactionsByInstrument as $instrumentKey => $newTransactions) {
            $existing = $portfolio->transactions()
                ->where('instrument_key', $instrumentKey)
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->get();
            $sequence = (int) $existing->max('id');
            $combined = $existing->map(static fn (PortfolioTransaction $transaction): array => [
                'transaction_date' => $transaction->transaction_date->toDateString(),
                'transaction_type' => $transaction->transaction_type,
                'quantity' => $transaction->quantity,
                'sequence' => (int) $transaction->id,
            ])->all();

            foreach ($newTransactions as $transaction) {
                $combined[] = [
                    'transaction_date' => $transaction['transaction_date'],
                    'transaction_type' => $transaction['transaction_type'],
                    'quantity' => $transaction['quantity'],
                    'sequence' => ++$sequence,
                    'line' => $transaction['_line'] ?? null,
                ];
            }

            $this->assertRowsValid($combined);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function assertRowsValid(array $rows): void
    {
        usort($rows, static fn (array $left, array $right): int => [
            $left['transaction_date'],
            $left['sequence'] ?? $left['id'] ?? 0,
        ] <=> [
            $right['transaction_date'],
            $right['sequence'] ?? $right['id'] ?? 0,
        ]);
        $quantity = 0.0;

        foreach ($rows as $row) {
            if ($row['transaction_type'] === 'BUY') {
                $quantity += (float) $row['quantity'];
            } elseif ($row['transaction_type'] === 'SELL') {
                if ((float) $row['quantity'] > $quantity + 0.000001) {
                    $line = isset($row['line']) ? " in CSV row {$row['line']}" : '';
                    throw ValidationException::withMessages([
                        'quantity' => 'A sale cannot exceed the units held at that date'.$line.'.',
                    ]);
                }

                $quantity -= (float) $row['quantity'];
            }
        }
    }

    /**
     * @param  list<int>  $stockIds
     * @return Collection<int, object{price: string, price_date: string}>
     */
    private function latestQuotes(array $stockIds): Collection
    {
        if ($stockIds === []) {
            return collect();
        }

        $latestDates = OhlcvBar::query()
            ->select('stock_id')
            ->selectRaw('MAX(bar_date) AS latest_bar_date')
            ->whereIn('stock_id', $stockIds)
            ->whereNotNull('close')
            ->groupBy('stock_id');

        return OhlcvBar::query()
            ->joinSub($latestDates, 'latest', function ($join): void {
                $join->on('ohlcv_bars.stock_id', '=', 'latest.stock_id')
                    ->on('ohlcv_bars.bar_date', '=', 'latest.latest_bar_date');
            })
            ->get([
                'ohlcv_bars.stock_id',
                'ohlcv_bars.close as price',
                'ohlcv_bars.bar_date as price_date',
            ])
            ->keyBy('stock_id');
    }

    /**
     * @param  Builder<Daily52wHigh>|Builder<DailyVolumeGainer>  $query
     * @param  list<int>  $stockIds
     * @param  list<string>  $columns
     * @return Collection<int, object>
     */
    private function latestStockRows(Builder $query, array $stockIds, string $dateColumn, array $columns): Collection
    {
        if ($stockIds === []) {
            return collect();
        }

        $table = $query->getModel()->getTable();
        $latestDates = $query->select('stock_id')
            ->selectRaw("MAX({$dateColumn}) AS latest_trade_date")
            ->whereIn('stock_id', $stockIds)
            ->whereNotNull('ltp')
            ->groupBy('stock_id');

        return $query->newModelInstance()->newQuery()
            ->joinSub($latestDates, 'latest', function ($join) use ($table, $dateColumn): void {
                $join->on("{$table}.stock_id", '=', 'latest.stock_id')
                    ->on("{$table}.{$dateColumn}", '=', 'latest.latest_trade_date');
            })
            ->get(["{$table}.stock_id", "{$table}.{$dateColumn} as trade_date", ...array_map(
                static fn (string $column): string => "{$table}.{$column}",
                $columns
            )])
            ->keyBy('stock_id');
    }

    /**
     * @param  list<array<string, mixed>>  $positions
     * @return array{matched_fund_value: float, overlap_value: float, stocks: list<array<string, mixed>>}
     */
    private function lookThrough(array $positions): array
    {
        $fundPositions = array_filter(
            $positions,
            static fn (array $position): bool => $position['asset_type'] === 'MUTUAL_FUND' && $position['market_value'] !== null
        );
        $schemeNames = array_values(array_unique(array_column($fundPositions, 'instrument_name')));
        if ($schemeNames === []) {
            return ['matched_fund_value' => 0.0, 'overlap_value' => 0.0, 'stocks' => []];
        }

        $latestMonths = DB::table('mutual_fund_holdings')
            ->select('scheme_name')
            ->selectRaw('MAX(holding_month) AS latest_holding_month')
            ->whereIn('scheme_name', $schemeNames)
            ->groupBy('scheme_name');
        $holdings = DB::table('mutual_fund_holdings')
            ->joinSub($latestMonths, 'latest', function ($join): void {
                $join->on('mutual_fund_holdings.scheme_name', '=', 'latest.scheme_name')
                    ->on('mutual_fund_holdings.holding_month', '=', 'latest.latest_holding_month');
            })
            ->leftJoin('stocks', 'stocks.id', '=', 'mutual_fund_holdings.stock_id')
            ->whereNotNull('mutual_fund_holdings.stock_id')
            ->get([
                'mutual_fund_holdings.scheme_name',
                'mutual_fund_holdings.stock_id',
                'mutual_fund_holdings.stock_name',
                'mutual_fund_holdings.weight_pct',
                'stocks.sector',
            ]);

        $fundValues = [];
        foreach ($fundPositions as $position) {
            $fundValues[$position['instrument_name']] = ($fundValues[$position['instrument_name']] ?? 0.0)
                + $position['market_value'];
        }

        $exposures = [];
        $matchedFundValue = 0.0;
        foreach ($holdings as $holding) {
            $fundValue = $fundValues[$holding->scheme_name] ?? 0.0;
            if ($fundValue <= 0) {
                continue;
            }

            $stockId = (int) $holding->stock_id;
            $exposure = $fundValue * (float) $holding->weight_pct / 100;
            $exposures[$stockId] ??= [
                'stock_id' => $stockId,
                'stock_name' => $holding->stock_name,
                'sector' => $holding->sector ?: 'Unclassified',
                'fund_exposure' => 0.0,
                'direct_value' => 0.0,
            ];
            $exposures[$stockId]['fund_exposure'] += $exposure;
        }

        $matchedSchemes = array_unique($holdings->pluck('scheme_name')->all());
        foreach ($matchedSchemes as $schemeName) {
            $matchedFundValue += $fundValues[$schemeName] ?? 0.0;
        }

        foreach ($positions as $position) {
            if ($position['asset_type'] === 'EQUITY' && $position['stock_id'] && $position['market_value'] !== null) {
                $stockId = $position['stock_id'];
                $exposures[$stockId] ??= [
                    'stock_id' => $stockId,
                    'stock_name' => $position['instrument_name'],
                    'sector' => $position['sector'],
                    'fund_exposure' => 0.0,
                    'direct_value' => 0.0,
                ];
                $exposures[$stockId]['direct_value'] += $position['market_value'];
            }
        }

        $exposures = array_values($exposures);
        $stocks = Stock::query()
            ->with('marketIndices:id,name')
            ->whereIn('id', array_column($exposures, 'stock_id'))
            ->get(['id', 'symbol', 'company_name', 'series', 'asset_class'])
            ->keyBy('id');
        foreach ($exposures as &$exposure) {
            $stock = $stocks->get($exposure['stock_id']);
            $exposure['market_category_key'] = $stock?->marketCategoryKey();
            $exposure['market_category'] = $stock?->marketCategoryLabel();
            $exposure['index_names'] = $stock?->marketIndices->pluck('name')->all() ?? [];
        }
        unset($exposure);

        $overlapValue = $this->directFundOverlap($positions, $exposures);
        usort(
            $exposures,
            static fn (array $left, array $right): int => $right['fund_exposure'] <=> $left['fund_exposure']
        );

        return [
            'matched_fund_value' => $matchedFundValue,
            'overlap_value' => $overlapValue,
            'stocks' => array_slice($exposures, 0, 10),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $positions
     * @param  list<array<string, mixed>>  $underlyingStocks
     */
    private function directFundOverlap(array $positions, array $underlyingStocks): float
    {
        $directValues = [];
        foreach ($positions as $position) {
            if ($position['asset_type'] === 'EQUITY' && $position['stock_id'] && $position['market_value'] !== null) {
                $directValues[$position['stock_id']] = ($directValues[$position['stock_id']] ?? 0.0)
                    + $position['market_value'];
            }
        }

        $overlap = 0.0;
        foreach ($underlyingStocks as $underlyingStock) {
            $directValue = $directValues[$underlyingStock['stock_id']] ?? 0.0;
            $overlap += min($directValue, $underlyingStock['fund_exposure']);
        }

        return $overlap;
    }
}
