<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in routes work only for the site itself: a request from a SANCTUM_STATEFUL_DOMAINS
 * origin, which statefulApi() gives a session and CSRF protection. Any other caller
 * (another site, a script without the Origin of the site) gets 403 instead of a
 * session it could not use safely.
 */
class RequireSpaSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return response()->json(['message' => 'ورود و ثبت‌نام فقط از خود سایت ممکن است.'], 403);
        }

        return $next($request);
    }
}
