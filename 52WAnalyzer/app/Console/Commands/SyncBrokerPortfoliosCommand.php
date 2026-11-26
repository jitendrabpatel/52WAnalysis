<?php

namespace App\Console\Commands;

use App\Exceptions\BrokerException;
use App\Models\BrokerConnection;
use App\Services\Brokers\BrokerPortfolioSync;
use App\Services\FeatureAccess;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('brokers:sync')]
#[Description('Mark expired broker logins and refresh holdings for every connection that is still valid')]
class SyncBrokerPortfoliosCommand extends Command
{
    public function handle(BrokerPortfolioSync $sync, FeatureAccess $features): int
    {
        $expired = BrokerConnection::query()
            ->where('status', '!=', BrokerConnection::STATUS_EXPIRED)
            ->whereNotNull('token_expires_at')
            ->where('token_expires_at', '<=', now())
            ->update(['status' => BrokerConnection::STATUS_EXPIRED, 'last_error' => 'Login expired. Connect again to resume syncing.']);

        $synced = 0;
        $failed = 0;

        BrokerConnection::query()
            ->where('status', '!=', BrokerConnection::STATUS_EXPIRED)
            ->with('user')
            ->each(function (BrokerConnection $connection) use ($sync, $features, &$synced, &$failed): void {
                // Broker sync can be held back per plan; leave those connections untouched.
                if (! $features->allows('broker_sync', $connection->user)) {
                    return;
                }

                try {
                    $sync->sync($connection);
                    $synced++;
                } catch (BrokerException $exception) {
                    $failed++;
                    $this->warn("Connection #{$connection->id} ({$connection->provider}): {$exception->getMessage()}");
                }
            });

        $this->info("Synced {$synced}, failed {$failed}, newly expired {$expired}.");

        return self::SUCCESS;
    }
}
