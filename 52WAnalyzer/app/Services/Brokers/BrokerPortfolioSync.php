<?php

namespace App\Services\Brokers;

use App\Exceptions\BrokerAuthException;
use App\Exceptions\BrokerException;
use App\Models\BrokerConnection;
use App\Models\Portfolio;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;

/**
 * Mirrors a broker account's holdings into a dedicated portfolio.
 *
 * Each holding becomes one BUY at the broker's average price, tagged with a
 * "broker:" external id. A sync replaces only those rows, so transactions the
 * user adds by hand to the same portfolio are never touched.
 */
class BrokerPortfolioSync
{
    public const EXTERNAL_ID_PREFIX = 'broker:';

    public function __construct(private readonly BrokerManager $brokers) {}

    /**
     * @return array{imported: int, skipped: list<string>, portfolio_id: int}
     *
     * @throws BrokerAuthException when the broker session has expired
     * @throws BrokerException on any other broker failure
     */
    public function sync(BrokerConnection $connection): array
    {
        $provider = $this->brokers->provider($connection->provider);
        $holdings = $this->fetchHoldings($connection, $provider);

        return DB::transaction(function () use ($connection, $provider, $holdings): array {
            $portfolio = $this->portfolioFor($connection, $provider);
            [$rows, $skipped] = $this->ledgerRows($portfolio, $provider, $holdings);

            $portfolio->transactions()->where('external_id', 'like', self::EXTERNAL_ID_PREFIX.'%')->delete();
            foreach (array_chunk($rows, 200) as $chunk) {
                $portfolio->transactions()->insert($chunk);
            }

            $connection->forceFill([
                'portfolio_id' => $portfolio->id,
                'status' => BrokerConnection::STATUS_CONNECTED,
                'last_synced_at' => now(),
                'last_error' => null,
            ])->save();

            return ['imported' => count($rows), 'skipped' => $skipped, 'portfolio_id' => $portfolio->id];
        });
    }

    /**
     * What a sync would import, without writing anything. Used by the review
     * step so clients see exactly what will be added before they confirm.
     *
     * @return array{
     *     rows: list<array{symbol: string, name: string, quantity: float, price: float, invested: float, last_price: float, status: string}>,
     *     importable: int,
     *     unmatched: int,
     *     invested: float,
     *     portfolio_name: string
     * }
     *
     * @throws BrokerAuthException
     * @throws BrokerException
     */
    public function preview(BrokerConnection $connection): array
    {
        $provider = $this->brokers->provider($connection->provider);
        $holdings = $this->fetchHoldings($connection, $provider);

        $stocks = Stock::query()
            ->whereIn('symbol', array_map(static fn (BrokerHolding $holding): string => $holding->symbol, $holdings))
            ->get()
            ->keyBy('symbol');

        $rows = [];
        $invested = 0.0;
        $importable = 0;
        foreach ($holdings as $holding) {
            $stock = $stocks->get($holding->symbol);
            $price = $holding->averagePrice > 0 ? $holding->averagePrice : $holding->lastPrice;
            $status = $stock === null ? 'missing_stock' : ($price <= 0 ? 'no_price' : 'ready');

            if ($status === 'ready') {
                $importable++;
                $invested += $holding->quantity * $price;
            }

            $rows[] = [
                'symbol' => $holding->symbol,
                'name' => $stock?->company_name ?: ($holding->name ?: $holding->symbol),
                'quantity' => $holding->quantity,
                'price' => $price,
                'invested' => round($holding->quantity * $price, 2),
                'last_price' => $holding->lastPrice,
                'status' => $status,
            ];
        }

        usort($rows, static fn (array $left, array $right): int => [$left['status'] !== 'ready', -$left['invested']] <=> [$right['status'] !== 'ready', -$right['invested']]);

        return [
            'rows' => $rows,
            'importable' => $importable,
            'unmatched' => count($rows) - $importable,
            'invested' => round($invested, 2),
            'portfolio_name' => $this->portfolioName($connection, $provider),
        ];
    }

    /**
     * @return list<BrokerHolding>
     *
     * @throws BrokerAuthException
     * @throws BrokerException
     */
    private function fetchHoldings(BrokerConnection $connection, BrokerProvider $provider): array
    {
        if ($connection->hasExpired()) {
            $this->markExpired($connection);

            throw new BrokerAuthException('This broker login has expired. Please connect again.');
        }

        try {
            return $provider->holdings($connection->access_token);
        } catch (BrokerAuthException $exception) {
            $this->markExpired($connection);

            throw $exception;
        } catch (BrokerException $exception) {
            $connection->forceFill(['status' => BrokerConnection::STATUS_ERROR, 'last_error' => mb_substr($exception->getMessage(), 0, 255)])->save();

            throw $exception;
        }
    }

    private function portfolioName(BrokerConnection $connection, BrokerProvider $provider): string
    {
        return mb_substr($provider->label().' · '.$connection->broker_user_id, 0, 100);
    }

    private function markExpired(BrokerConnection $connection): void
    {
        $connection->forceFill([
            'status' => BrokerConnection::STATUS_EXPIRED,
            'last_error' => 'Login expired. Connect again to resume syncing.',
        ])->save();
    }

    private function portfolioFor(BrokerConnection $connection, BrokerProvider $provider): Portfolio
    {
        $existing = $connection->portfolio_id ? Portfolio::query()->find($connection->portfolio_id) : null;
        if ($existing !== null && $existing->user_id === $connection->user_id) {
            return $existing;
        }

        return Portfolio::query()->firstOrCreate(
            ['user_id' => $connection->user_id, 'name' => $this->portfolioName($connection, $provider)],
            ['portfolio_type' => 'EQUITY', 'currency' => 'INR'],
        );
    }

    /**
     * @param  list<BrokerHolding>  $holdings
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function ledgerRows(Portfolio $portfolio, BrokerProvider $provider, array $holdings): array
    {
        $stocks = Stock::query()
            ->whereIn('symbol', array_map(static fn (BrokerHolding $holding): string => $holding->symbol, $holdings))
            ->get()
            ->keyBy('symbol');

        $today = now()->toDateString();
        $rows = [];
        $skipped = [];

        foreach ($holdings as $holding) {
            $stock = $stocks->get($holding->symbol);
            // Gifted or bonus shares can report a zero cost; fall back to the market price.
            $price = $holding->averagePrice > 0 ? $holding->averagePrice : $holding->lastPrice;

            if ($stock === null || $price <= 0) {
                $skipped[] = $holding->symbol;

                continue;
            }

            $rows[] = [
                'portfolio_id' => $portfolio->id,
                'stock_id' => $stock->id,
                'asset_type' => 'EQUITY',
                'transaction_type' => 'BUY',
                'instrument_key' => 'STOCK:'.$stock->id,
                'instrument_name' => $stock->company_name ?: ($holding->name ?: $stock->symbol),
                'symbol' => $stock->symbol,
                'scheme_code' => null,
                'transaction_date' => $today,
                'quantity' => $holding->quantity,
                'unit_price' => $price,
                'amount' => round($holding->quantity * $price, 2),
                'fees' => 0,
                'external_id' => self::EXTERNAL_ID_PREFIX.$provider->key().':'.$holding->exchange.':'.$holding->symbol,
                'notes' => 'Synced from '.$provider->label().' on '.$today.' (holding snapshot at average cost)',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        return [$rows, $skipped];
    }
}
