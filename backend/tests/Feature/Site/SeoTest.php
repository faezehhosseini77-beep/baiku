<?php

namespace Tests\Feature\Site;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\UsesSiteFixture;
use Tests\TestCase;

/** The head of product pages, the sitemap, and what stays out of search results. */
class SeoTest extends TestCase
{
    use RefreshDatabase;
    use UsesSiteFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useSiteFixture();
        Storage::fake('media-originals');
        Storage::fake('uploads', ['url' => '/uploads']);
        File::put($this->siteDir.'/product.html', '<html><head><meta name="description" content="GENERAL" /><title>GENERAL</title></head><body></body></html>');
    }

    private function product(array $attributes = [], array $variant = []): Product
    {
        $product = Product::factory()->tire()->create([
            'slug' => 'kenda', 'name' => 'لاستیک کندا', 'description' => null,
            'brand_id' => Brand::factory()->create(['name' => 'کندا'])->id, ...$attributes,
        ]);
        $product->variants()->firstOrFail()->update(['label' => '90/90-17', 'sku' => 'K-1', 'price' => 1_500_000, 'stock_quantity' => 4, ...$variant]);

        return $product;
    }

    /** @return array<string, mixed> */
    private function schema(string $html): array
    {
        $this->assertSame(1, preg_match('/<script type="application\/ld\+json">(.+?)<\/script>/s', $html, $match));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_a_product_page_has_its_own_title_preview_and_canonical(): void
    {
        $this->product();
        $html = $this->get('/product/kenda?variant=5')->assertOk()->getContent();

        $this->assertStringNotContainsString('GENERAL', $html);
        $this->assertSame(1, substr_count($html, '<title>'));
        $this->assertStringContainsString('<title>خرید لاستیک کندا | بایکو BAIKU</title>', $html);
        $this->assertStringContainsString('<meta name="description" content="لاستیک کندا، برند کندا، 90/90-17. قیمت، موجودی', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://baikucyclet.com/product/kenda" />', $html);
        $this->assertStringContainsString('<meta property="og:url" content="https://baikucyclet.com/product/kenda" />', $html);
        $this->assertStringContainsString('<meta property="og:image" content="https://baikucyclet.com/og-image.jpg" />', $html);
        $this->assertStringNotContainsString('noindex', $html);

        // Another spelling of the address points to the same page.
        $this->assertStringContainsString('href="https://baikucyclet.com/product/kenda"', $this->get('/product/KENDA')->getContent());
        $this->assertGreaterThan(10_000, filesize(public_path('og-image.jpg')));
    }

    public function test_google_gets_the_price_in_rials_and_the_stock_without_its_count(): void
    {
        $product = $this->product(['description' => "لاستیک جلو\nبا آج جاده"]);
        $data = $this->schema($this->get('/product/kenda')->getContent());

        $this->assertSame(['Product', 'لاستیک کندا', 'لاستیک جلو با آج جاده', 'K-1'], [$data['@type'], $data['name'], $data['description'], $data['sku']]);
        $this->assertSame(['@type' => 'Brand', 'name' => 'کندا'], $data['brand']);
        $this->assertSame([15_000_000, 'IRR', 'https://schema.org/InStock'], [$data['offers']['price'], $data['offers']['priceCurrency'], $data['offers']['availability']]);

        ProductVariant::factory()->for($product)->create(['price' => 1_800_000, 'cost_price' => 777_123, 'stock_quantity' => 0, 'is_active' => true, 'sort_order' => 9]);
        ProductVariant::factory()->for($product)->create(['price' => 1, 'is_active' => false]);
        $html = $this->get('/product/kenda')->getContent();
        $offers = $this->schema($html)['offers'];
        $this->assertSame(['AggregateOffer', 15_000_000, 18_000_000, 2], [$offers['@type'], $offers['lowPrice'], $offers['highPrice'], $offers['offerCount']]);
        $this->assertSame('https://schema.org/OutOfStock', $offers['offers'][1]['availability']);
        $this->assertStringNotContainsString('777123', $html);
    }

    public function test_the_main_photo_is_the_preview_with_a_full_address(): void
    {
        $file = UploadedFile::fake()->image('a.jpg', 800, 800); // deleted when the variable goes
        $this->product()->addPhoto($file->getRealPath());
        $html = $this->get('/product/kenda')->getContent();

        $this->assertSame(1, preg_match('#property="og:image" content="(https://baikucyclet\.com/uploads/[^"]+\.webp)"#', $html, $match));
        $this->assertSame([$match[1]], $this->schema($html)['image']);
    }

    public function test_text_of_a_product_cannot_break_out_of_the_tags(): void
    {
        $this->product(['name' => 'A "$1" \1 & </title><script>alert(1)</script>', 'description' => '</script><img src=x onerror=alert(1)> "متن"']);
        $html = $this->get('/product/kenda')->getContent();

        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('<title>خرید A &quot;$1&quot; \1 &amp; alert(1) | بایکو BAIKU</title>', $html);
        // Decodes only when nothing in the text closed the script tag early.
        $this->schema($html);
    }

    public function test_a_long_description_is_cut_between_words(): void
    {
        $this->product(['description' => str_repeat('توضیح ', 100)]);
        preg_match('/<meta name="description" content="([^"]+)"/', $this->get('/product/kenda')->getContent(), $match);

        $this->assertLessThanOrEqual(161, mb_strlen($match[1]));
        $this->assertStringEndsWith('توضیح…', $match[1]);
    }

    public function test_demo_and_missing_products_stay_out_of_google(): void
    {
        $this->product(['is_demo' => true]);
        $html = $this->get('/product/kenda')->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="robots" content="noindex" />', $html);
        $this->assertStringNotContainsString('ld+json', $html);
        $this->assertStringNotContainsString('kenda', $this->get('/sitemap.xml')->getContent());

        $html = $this->get('/product/none')->assertNotFound()->getContent();
        $this->assertStringContainsString('<title>محصول پیدا نشد | بایکو BAIKU</title>', $html);
        $this->assertStringContainsString('noindex', $html);
        $this->assertStringNotContainsString('canonical', $html);
    }

    public function test_the_sitemap_lists_the_public_pages_and_visible_products(): void
    {
        $product = $this->product();
        Product::factory()->tire()->inactive()->create(['slug' => 'hidden']);
        $product->variants()->update(['updated_at' => '2030-01-02 03:04:05']);

        $response = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $this->assertSame([], $response->headers->getCookies());
        $xml = simplexml_load_string($response->getContent());
        $urls = array_map(fn ($url) => (string) $url->loc, iterator_to_array($xml->url, false));

        $this->assertSame(array_map(fn (string $path) => 'https://baikucyclet.com'.$path, [
            '/', '/tires.html', '/oils.html', '/guide.html', '/about.html', '/contact.html', '/terms.html', '/privacy.html', '/product/kenda',
        ]), $urls);
        $this->assertStringContainsString('<lastmod>2030-01-02T03:04:05+03:30</lastmod>', $response->getContent());

        foreach (array_slice($urls, 0, 8) as $url) {
            $this->get(parse_url($url, PHP_URL_PATH))->assertOk()->assertHeaderMissing('X-Robots-Tag');
        }
        $product->update(['is_active' => false]);
        $this->assertStringNotContainsString('kenda', $this->get('/sitemap.xml')->getContent());

        $parts = Category::factory()->create(['slug' => 'parts', 'kind' => 'part']);
        $part = Product::factory()->has(ProductVariant::factory(), 'variants')->create(['category_id' => $parts->id, 'slug' => 'brake']);
        $this->assertStringContainsString('/parts.html</loc>', $this->get('/sitemap.xml')->getContent());
        $part->update(['is_active' => false]);
        $this->assertStringNotContainsString('/parts.html', $this->get('/sitemap.xml')->getContent());
    }

    public function test_private_pages_and_the_api_send_noindex(): void
    {
        foreach (['/admin/login', '/admin', '/checkout.html', '/account.html', '/payment-result.html', '/api/v1/products', '/api/v1/me'] as $uri) {
            $this->get($uri)->assertHeader('X-Robots-Tag', 'noindex');
        }
    }
}
