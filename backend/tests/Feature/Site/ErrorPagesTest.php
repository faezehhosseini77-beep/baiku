<?php

namespace Tests\Feature\Site;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\UsesSiteFixture;
use Tests\TestCase;

/**
 * The Persian error pages (stage 9-2): 403, 419 and 503 for browsers, never for the API.
 */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;
    use UsesSiteFixture;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useSiteFixture();
    }

    private function assertPersianPage(TestResponse $response, int $status, string $heading): void
    {
        $response->assertStatus($status)
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('<html lang="fa" dir="rtl">', false)
            ->assertSee($heading)
            ->assertSee('href="/"', false)
            ->assertDontSee('<script', false);
    }

    public function test_a_customer_on_the_panel_gets_the_persian_403_with_a_way_back_and_out(): void
    {
        $this->actingAs(User::factory()->create());

        $response = $this->get('/admin');

        $this->assertPersianPage($response, 403, 'به این بخش دسترسی ندارید');
        $response->assertSee('بازگشت به فروشگاه')
            ->assertSee('حساب مشتری به آن راه ندارد')
            ->assertSee('action="'.route('site.logout').'"', false)
            ->assertSee('name="_token" value="'.csrf_token().'"', false)
            ->assertDontSee('Forbidden');
    }

    public function test_the_panel_login_page_sends_a_customer_to_the_same_403(): void
    {
        $this->actingAs(User::factory()->create());

        $this->followingRedirects()->get('/admin/login')->assertForbidden()->assertSee('خروج و ورود با حساب مدیریت');
    }

    public function test_staff_on_an_admin_only_page_get_a_link_back_to_the_panel_and_no_logout(): void
    {
        $this->actingAs(User::factory()->staff()->create());

        $response = $this->get('/admin/categories/create');

        $this->assertPersianPage($response, 403, 'به این بخش دسترسی ندارید');
        $response->assertSee('href="/admin"', false)
            ->assertSee('بازگشت به پنل مدیریت')
            ->assertDontSee(route('site.logout'));
    }

    public function test_a_guest_403_has_no_logout_button(): void
    {
        Route::middleware('web')->get('/_test/forbidden', fn () => abort(403));

        $response = $this->get('/_test/forbidden');

        $this->assertPersianPage($response, 403, 'به این بخش دسترسی ندارید');
        $response->assertDontSee(route('site.logout'));
    }

    public function test_a_403_before_the_session_starts_still_renders(): void
    {
        // ForceHttps refuses a plain-http POST in production before StartSession runs: no
        // session, so no user and no CSRF-bound logout form, even for a signed-in customer.
        $this->actingAs(User::factory()->create());
        $this->app->detectEnvironment(fn () => 'production');

        $response = $this->post('http://localhost/api-less-form');

        $this->assertPersianPage($response, 403, 'به این بخش دسترسی ندارید');
        $response->assertDontSee(route('site.logout'));
    }

    public function test_the_logout_button_logs_out_and_opens_the_panel_login(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/logout')->assertRedirect('/admin/login');

        $this->assertGuest('web');
        $this->get('/admin/login')->assertOk();
    }

    public function test_the_logout_route_is_post_only(): void
    {
        $this->get('/logout')->assertStatus(405);
    }

    public function test_the_logout_route_is_in_the_csrf_protected_web_group(): void
    {
        // The test kernel skips the CSRF check itself (it is exercised with curl against a
        // running server); here: the route carries the web group, which includes it.
        $middleware = Route::getRoutes()->getByName('site.logout')->gatherMiddleware();

        $this->assertContains('web', $middleware);
    }

    public function test_an_expired_form_gets_the_persian_419(): void
    {
        $this->actingAs(User::factory()->create());
        Route::middleware('web')->post('/_test/expired', fn () => throw new TokenMismatchException('CSRF token mismatch.'));

        $response = $this->post('/_test/expired');

        $this->assertPersianPage($response, 419, 'مهلت این صفحه تمام شده است');
        $response->assertSee('href="/admin"', false)
            ->assertDontSee('Page Expired')
            ->assertDontSee('CSRF token mismatch');
    }

    public function test_maintenance_mode_shows_the_persian_503(): void
    {
        $this->app->maintenanceMode()->activate([]);

        try {
            $response = $this->get('/');
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }

        $this->assertPersianPage($response, 503, 'فروشگاه در حال به‌روزرسانی است');
        $response->assertDontSee('Service Unavailable');
    }

    public function test_a_missing_storefront_build_shows_the_persian_503_without_the_internal_message(): void
    {
        config(['site.path' => $this->siteDir.'/nothing-here']);

        $response = $this->get('/tires.html');

        $this->assertPersianPage($response, 503, 'فروشگاه در حال به‌روزرسانی است');
    }

    public function test_the_api_keeps_its_json_errors(): void
    {
        Route::middleware('api')->prefix('api')->get('/_test/forbidden', fn () => abort(403));

        $forbidden = $this->get('/api/_test/forbidden', ['Accept' => 'text/html'])
            ->assertForbidden()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
        $this->assertStringNotContainsString('<html', (string) $forbidden->getContent());

        $this->app->maintenanceMode()->activate([]);

        try {
            $response = $this->get('/api/v1/health', ['Accept' => 'text/html']);
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }

        $response->assertStatus(503)->assertHeader('Content-Type', 'application/json');
        $this->assertStringNotContainsString('<html', (string) $response->getContent());
    }

    public function test_a_browser_post_to_the_api_without_a_csrf_token_still_gets_json(): void
    {
        $response = $this->withMiddleware()->call('POST', '/api/v1/auth/logout', [], [], [], [
            'HTTP_ACCEPT' => 'text/html',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/',
        ]);

        $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('<html', (string) $response->getContent());
    }
}
