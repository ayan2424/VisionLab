<?php

use App\Http\Controllers\HealthController;
use App\Http\Inertia\ErrorPage;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        then: static function (): void {
            Route::get('/up', [HealthController::class, 'liveness']);
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: '*');
        $middleware->statefulApi();
        $middleware->preventRequestsDuringMaintenance(except: ['up']);

        $middleware->validateCsrfTokens(except: [
            'api/webhook/deploy',
        ]);

        $middleware->encryptCookies(except: [
            'key',
        ]);

        // Global web middleware — Inertia, security headers, maintenance, and account status check
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \App\Http\Middleware\CheckMaintenanceMode::class,
            \App\Http\Middleware\SecurityHeaders::class,
            \App\Http\Middleware\CheckAccountStatus::class,
        ]);

        $middleware->alias([
            'role'           => \App\Http\Middleware\RoleMiddleware::class,
            'security'       => \App\Http\Middleware\SecurityHeaders::class,
            'account.active' => \App\Http\Middleware\CheckAccountStatus::class,
        ]);

        $middleware->throttleApi();
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->respond([ErrorPage::class, 'respond']);
    })->create();
