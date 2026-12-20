<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Production only: every request must arrive over HTTPS (stage 8-1, B-7-5).
 *
 * A GET or HEAD over plain HTTP gets a permanent redirect to the same URL on https.
 * Any other method is refused, not redirected: its body has already crossed the network
 * in the clear, and a redirect would only teach the client to keep doing it.
 * Behind a proxy that terminates TLS, set TRUSTED_PROXIES (config/trustedproxy.php).
 */
class ForceHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->isProduction() || $request->secure()) {
            return $next($request);
        }

        if ($request->isMethodSafe()) {
            return redirect()->secure($request->getRequestUri(), 301);
        }

        abort(403, 'این درخواست فقط از راه HTTPS پذیرفته می‌شود.');
    }
}
