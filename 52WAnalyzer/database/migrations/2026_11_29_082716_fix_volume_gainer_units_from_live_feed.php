<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rows saved from NSE's live volume-gainers feed stored today's volume in lakhs of shares, cut to a
 * whole number (49.42 lakh became "49"), and a turnover figure that does not reliably match.
 *
 * Such rows are recognised by the feed's own arithmetic: volume x 100,000 is close to the 1-week
 * average (in shares) x the spurt. Their volume is rebuilt as average x spurt (exact) and turnover
 * as volume x price in ₹ lakh. Rows that are genuinely small (thinly traded ETFs) are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('daily_volume_gainers')
            ->where('volume', '>', 0)
            ->where('volume', '<', 100000)
            ->where('week1_avg_volume', '>', 0)
            ->where('week1_change', '>', 0)
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $implied = (float) $row->week1_avg_volume * (float) $row->week1_change;
                    $ratio = $implied / ((float) $row->volume * 100000);
                    if ($ratio < 0.5 || $ratio > 2) {
                        continue;
                    }

                    $volume = (int) round($implied);
                    DB::table('daily_volume_gainers')->where('id', $row->id)->update([
                        'volume' => $volume,
                        'turnover_lakhs' => (float) $row->ltp > 0 ? round($volume * (float) $row->ltp / 100000, 2) : $row->turnover_lakhs,
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Not reversible: the original values were already rounded.
    }
};
