<?php

use App\Console\Commands\SyncNiftyIndexConstituents;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(SyncNiftyIndexConstituents::class)
    ->monthlyOn(1, '06:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(360);

// Holdings refresh after the market closes. Broker tokens last until the next morning, so this still works.
Schedule::command('brokers:sync')
    ->weekdays()
    ->at('16:30')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(30);

// The exchange publishes only the latest day's bulk/block deals, so collect them every evening.
Schedule::command('insights:fetch-deals')
    ->weekdays()
    ->at('18:30')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(30);

// Keep every held stock's 360 report fresh overnight, so the page opens with current readings.
Schedule::command('insights:refresh')
    ->weekdays()
    ->at('19:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120);

// Official company names and ISINs change rarely.
Schedule::command('stocks:sync-names')
    ->monthlyOn(2, '06:00')
    ->timezone('Asia/Kolkata');

// The exchanges' announcement feeds only hold the current day, so collect them through the trading
// day and once more late in the evening. The week of filing history in each stock's report builds from this.
Schedule::command('insights:fetch-announcements --force')
    ->weekdays()
    ->hourly()
    ->between('09:00', '21:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(30);

Schedule::command('insights:fetch-announcements --force')
    ->dailyAt('23:30')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(30);
