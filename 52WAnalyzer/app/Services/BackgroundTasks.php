<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Keeps scheduled work (news, deals, broker sync, cache warm-ups) and queued jobs (research reports)
 * running without anyone looking after them. With a server cron calling `schedule:run` every minute
 * this only records a heartbeat; without one, the app runs the schedule and works the queue itself
 * after sending a page to a visitor, at most once a minute.
 */
class BackgroundTasks
{
    private const CRON_HEARTBEAT_KEY = 'system.scheduler.cron_heartbeat';

    private const WEB_RUN_KEY = 'system.scheduler.web_run';

    private const WEB_LOCK_KEY = 'system.scheduler.web_lock';

    /** A cron that has not ticked for this long is treated as missing. */
    private const CRON_STALE_AFTER_SECONDS = 180;

    /** Seconds a web-triggered run may spend working the queue before handing back. */
    private const WEB_QUEUE_SECONDS = 50;

    /** True while the schedule is being run from a web request rather than from cron. */
    public static bool $runningFromWeb = false;

    /**
     * Called by the scheduler every minute.
     */
    public function recordHeartbeat(): void
    {
        if (! self::$runningFromWeb) {
            Cache::forever(self::CRON_HEARTBEAT_KEY, now()->timestamp);
        }
    }

    public function cronIsRunning(): bool
    {
        $last = $this->lastCronHeartbeat();

        return $last !== null && $last->diffInSeconds(now()) < self::CRON_STALE_AFTER_SECONDS;
    }

    public function lastCronHeartbeat(): ?Carbon
    {
        $timestamp = Cache::get(self::CRON_HEARTBEAT_KEY);

        return $timestamp === null ? null : Carbon::createFromTimestamp((int) $timestamp);
    }

    public function lastWebRun(): ?Carbon
    {
        $timestamp = Cache::get(self::WEB_RUN_KEY);

        return $timestamp === null ? null : Carbon::createFromTimestamp((int) $timestamp);
    }

    public function webFallbackEnabled(): bool
    {
        return (bool) config('services.scheduler.web_fallback');
    }

    /**
     * Run the schedule and the queue from this (already answered) request when no cron is doing it.
     */
    public function runFromWebIfDue(): bool
    {
        if (! $this->webFallbackEnabled() || $this->cronIsRunning() || ! Cache::add(self::WEB_LOCK_KEY, true, 60)) {
            return false;
        }

        ignore_user_abort(true);
        set_time_limit(0);
        self::$runningFromWeb = true;
        Cache::forever(self::WEB_RUN_KEY, now()->timestamp);
        try {
            Artisan::call('schedule:run');
            Artisan::call('queue:work', ['--stop-when-empty' => true, '--max-time' => self::WEB_QUEUE_SECONDS]);
        } catch (Throwable $exception) {
            report($exception);
        } finally {
            self::$runningFromWeb = false;
        }

        return true;
    }
}
