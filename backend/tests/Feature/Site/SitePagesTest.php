<?php

namespace Tests\Feature\Site;

use App\Http\Controllers\Site\PageController;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\UsesSiteFixture;
use Tests\TestCase;

class SitePagesTest extends TestCase
{
    use UsesSiteFixture;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useSiteFixture();
    }

    public function test_product_html_is_not_a_plain_page_any_more(): void
    {
        // It has its own routes since stage 8-4 (ProductPageTest): a 301, never the bare page.
        $this->assertNotContains('product.html', PageController::pageNames());
        $this->get('/product.html')->assertNotFound();
    }

    public function test_the_whitelist_is_the_fourteen_storefront_pages(): void
    {
        $this->assertSame([
            'index.html', 'tires.html', 'oils.html', 'parts.html', 'accessories.html', 'others.html',
            'product.html', 'guide.html', 'about.html', 'contact.html', 'terms.html', 'privacy.html',
            'checkout.html', 'account.html', 'payment-result.html',
        ], array_values(array_unique(config('site.pages'))));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function pages(): array
    {
        return [
            'home' => ['/', 'index.html'],
            'home by name' => ['/index.html', 'index.html'],
            'tires' => ['/tires.html', 'tires.html'],
            'oils' => ['/oils.html', 'oils.html'],
            'parts' => ['/parts.html', 'parts.html'],
            'accessories' => ['/accessories.html', 'accessories.html'],
            'others' => ['/others.html', 'others.html'],
            'guide' => ['/guide.html', 'guide.html'],
            'about' => ['/about.html', 'about.html'],
            'contact' => ['/contact.html', 'contact.html'],
            'terms' => ['/terms.html', 'terms.html'],
            'privacy' => ['/privacy.html', 'privacy.html'],
            'checkout' => ['/checkout.html', 'checkout.html'],
            'account' => ['/account.html?order=BK-0000000000', 'account.html'],
            'payment result' => ['/payment-result.html?order=BK-0000000000', 'payment-result.html'],
        ];
    }

    #[DataProvider('pages')]
    public function test_each_page_is_served_from_the_build_with_no_cache(string $uri, string $file): void
    {
        $response = $this->get($uri)->assertOk();

        $this->assertSame($this->fixtureHtml($file), $response->streamedContent());
        $response->assertHeader('Content-Type', 'text/html; charset=UTF-8');
        $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));

        foreach (SecurityHeaders::HEADERS as $name => $value) {
            $response->assertHeader($name, $value);
        }
    }

    public function test_head_is_answered_and_other_methods_are_not(): void
    {
        $this->call('HEAD', '/tires.html')->assertOk();
        $this->post('/tires.html')->assertStatus(405);
        $this->post('/')->assertStatus(405);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownPaths(): array
    {
        return [
            'no such page' => ['/blog.html'],
            'no extension' => ['/tires'],
            'other case' => ['/TIRES.html'],
            'cart page does not exist' => ['/cart'],
            'nested' => ['/x/tires.html'],
            'site folder name' => ['/site'],
            'php file' => ['/index.php.html'],
        ];
    }

    #[DataProvider('unknownPaths')]
    public function test_anything_else_is_a_real_404(string $uri): void
    {
        $this->get($uri)->assertNotFound();
    }

    public function test_a_file_in_the_build_folder_is_not_served_unless_it_is_whitelisted(): void
    {
        File::put($this->siteDir.'/secret.html', 'SECRET-PAGE');
        File::put($this->siteDir.'/.env', 'APP_KEY=SECRET-KEY');

        $this->get('/secret.html')->assertNotFound();
        $this->get('/.env')->assertNotFound();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function traversal(): array
    {
        return [
            'dot dot' => ['/../.env'],
            'encoded dots' => ['/%2e%2e/.env'],
            'encoded slash' => ['/..%2f.env'],
            'fully encoded' => ['/%2e%2e%2f%2e%2e%2f.env'],
            'after a page' => ['/tires.html/../../.env'],
            'into the backend' => ['/%2e%2e/%2e%2e/backend/.env'],
            'backslash' => ['/..%5c.env'],
            'null byte' => ['/tires.html%00.env'],
        ];
    }

    #[DataProvider('traversal')]
    public function test_path_traversal_never_reaches_a_file(string $uri): void
    {
        // Bait one and two levels above the build folder (inside the fixture's own temp root).
        File::put($this->siteDir.'/../.env', 'APP_KEY=SECRET-KEY');
        File::put($this->siteDir.'/../../.env', 'APP_KEY=SECRET-KEY');

        $response = $this->get($uri);

        $this->assertContains($response->status(), [400, 404], "{$uri} got {$response->status()}");
        $content = $response->baseResponse instanceof BinaryFileResponse
            ? $response->streamedContent() : (string) $response->getContent();
        $this->assertStringNotContainsString('SECRET-KEY', $content);
        $this->assertStringNotContainsString('APP_KEY', $content);
    }

    public function test_a_missing_build_answers_503_not_a_blank_page(): void
    {
        config(['site.path' => $this->siteDir.'/not-built']);

        $this->get('/tires.html')->assertStatus(503);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function reservedPaths(): array
    {
        return [
            'panel' => ['/admin/login', 200],
            'panel root' => ['/admin', 302],
            'api' => ['/api/v1/health', 200],
            'sanctum' => ['/sanctum/csrf-cookie', 204],
            'framework health' => ['/up', 200],
            'uploads stay with the web server' => ['/uploads/0000/card.webp', 404],
            'site assets stay with the web server' => ['/site/assets/main.js', 404],
        ];
    }

    #[DataProvider('reservedPaths')]
    public function test_reserved_paths_keep_their_own_behaviour(string $uri, int $status): void
    {
        $response = $this->get($uri)->assertStatus($status);

        $this->assertStringNotContainsString('FIXTURE', (string) $response->getContent());
    }

    public function test_no_registered_route_is_taken_over_by_the_storefront(): void
    {
        $reserved = 0;

        foreach (Route::getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), 'site.') || ! in_array('GET', $route->methods(), true)) {
                continue;
            }

            // A parameter with a pattern gets a value that fits it (e.g. a 40-character token).
            $uri = '/'.ltrim(preg_replace_callback('/\{([^}:?]+)[^}]*\}/', function (array $m) use ($route) {
                $pattern = $route->wheres[$m[1]] ?? null;

                return $pattern === null ? 'x' : collect(['x', str_repeat('a', 40), 'SBX'.str_repeat('a', 32), '1', 'orders'])->first(fn (string $v) => preg_match('/^'.$pattern.'$/', $v)) ?? 'x';
            }, $route->uri()), '/');
            $matched = Route::getRoutes()->match(Request::create($uri));

            $this->assertFalse(str_starts_with((string) $matched->getName(), 'site.'), "{$uri} would be served by the storefront");
            $reserved++;
        }

        $this->assertGreaterThan(20, $reserved, 'panel, Livewire, Filament, API and Sanctum routes were checked');

        foreach (['livewire', 'filament', 'admin', 'api', 'sanctum'] as $prefix) {
            $this->assertNotEmpty(
                array_filter(iterator_to_array(Route::getRoutes()), fn ($r) => str_starts_with($r->uri(), $prefix)),
                "a {$prefix} route exists and was part of the check",
            );
        }
    }
}
