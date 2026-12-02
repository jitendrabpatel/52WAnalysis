<?php

use App\Console\Commands\SyncNiftyIndexConstituents;
use App\Services\BackgroundTasks;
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

// MF Trends compares months of fund holdings, which takes seconds; prepare the default views before the
// day starts so visitors find them ready (imports also prepare them straight away).
Schedule::command('mutual-funds:warm-cache')
    ->dailyAt('06:30')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(30);

// Lets the app tell whether a server cron is running the schedule (see Admin > System Health).
Schedule::call(fn () => app(BackgroundTasks::class)->recordHeartbeat())
    ->everyMinute()
    ->name('scheduler-heartbeat');

// Queued jobs (research reports and the like) need no separate worker process: the scheduler starts one
// each minute that stops when the queue is empty. Runs started from a web request work the queue themselves.
Schedule::command('queue:work --stop-when-empty --max-time=55')
    ->everyMinute()
    ->withoutOverlapping(35)
    ->runInBackground()
    ->skip(fn (): bool => BackgroundTasks::$runningFromWeb);

// Renewal reminders before paid plans end, and expiry of ended plans.
Schedule::command('subscriptions:maintain')
    ->dailyAt('09:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(30);
