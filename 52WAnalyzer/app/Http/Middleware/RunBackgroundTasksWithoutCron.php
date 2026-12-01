<?php

namespace App\Http\Middleware;

use App\Services\BackgroundTasks;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When the server has no cron, scheduled tasks and queued jobs run after a page has been sent to a
 * visitor (the visitor does not wait). See BackgroundTasks.
 */
class RunBackgroundTasksWithoutCron
{
    public function __construct(private readonly BackgroundTasks $tasks) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->tasks->runFromWebIfDue();
    }
}
