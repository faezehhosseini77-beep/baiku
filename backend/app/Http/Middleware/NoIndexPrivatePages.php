<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps private pages and raw API answers out of search results. The catalog API is open in
 * robots.txt, because Google needs it to draw the product pages, but it is not a page itself.
 */
class NoIndexPrivatePages
{
    private const PATHS = [
        'admin', 'admin/*', 'api/*', 'sanctum/*', 'payments/*', 'livewire*',
        'checkout.html', 'account.html', 'payment-result.html',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->is(...self::PATHS)) {
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        return $response;
    }
}
