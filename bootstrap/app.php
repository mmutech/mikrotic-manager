<?php

use App\Http\Middleware\EnsureSubscriptionIsActive;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetCorrelationId;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->web(append: [
            SetCorrelationId::class,
            SecurityHeaders::class,
        ]);

        $middleware->api(append: [
            SetCorrelationId::class,
            SecurityHeaders::class,
        ]);

        // Reject spoofed Host headers so generated URLs (password reset links,
        // payment callbacks) cannot be redirected to an attacker-controlled
        // domain. Laravel skips this in local environments and during tests.
        // The closure defers the config lookup until request time, because the
        // config repository is not booted yet when this closure runs.
        $middleware->trustHosts(at: fn (): array => config('app.trusted_hosts', []));

        $middleware->validateCsrfTokens(except: [
            'webhooks/paystack',
        ]);

        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'subscribed' => EnsureSubscriptionIsActive::class,
        ]);

        if (env('TRUSTED_PROXIES') !== null) {
            $middleware->trustProxies(at: env('TRUSTED_PROXIES'));
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
