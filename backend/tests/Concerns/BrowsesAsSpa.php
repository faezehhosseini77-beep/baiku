<?php

namespace Tests\Concerns;

use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;

/**
 * Requests as the SPA's browser makes them: Origin of the Vite dev server, JSON, and a cookie jar
 * that keeps the raw (encrypted) cookies the server sets, as a browser does.
 *
 * Uses the real database session driver, and a fresh session Store before every request: inside one
 * test all requests share the app, and a reused Store (or auth guard) would carry the previous request's
 * session data and signed-in user over.
 */
trait BrowsesAsSpa
{
    protected string $spaOrigin = 'http://localhost:5173';

    /** @var array<string, string> raw cookie values by name */
    protected array $jar = [];

    protected function useDatabaseSessions(): void
    {
        config(['session.driver' => 'database']);
    }

    protected function freshSessionStore(): void
    {
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        // The guard caches the signed-in user; a real request starts without one.
        $this->app['auth']->forgetGuards();
    }

    protected function spa(string $method, string $uri, array $data = [], ?string $origin = null): TestResponse
    {
        $this->freshSessionStore();

        $origin ??= $this->spaOrigin;
        $response = $this->withHeaders(['Origin' => $origin, 'Referer' => $origin.'/baiku/', 'Accept' => 'application/json'])
            ->withCredentials()
            ->withUnencryptedCookies($this->jar)
            ->json($method, $uri, $data);

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared() || $cookie->getValue() === null || $cookie->getValue() === '') {
                unset($this->jar[$cookie->getName()]);
            } else {
                $this->jar[$cookie->getName()] = $cookie->getValue();
            }
        }

        return $response;
    }

    protected function sessionCookie(): ?string
    {
        return $this->jar[config('session.cookie')] ?? null;
    }

    /** The decrypted value of a cookie in the jar (session id, CSRF token), or null. */
    protected function cookieValue(string $name): ?string
    {
        $raw = $this->jar[$name] ?? null;

        return $raw === null ? null : CookieValuePrefix::remove(Crypt::decryptString(urldecode($raw)));
    }

    protected function sessionId(): ?string
    {
        return $this->cookieValue(config('session.cookie'));
    }

    protected function csrfToken(): ?string
    {
        return $this->cookieValue('XSRF-TOKEN');
    }

    /** A different browser: no cookies. */
    protected function newBrowser(): void
    {
        $this->jar = [];
    }
}
