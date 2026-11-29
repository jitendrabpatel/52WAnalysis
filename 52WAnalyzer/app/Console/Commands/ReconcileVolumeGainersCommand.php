<?php

namespace App\Console\Commands;

use App\Services\VolumeGainersService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('volume-gainers:reconcile {--date= : One trading date (YYYY-MM-DD); every date with data when left out}')]
#[Description('Replace live-feed volume gainer figures with official end-of-day volumes, and drop stocks that closed below their average volume')]
class ReconcileVolumeGainersCommand extends Command
{
    public function handle(VolumeGainersService $gainers): int
    {
        $dates = $this->option('date')
            ? [(string) $this->option('date')]
            : DB::table('daily_volume_gainers')->distinct()->orderBy('trade_date')->pluck('trade_date')->map(fn ($date) => substr((string) $date, 0, 10))->all();

        $updated = 0;
        $removed = 0;
        foreach ($dates as $date) {
            $result = $gainers->reconcileWithEndOfDay($date);
            $updated += $result['updated'];
            $removed += $result['removed'];
        }
        $this->info(sprintf('%d dates checked: %d rows corrected to end-of-day figures, %d rows removed (closed below their average volume).', count($dates), $updated, $removed));

        return self::SUCCESS;
    }
}
