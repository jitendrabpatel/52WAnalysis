<?php

use App\Http\Middleware\CheckSubscriptionTier;
use App\Http\Middleware\EnforceSingleDevice;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsureResearchClientOnboarded;
use App\Http\Middleware\ForcePasswordChange;
use App\Http\Middleware\RunBackgroundTasksWithoutCron;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [EnforceSingleDevice::class, ForcePasswordChange::class, RunBackgroundTasksWithoutCron::class]);
        // Razorpay cannot send a CSRF token; its webhook is authenticated by signature instead.
        $middleware->validateCsrfTokens(except: ['payment/webhook']);
        $middleware->alias([
            'check.tier' => CheckSubscriptionTier::class,
            'feature' => EnsureFeatureEnabled::class,
            'research.client' => EnsureResearchClientOnboarded::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
