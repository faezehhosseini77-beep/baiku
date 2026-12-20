<?php

namespace Tests\Feature\Production;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesSiteFixture;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use UsesSiteFixture;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useSiteFixture();
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function responses(): array
    {
        return [
            'api' => ['/api/v1/health', 200],
            'api error' => ['/api/v1/does-not-exist', 404],
            'web page' => ['/', 200],
            'panel' => ['/admin/login', 200],
            'framework health' => ['/up', 200],
        ];
    }

    #[DataProvider('responses')]
    public function test_every_response_carries_the_security_headers(string $uri, int $status): void
    {
        $response = $this->get($uri)->assertStatus($status);

        $this->assertSecurityHeaders($response);
    }

    public function test_no_csp_or_hsts_yet(): void
    {
        $this->get('/api/v1/health')
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_a_header_set_by_the_route_is_kept(): void
    {
        Route::get('/__frame-deny', fn () => response('x')->header('X-Frame-Options', 'DENY'));

        $this->get('/__frame-deny')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    private function assertSecurityHeaders(TestResponse $response): void
    {
        foreach (SecurityHeaders::HEADERS as $name => $value) {
            $response->assertHeader($name, $value);
        }

        $this->assertSame([
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'SAMEORIGIN',
        ], SecurityHeaders::HEADERS);
    }
}
