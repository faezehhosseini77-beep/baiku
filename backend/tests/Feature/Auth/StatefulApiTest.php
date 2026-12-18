<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Sanctum SPA wiring (statefulApi): what a browser on the Vite dev server gets, and what everyone else gets.
 * Laravel skips CSRF checks while running tests, so these tests swap in a ValidateCsrfToken that does not,
 * and send cookies exactly as a browser would (raw, still encrypted).
 * Sessions use the real database driver (as in .env), so a session id only finds its own data.
 */
class StatefulApiTest extends TestCase
{
    use RefreshDatabase;

    private const SPA = 'http://localhost:5173';

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);

        // Sanctum uses config('sanctum.middleware.validate_csrf_token') = ValidateCsrfToken
        $this->app->bind(ValidateCsrfToken::class, CsrfCheckedEvenInTests::class);

        // A write route under the real api group, only for this test.
        Route::middleware('api')->post('/api/v1/__csrf-probe', fn () => response()->json(['ok' => true]));
    }

    /**
     * Inside one test every request shares the app and its session Store object, which would carry
     * the previous request's attributes (and CSRF token) over. A real request starts a new PHP process,
     * so drop the Store before each request and let it read only its own row from the database.
     */
    private function freshSessionStore(): void
    {
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
    }

    /** @return array{session: string, xsrf: string} raw cookie values as the browser stores them */
    private function csrfCookies(string $origin = self::SPA): array
    {
        $this->freshSessionStore();
        $response = $this->withHeaders(['Origin' => $origin, 'Referer' => $origin.'/baiku/'])->get('/sanctum/csrf-cookie');
        $response->assertNoContent();

        return [
            'session' => $response->getCookie(config('session.cookie'), false)->getValue(),
            'xsrf' => $response->getCookie('XSRF-TOKEN', false)->getValue(),
        ];
    }

    private function probe(array $headers, array $cookies = []): TestResponse
    {
        $this->freshSessionStore();

        // withCredentials: the test client sends no cookies with JSON requests unless asked to,
        // while the SPA's fetch (same-origin) always does.
        return $this->withHeaders(['Accept' => 'application/json', ...$headers])
            ->withCredentials()
            ->withUnencryptedCookies($cookies)
            ->postJson('/api/v1/__csrf-probe');
    }

    public function test_csrf_cookie_route_sets_a_session_and_a_readable_xsrf_cookie(): void
    {
        $response = $this->withHeaders(['Origin' => self::SPA])->get('/sanctum/csrf-cookie');

        $response->assertNoContent();

        $session = $response->getCookie(config('session.cookie'), false);
        $this->assertNotNull($session);
        $this->assertTrue($session->isHttpOnly(), 'session cookie is never readable by JavaScript');
        $this->assertSame('lax', $session->getSameSite());
        $this->assertNull($session->getDomain(), 'host-only cookie');

        $xsrf = $response->getCookie('XSRF-TOKEN', false);
        $this->assertNotNull($xsrf);
        $this->assertFalse($xsrf->isHttpOnly(), 'the SPA must read it to send X-XSRF-TOKEN');
        $this->assertSame('lax', $xsrf->getSameSite());
    }

    public function test_a_write_from_the_spa_without_a_csrf_token_is_rejected(): void
    {
        $cookies = $this->csrfCookies();

        $this->probe(['Origin' => self::SPA], [config('session.cookie') => $cookies['session']])
            ->assertStatus(419);
    }

    public function test_a_write_from_the_spa_with_a_wrong_csrf_token_is_rejected(): void
    {
        $cookies = $this->csrfCookies();

        $this->probe(['Origin' => self::SPA, 'X-XSRF-TOKEN' => 'forged'], [config('session.cookie') => $cookies['session']])
            ->assertStatus(419);
    }

    public function test_a_write_from_the_spa_with_its_csrf_token_passes(): void
    {
        $cookies = $this->csrfCookies();

        $this->probe(
            ['Origin' => self::SPA, 'X-XSRF-TOKEN' => urldecode($cookies['xsrf'])],
            [config('session.cookie') => $cookies['session'], 'XSRF-TOKEN' => $cookies['xsrf']],
        )->assertOk()->assertJson(['ok' => true]);
    }

    public function test_a_token_from_another_session_is_rejected(): void
    {
        $mine = $this->csrfCookies();
        $other = $this->csrfCookies();

        $this->probe(
            ['Origin' => self::SPA, 'X-XSRF-TOKEN' => urldecode($other['xsrf'])],
            [config('session.cookie') => $mine['session']],
        )->assertStatus(419);
    }

    /*
     * Laravel 13 also accepts a write without a token when the browser itself says the request is
     * same-origin (Sec-Fetch-Site, a header page scripts cannot set). Through the Vite proxy, and later
     * on the real host, the SPA is same-origin. A cross-site page never is, so it still needs the token.
     */
    public function test_a_same_origin_browser_request_passes_without_a_token(): void
    {
        $cookies = $this->csrfCookies();

        $this->probe(['Origin' => self::SPA, 'Sec-Fetch-Site' => 'same-origin'], [config('session.cookie') => $cookies['session']])
            ->assertOk();
    }

    public function test_a_cross_site_or_same_site_browser_request_needs_the_token(): void
    {
        $cookies = $this->csrfCookies();

        foreach (['cross-site', 'same-site', 'none'] as $site) {
            $this->probe(['Origin' => self::SPA, 'Sec-Fetch-Site' => $site], [config('session.cookie') => $cookies['session']])
                ->assertStatus(419);
        }
    }

    public function test_the_127_0_0_1_dev_origin_is_stateful_too(): void
    {
        $this->probe(['Origin' => 'http://127.0.0.1:5173'])->assertStatus(419);
    }

    public function test_other_origins_stay_stateless_no_session_no_csrf(): void
    {
        $response = $this->probe(['Origin' => 'https://evil.example']);

        $response->assertOk();
        $this->assertNull($response->getCookie(config('session.cookie'), false), 'no session for a foreign origin');
        $this->assertNull($response->getCookie('XSRF-TOKEN', false));
    }

    public function test_the_public_catalog_stays_stateless_for_everyone(): void
    {
        $plain = $this->getJson('/api/v1/health');
        $plain->assertOk();
        $this->assertNull($plain->getCookie(config('session.cookie'), false));

        // From the SPA the catalog is still readable without any token (GET is never CSRF-checked).
        $this->withHeaders(['Origin' => self::SPA])->getJson('/api/v1/health')->assertOk();
    }
}

/**
 * ValidateCsrfToken that checks tokens even while PHPUnit runs (Laravel switches it off in tests).
 */
class CsrfCheckedEvenInTests extends ValidateCsrfToken
{
    protected function runningUnitTests()
    {
        return false;
    }
}
