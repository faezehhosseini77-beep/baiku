<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A small, tested set of security headers on every Laravel response (stage 8-1).
 *
 * No Content-Security-Policy yet (a guessed policy breaks Filament or Livewire; B-7-5)
 * and no HSTS until HTTPS on the real host is confirmed (stage 8-6). Files the web
 * server sends itself (public/uploads, public/site/assets) never pass through Laravel,
 * so the same headers must be set in the server config too (docs/deploy.md, stage 8-5).
 * A header a controller already set is left as it is.
 */
class SecurityHeaders
{
    public const HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'X-Frame-Options' => 'SAMEORIGIN',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
