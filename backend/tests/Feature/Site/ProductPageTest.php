<?php

namespace Tests\Feature\Site;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesSiteFixture;
use Tests\TestCase;

class ProductPageTest extends TestCase
{
    use RefreshDatabase;
    use UsesSiteFixture;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useSiteFixture();
    }

    public function test_a_visible_product_gets_the_product_page(): void
    {
        $product = Product::factory()->tire()->create(['slug' => 'kenda-k270']);
        $this->assertTrue(Product::query()->visible()->whereKey($product->id)->exists());

        $response = $this->get('/product/kenda-k270')->assertOk();

        $this->assertStringContainsString('/site/assets/main-fixture.js', $response->getContent()); // its head: SeoTest
        $response->assertHeader('Content-Type', 'text/html; charset=UTF-8');
        $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_a_variant_query_is_allowed(): void
    {
        Product::factory()->tire()->create(['slug' => 'kenda-k270']);

        $this->get('/product/kenda-k270?variant=12')->assertOk();
    }

    public function test_a_missing_product_is_a_real_404_that_still_shows_the_storefront_page(): void
    {
        $response = $this->get('/product/no-such-tire')->assertNotFound();

        // The page's script asks the API and shows the storefront's own "not found" message.
        $this->assertStringContainsString('/site/assets/main-fixture.js', $response->getContent());
        $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
        $response->assertHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    /**
     * @return array<string, array{\Closure(): void}>
     */
    public static function hiddenProducts(): array
    {
        return [
            'archived product' => [fn () => Product::factory()->tire()->inactive()->create(['slug' => 'hidden-tire'])],
            'no active variant' => [function () {
                $product = Product::factory()->tire()->create(['slug' => 'hidden-tire']);
                $product->variants()->update(['is_active' => false]);
            }],
            'hidden category' => [function () {
                $product = Product::factory()->tire()->create(['slug' => 'hidden-tire']);
                Category::query()->whereKey($product->category_id)->update(['is_active' => false]);
            }],
        ];
    }

    #[DataProvider('hiddenProducts')]
    public function test_a_product_customers_cannot_see_is_a_404(\Closure $make): void
    {
        $make();
        $this->assertTrue(Product::query()->where('slug', 'hidden-tire')->exists());
        $this->assertFalse(Product::query()->visible()->where('slug', 'hidden-tire')->exists());

        $this->get('/product/hidden-tire')->assertNotFound();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badSlugs(): array
    {
        return [
            'empty' => ['/product/'],
            'nested' => ['/product/a/b'],
            'traversal' => ['/product/..%2f.env'],
            'dot' => ['/product/kenda.k270'],
            'space' => ['/product/kenda%20k270'],
            'too long' => ['/product/'.str_repeat('a', 256)],
        ];
    }

    #[DataProvider('badSlugs')]
    public function test_a_malformed_slug_is_a_404_without_a_database_lookup(string $uri): void
    {
        $productQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$productQueries) {
            $productQueries += str_contains($query->sql, '`products`') ? 1 : 0;
        });

        $this->get($uri)->assertNotFound();

        $this->assertSame(0, $productQueries, 'the route pattern rejects it before any lookup');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function legacyLinks(): array
    {
        return [
            'id' => ['/product.html?id=kenda-k270', '/product/kenda-k270'],
            'slug' => ['/product.html?slug=kenda-k270', '/product/kenda-k270'],
            'variant kept' => ['/product.html?id=kenda-k270&variant=12', '/product/kenda-k270?variant=12'],
            'unknown slug still redirects' => ['/product.html?id=no-such-tire', '/product/no-such-tire'],
        ];
    }

    #[DataProvider('legacyLinks')]
    public function test_old_product_links_get_a_permanent_redirect(string $old, string $new): void
    {
        $this->get($old)
            ->assertStatus(301)
            ->assertRedirect($new)
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableLegacyLinks(): array
    {
        return [
            'no id' => ['/product.html'],
            'empty id' => ['/product.html?id='],
            'array id' => ['/product.html?id[]=x'],
            'off-site redirect attempt' => ['/product.html?id=//evil.example'],
            'scheme in id' => ['/product.html?id=https://evil.example'],
            'traversal' => ['/product.html?id=../../.env'],
        ];
    }

    #[DataProvider('unusableLegacyLinks')]
    public function test_an_old_link_without_a_usable_slug_is_a_404_never_a_redirect(string $uri): void
    {
        $this->get($uri)->assertNotFound()->assertHeaderMissing('Location');
    }
}
