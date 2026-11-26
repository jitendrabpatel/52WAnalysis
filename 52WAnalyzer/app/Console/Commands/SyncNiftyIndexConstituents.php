<?php

namespace App\Console\Commands;

use App\Services\NiftyIndexConstituentService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('stock-indexes:sync')]
#[Description('Refresh stock memberships from official Nifty Indices constituent lists')]
class SyncNiftyIndexConstituents extends Command
{
    public function handle(NiftyIndexConstituentService $service): int
    {
        $result = $service->sync();
        $this->info("Updated {$result['indices']} indices and {$result['memberships']} stock memberships.");
        $this->line("Matched {$result['stocks']} stocks in the local database.");

        if ($result['unmatched_symbols'] !== []) {
            $preview = implode(', ', array_slice($result['unmatched_symbols'], 0, 10));
            $suffix = count($result['unmatched_symbols']) > 10 ? ', and more' : '';
            $this->warn(count($result['unmatched_symbols'])." constituent symbols are not present locally: {$preview}{$suffix}");
        }

        return self::SUCCESS;
    }
}
