<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Auth\AuthenticationException;
use App\Helpers\ApiResponse;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        api: __DIR__.'/../routes/api.php',
        health: '/up',
    )
    ->withMiddleware(function ($middleware) {
        // [Kiran-Designx | 2026-06-25] Appended CheckUserActive to revoke sessions for disabled/deleted users on every API hit
        $middleware->api(append: [
            \App\Http\Middleware\LogHttpRequest::class,
            \App\Http\Middleware\CheckUserActive::class,
        ]);

        $middleware->alias([
            'admin' => \App\Http\Middleware\AdminMiddleware::class,
            'can_delete' => \App\Http\Middleware\CanDeleteMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //@kiran@17032026 - Custom message for unauthenticated users
        $exceptions->render(function (AuthenticationException $exception, $request) {
            return ApiResponse::error('Unauthenticated',401);
        });
    })->create();
