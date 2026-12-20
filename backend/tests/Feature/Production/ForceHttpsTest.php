<?php

namespace Tests\Feature\Production;

use App\Providers\AppServiceProvider;
use Tests\TestCase;

class ForceHttpsTest extends TestCase
{
    public function test_outside_production_plain_http_is_served(): void
    {
        $this->get('http://localhost/api/v1/health')->assertOk();
    }

    public function test_in_production_a_plain_http_get_is_redirected_to_https_with_its_query(): void
    {
        $this->inProduction();

        $this->get('http://localhost/api/v1/health?probe=1')
            ->assertStatus(301)
            ->assertRedirect('https://localhost/api/v1/health?probe=1')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_in_production_a_plain_http_post_is_refused_not_redirected(): void
    {
        $this->inProduction();

        $this->postJson('http://localhost/api/v1/cart/quote', ['items' => []])
            ->assertForbidden()
            ->assertHeaderMissing('Location');
    }

    public function test_in_production_https_is_served(): void
    {
        $this->inProduction();

        $this->get('https://localhost/api/v1/health')->assertOk();
    }

    public function test_a_forwarded_proto_counts_only_from_a_trusted_proxy(): void
    {
        $this->inProduction();
        $behindProxy = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_PROTO' => 'https'];

        // Untrusted: anyone could send the header, so it is ignored.
        $this->withServerVariables($behindProxy)->get('http://localhost/api/v1/health')->assertStatus(301);

        config(['trustedproxy.proxies' => ['10.0.0.5']]);
        $this->withServerVariables($behindProxy)->get('http://localhost/api/v1/health')->assertOk();
    }

    public function test_the_trusted_proxy_setting_is_read_from_the_environment(): void
    {
        $load = function (string $value): mixed {
            putenv("TRUSTED_PROXIES={$value}");
            $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = $value;

            try {
                return require base_path('config/trustedproxy.php');
            } finally {
                putenv('TRUSTED_PROXIES');
                unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
            }
        };

        $this->assertNull($load('')['proxies'], 'empty: no proxy trusted');
        $this->assertSame('*', $load('*')['proxies']);
        $this->assertSame(['10.0.0.5', '10.0.0.6'], $load(' 10.0.0.5, 10.0.0.6 ,')['proxies']);
    }

    public function test_in_production_generated_urls_use_https(): void
    {
        $this->assertStringStartsWith('http://', url('/tires.html'), 'outside production the scheme is left alone');

        $this->inProduction();
        (new AppServiceProvider($this->app))->boot();

        $this->assertStringStartsWith('https://', url('/tires.html'));
        $this->assertStringStartsWith('https://', route('api.v1.health'));
    }

    private function inProduction(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->assertTrue($this->app->isProduction());
    }
}
