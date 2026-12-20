<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . "/../routes/web.php",
        api: __DIR__ . "/../routes/api.php",
        commands: __DIR__ . "/../routes/console.php",
        health: "/up",
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // HTTPS diterminasi di gateway (Caddy) → nginx → PHP. Percayai header
        // X-Forwarded-* agar URL yang dibuat Laravel memakai https.
        $middleware->trustProxies(at: "*");

        // No stateful middleware for pure token-based API
        // Remove EnsureFrontendRequestsAreStateful to avoid CSRF requirement

        // Tidak ada halaman login di backend: tamu di /api/* harus dapat
        // 401 JSON, bukan 500 "Route [login] not defined".
        $middleware->redirectGuestsTo(
            fn(Request $request) => $request->is("api/*") ? null : "/",
        );

        // Klinik aktif per request (multi-tenant), sebelum route-model binding
        $middleware->appendToGroup("api", \App\Http\Middleware\ResolveClinic::class);
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\ResolveClinic::class,
        );

        $middleware->alias([
            "clinic" => \App\Http\Middleware\RequireClinic::class,
            "module" => \App\Http\Middleware\EnsureModuleEnabled::class,
            "platform" => \App\Http\Middleware\EnsurePlatformAdmin::class,
            "role" => \App\Http\Middleware\EnsureUserHasRole::class,
            "active" => \App\Http\Middleware\EnsureUserIsActive::class,
        ]);

        // Check active/role before route-model binding, so unauthorized users
        // get 403 instead of learning whether a record exists (404).
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\EnsureUserIsActive::class,
        );
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\EnsureUserHasRole::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Return JSON for API requests
        $exceptions->shouldRenderJsonWhen(function (
            Request $request,
            Throwable $e,
        ) {
            return $request->is("api/*") || $request->expectsJson();
        });
    })
    ->create();
