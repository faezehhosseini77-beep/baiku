<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Support\TestImages;
use Tests\TestCase;

/**
 * Photos in the public API: the main photo on each card, every photo in order on the product
 * page, only the public WebP URLs, and a query count that does not depend on how many
 * products or photos there are.
 */
class ProductImagesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<UploadedFile> kept so their temp files live until the test ends */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media-originals');
        Storage::fake('uploads', ['url' => '/uploads']);
    }

    public function test_cards_show_the_main_photo_and_null_without_photos(): void
    {
        $category = Category::factory()->tire()->create(['slug' => 'img-tires']);
        $with = $this->tire('with-photos', $category, photos: 2);
        $without = $this->tire('no-photos', $category);

        $cards = collect($this->getJson('/api/v1/products?category=img-tires')->assertOk()->json('data'))->keyBy('slug');

        $main = $with->getMedia(Product::PHOTOS)->first();
        $this->assertSame("/uploads/{$main->uuid}/card.webp", $cards['with-photos']['image']);
        $this->assertNull($cards['no-photos']['image']);
        $this->assertArrayNotHasKey('images', $cards['with-photos'], 'the list carries only the main photo');
    }

    public function test_the_product_page_lists_every_photo_in_order(): void
    {
        $product = $this->tire('ordered', photos: 3);
        $uuids = $product->getMedia(Product::PHOTOS)->pluck('uuid')->all();

        // move the last photo to the front
        $ids = $product->getMedia(Product::PHOTOS)->pluck('id')->all();
        Media::setNewOrder([$ids[2], $ids[0], $ids[1]]);

        $json = $this->getJson('/api/v1/products/ordered')->assertOk()->json('data');

        $expected = [$uuids[2], $uuids[0], $uuids[1]];
        $this->assertSame(
            array_map(fn ($uuid) => ['card' => "/uploads/{$uuid}/card.webp", 'large' => "/uploads/{$uuid}/large.webp"], $expected),
            $json['images'],
        );
        $this->assertSame($json['images'][0]['card'], $json['image'], 'the first photo is the main one');

        $this->assertSame([], $this->getJson('/api/v1/products/'.$this->tire('bare')->slug)->json('data.images'));
    }

    public function test_only_public_webp_urls_are_exposed(): void
    {
        $product = $this->tire('private-check', photos: 1);
        $media = $product->getFirstMedia(Product::PHOTOS);

        $body = $this->getJson('/api/v1/products/private-check')->getContent();

        $this->assertStringNotContainsString($media->file_name, $body);
        $this->assertStringNotContainsString('media-originals', $body);
        $this->assertStringNotContainsString('"id":'.$media->id.',"', $body);
        $this->assertStringNotContainsString('.png', $body);

        // a photo whose WebP sizes were not made is left out instead of pointing at nothing
        $media->forceFill(['generated_conversions' => ['card' => true, 'large' => false]])->save();
        $this->assertSame([], $this->getJson('/api/v1/products/private-check')->json('data.images'));
        $this->assertNull($this->getJson('/api/v1/products/private-check')->json('data.image'));
    }

    public function test_query_counts_do_not_grow_with_products_or_photos(): void
    {
        $category = Category::factory()->tire()->create(['slug' => 'count-tires']);
        $this->tire('count-a', $category);

        $listOne = $this->queriesFor('/api/v1/products?category=count-tires');
        $showBare = $this->queriesFor('/api/v1/products/count-a');

        foreach (['count-b', 'count-c', 'count-d'] as $slug) {
            $this->tire($slug, $category, photos: 3);
        }
        $this->tire('count-full', $category, photos: Product::MAX_PHOTOS);

        $this->assertSame($listOne, $this->queriesFor('/api/v1/products?category=count-tires'), 'list: 1 product, no photos vs 5 products, 17 photos');
        $this->assertSame($showBare, $this->queriesFor('/api/v1/products/count-full'), 'product page: no photos vs 8 photos');
    }

    /* ---------- helpers ---------- */

    private function tire(string $slug, ?Category $category = null, int $photos = 0): Product
    {
        $product = Product::factory()->tire()->create([
            'slug' => $slug,
            'category_id' => ($category ?? Category::factory()->tire()->create())->id,
        ]);

        for ($i = 0; $i < $photos; $i++) {
            $this->files[] = $file = TestImages::png("{$slug}-{$i}.png", rgb: [($i * 40) % 255, 100, 100]);
            $product->addPhoto($file->getRealPath());
        }

        return $product->fresh();
    }

    private function queriesFor(string $uri): int
    {
        $this->app['cache']->store()->flush(); // keep the per-minute limiter out of the way

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($uri)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
