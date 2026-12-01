<?php

namespace App\Http\Controllers;

use App\Console\Commands\WarmMutualFundCacheCommand;
use App\Services\BackgroundTasks;
use App\Services\MutualFundTrendService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Admin > System Health: whether scheduled tasks and queued jobs are running, what is waiting or
 * failed, whether MF Trends is prepared, and which production settings still need attention.
 */
class AdminSystemController extends Controller
{
    public function index(BackgroundTasks $tasks): View
    {
        $oldestPending = DB::table('jobs')->whereNull('reserved_at')->min('available_at');
        $latestFailure = DB::table('failed_jobs')->orderByDesc('failed_at')->first(['payload', 'exception', 'failed_at']);
        $warmUp = Cache::get(WarmMutualFundCacheCommand::STATUS_KEY);

        return view('admin.system.index', [
            'scheduler' => [
                'cron_running' => $tasks->cronIsRunning(),
                'last_cron' => $tasks->lastCronHeartbeat(),
                'web_fallback' => $tasks->webFallbackEnabled(),
                'last_web_run' => $tasks->lastWebRun(),
            ],
            'queue' => [
                'connection' => (string) config('queue.default'),
                'pending' => DB::table('jobs')->whereNull('reserved_at')->count(),
                'running' => DB::table('jobs')->whereNotNull('reserved_at')->count(),
                'oldest_pending' => $oldestPending === null ? null : Carbon::createFromTimestamp((int) $oldestPending),
                'failed' => DB::table('failed_jobs')->count(),
                'latest_failure' => $latestFailure === null ? null : [
                    'job' => class_basename((string) (json_decode($latestFailure->payload, true)['displayName'] ?? 'Job')),
                    'message' => Str::limit(strtok((string) $latestFailure->exception, "\n") ?: '', 220),
                    'at' => Carbon::parse($latestFailure->failed_at),
                ],
            ],
            'mutualFunds' => [
                'prepared_at' => isset($warmUp['at']) ? Carbon::parse($warmUp['at']) : null,
                'seconds' => $warmUp['seconds'] ?? null,
                'up_to_date' => ($warmUp['version'] ?? null) === MutualFundTrendService::cacheVersion(),
            ],
            'scheduledTasks' => $this->scheduledTasks(),
            'settings' => $this->settingChecks(),
        ]);
    }

    public function warmMutualFunds(): RedirectResponse
    {
        Artisan::queue('mutual-funds:warm-cache');

        return back()->with('success', 'MF Trends preparation has been queued. It takes about a minute once the queue picks it up.');
    }

    public function retryFailedJobs(): RedirectResponse
    {
        Artisan::call('queue:retry', ['id' => ['all']]);

        return back()->with('success', 'Failed jobs have been put back on the queue.');
    }

    /**
     * @return array<int, array{task: string, when: string, next: Carbon}>
     */
    private function scheduledTasks(): array
    {
        // The schedule is defined in routes/console.php, which only the console kernel loads.
        app(Kernel::class)->all();

        return collect(app(Schedule::class)->events())
            ->reject(fn (Event $event): bool => $event->description === 'scheduler-heartbeat')
            ->map(fn (Event $event): array => [
                'task' => trim(Str::after((string) $event->getSummaryForDisplay(), "'artisan'")) ?: (string) $event->getSummaryForDisplay(),
                'when' => $event->expression.($event->timezone ? ' ('.($event->timezone instanceof \DateTimeZone ? $event->timezone->getName() : $event->timezone).')' : ''),
                'next' => Carbon::instance($event->nextRunDate())->timezone('Asia/Kolkata'),
            ])
            ->sortBy('next')
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{label: string, ok: bool, detail: string}>
     */
    private function settingChecks(): array
    {
        return [
            ['label' => 'Environment is production', 'ok' => app()->isProduction(), 'detail' => 'APP_ENV='.config('app.env').' (set APP_ENV=production on the server)'],
            ['label' => 'Debug pages are off', 'ok' => ! config('app.debug'), 'detail' => 'APP_DEBUG='.(config('app.debug') ? 'true' : 'false').' (must be false in production: error pages expose internals)'],
            ['label' => 'Site address uses HTTPS', 'ok' => str_starts_with((string) config('app.url'), 'https://'), 'detail' => 'APP_URL='.config('app.url')],
            ['label' => 'Emails are really sent', 'ok' => ! in_array(config('mail.default'), ['log', 'array'], true), 'detail' => 'MAIL_MAILER='.config('mail.default').' (log only writes emails to the log file)'],
            ['label' => 'Gemini key set (research reports)', 'ok' => filled(config('services.gemini.key')), 'detail' => 'GEMINI_API_KEY'],
            ['label' => 'Groq key set (AI fallback and sentiment)', 'ok' => filled(config('services.groq.key')), 'detail' => 'GROQ_API_KEY'],
            ['label' => 'Queue keeps jobs in the database', 'ok' => config('queue.default') !== 'sync', 'detail' => 'QUEUE_CONNECTION='.config('queue.default').' (sync makes visitors wait for long jobs)'],
        ];
    }
}
