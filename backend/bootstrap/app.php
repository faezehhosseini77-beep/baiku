<?php

use App\Http\Middleware\ForceHttps;
use App\Http\Middleware\SecurityHeaders;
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
        // Sanctum SPA: requests from a SANCTUM_STATEFUL_DOMAINS origin (the Vite dev server,
        // later the real host) get cookies, a session and CSRF protection on /api.
        // Every other caller stays stateless, as the public catalog is today.
        $middleware->statefulApi();

        // The bank posts the customer back from its own site, without our CSRF token. The
        // callback changes nothing on the request's word: it asks the gateway (stage 10-3).
        $middleware->validateCsrfTokens(except: ['payments/callback/*']);

        // Stage 8-1. ForceHttps is appended after TrustProxies, so request->secure() honours
        // trusted proxies. SecurityHeaders is the outermost global middleware (stage 9-2), so it
        // also wraps ForceHttps' redirect and the maintenance-mode 503, which stops a request
        // before any later global middleware runs.
        $middleware->prepend(SecurityHeaders::class);
        $middleware->append(ForceHttps::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
