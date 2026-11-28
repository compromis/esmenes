<?php

use App\Http\Middleware\UserCanAttendAssembly;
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
        // Sanctum SPA (cookie) authentication for first-party frontends,
        // plus the "api" rate limiter defined in AppServiceProvider.
        $middleware->statefulApi();
        $middleware->throttleApi();

        // The API is consumed with bearer tokens from the Nuxt frontend.
        $middleware->preventRequestForgery(except: [
            'api/*',
        ]);

        // There is no login route: unauthenticated API requests get a 401 response.
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api/*') ? null : route('login'),
        );

        $middleware->alias([
            'assembly' => UserCanAttendAssembly::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
