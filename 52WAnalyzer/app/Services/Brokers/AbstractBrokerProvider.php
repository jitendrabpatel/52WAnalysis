<?php

namespace App\Services\Brokers;

use App\Exceptions\BrokerAuthException;
use App\Exceptions\BrokerException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Shared plumbing for HTTP-based brokers: timeouts, safe error mapping and
 * consolidation of duplicate rows into one holding per symbol.
 */
abstract class AbstractBrokerProvider implements BrokerProvider
{
    /**
     * @param  array<string, mixed>  $config  This provider's entry in config/brokers.php.
     */
    public function __construct(protected readonly array $config) {}

    public function label(): string
    {
        return (string) $this->config['label'];
    }

    public function usesStateParameter(): bool
    {
        return true;
    }

    protected function http(): PendingRequest
    {
        return Http::timeout((int) config('brokers.http.timeout_seconds', 20))
            ->acceptJson();
    }

    /**
     * Run a request, turning network failures and error statuses into safe exceptions.
     *
     * @param  callable(): Response  $request
     *
     * @throws BrokerException
     */
    protected function send(callable $request): Response
    {
        try {
            $response = $request();
        } catch (ConnectionException) {
            throw new BrokerException("Could not reach {$this->label()}. Please try again in a moment.");
        }

        if ($response->successful()) {
            return $response;
        }

        throw $this->failureFor($response);
    }

    protected function failureFor(Response $response): BrokerException
    {
        return match (true) {
            $response->status() === 401 || $response->status() === 403 => new BrokerAuthException("{$this->label()} no longer accepts this login. Please connect again."),
            $response->status() === 429 => new BrokerException("{$this->label()} is rate limiting requests. Please wait a minute and try again."),
            $response->serverError() => new BrokerException("{$this->label()} is temporarily unavailable. Please try again later."),
            default => new BrokerException("{$this->label()} rejected the request."),
        };
    }

    /**
     * Brokers can list one stock several times (for example per product type).
     * Merge them into a single holding with a quantity-weighted average price.
     *
     * @param  list<BrokerHolding>  $rows
     * @return list<BrokerHolding>
     */
    protected function consolidate(array $rows): array
    {
        $merged = [];
        foreach ($rows as $row) {
            if ($row->quantity <= 0) {
                continue;
            }

            $key = $row->exchange.':'.$row->symbol;
            if (! isset($merged[$key])) {
                $merged[$key] = $row;

                continue;
            }

            $current = $merged[$key];
            $quantity = $current->quantity + $row->quantity;
            $merged[$key] = new BrokerHolding(
                $current->symbol,
                $current->isin ?? $row->isin,
                $current->name ?? $row->name,
                $current->exchange,
                $quantity,
                (($current->averagePrice * $current->quantity) + ($row->averagePrice * $row->quantity)) / $quantity,
                $current->lastPrice,
            );
        }

        return array_values($merged);
    }

    /**
     * The next occurrence of a daily token-expiry time (Indian Standard Time).
     */
    protected function nextExpiry(int $hour, int $minute): CarbonImmutable
    {
        $now = CarbonImmutable::now('Asia/Kolkata');
        $expiry = $now->setTime($hour, $minute);

        return ($expiry <= $now ? $expiry->addDay() : $expiry)->setTimezone(config('app.timezone'));
    }
}
