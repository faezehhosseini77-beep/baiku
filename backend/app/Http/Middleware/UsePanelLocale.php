<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin panel is always Persian (and so right-to-left, from Filament's fa translations),
 * whatever APP_LOCALE is. Only the panel's routes use this; the API keeps its own messages.
 */
class UsePanelLocale
{
    public const LOCALE = 'fa';

    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(self::LOCALE);

        return $next($request);
    }
}
