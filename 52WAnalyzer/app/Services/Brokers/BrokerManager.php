<?php

namespace App\Services\Brokers;

use InvalidArgumentException;

/**
 * Looks up broker providers declared in config/brokers.php.
 */
class BrokerManager
{
    /** @var array<string, BrokerProvider> */
    private array $resolved = [];

    public function has(string $key): bool
    {
        return config("brokers.providers.{$key}") !== null;
    }

    public function provider(string $key): BrokerProvider
    {
        if (! $this->has($key)) {
            throw new InvalidArgumentException("Unknown broker [{$key}].");
        }

        $config = config("brokers.providers.{$key}");

        return $this->resolved[$key] ??= new $config['class']($config);
    }

    /**
     * @return array<string, BrokerProvider>
     */
    public function all(): array
    {
        $providers = [];
        foreach (array_keys(config('brokers.providers', [])) as $key) {
            $providers[$key] = $this->provider($key);
        }

        return $providers;
    }

    /**
     * The exact URL to register with the broker as this app's redirect URL.
     */
    public function redirectUri(string $key): string
    {
        $base = rtrim((string) (config('brokers.redirect_base_url') ?: config('app.url')), '/');

        return $base.route('brokers.callback', ['provider' => $key], false);
    }
}
