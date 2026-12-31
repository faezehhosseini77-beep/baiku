<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Support\Media\ImageInspector;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Support\TestImages;
use Tests\TestCase;

/**
 * Product photos (B-9 section 4, stage 6 decision 3): the real type is checked from the bytes,
 * the image is decoded, originals stay private under a random name, and only two re-encoded
 * WebP sizes are public. The order set in the panel is the order on the site.
 */
class ProductPhotosTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media-originals');
        Storage::fake('uploads', ['url' => '/uploads']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->staff()->create());
        $this->product = Product::factory()->tire()->create(['slug' => 'photo-tire']);
    }

    public function test_photos_are_stored_privately_and_served_only_as_two_webp_sizes(): void
    {
        $upload = TestImages::jpegWithExif('Ali-Rezaei-home-photo.jpg');
        $this->assertStringContainsString('SECRET-GPS', $upload->getContent());

        $this->edit(['photos' => [$upload]])->assertHasNoFormErrors();

        $media = $this->product->fresh()->getFirstMedia(Product::PHOTOS);
        $this->assertNotNull($media);

        // original: private disk, random name, nothing public
        $this->assertSame('media-originals', $media->disk);
        $this->assertStringNotContainsString('Ali-Rezaei', $media->file_name);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}\.jpg$/', $media->file_name);
        Storage::disk('media-originals')->assertExists($media->getPathRelativeToRoot());

        // public: exactly the two WebP sizes, under the media uuid
        $this->assertEqualsCanonicalizing(
            ["{$media->uuid}/card.webp", "{$media->uuid}/large.webp"],
            Storage::disk('uploads')->allFiles(),
        );

        foreach (['card' => 600, 'large' => 1600] as $size => $max) {
            $webp = Storage::disk('uploads')->get("{$media->uuid}/{$size}.webp");
            $this->assertSame('WEBP', substr($webp, 8, 4), "{$size} is WebP");
            $this->assertStringNotContainsString('SECRET-GPS', $webp, "{$size} has no EXIF");
            [$width, $height] = getimagesizefromstring($webp);
            $this->assertLessThanOrEqual($max, max($width, $height));
            $this->assertLessThanOrEqual(800, $width, 'never enlarged');
        }
    }

    public function test_fake_and_disguised_files_are_refused(): void
    {
        foreach (TestImages::fakes() as $case => $file) {
            $page = $this->edit(['photos' => [$file]])->assertHasFormErrors(['photos']);
            $this->assertNotEmpty($page->errors()->all(), $case);
        }

        // what the browser check showed: a plain Persian message, not a MIME list
        $page = $this->edit(['photos' => [TestImages::fakes()['php named .jpg']]]);
        $this->assertContains(ImageInspector::TYPE_MESSAGE, $page->errors()->all());

        $this->assertSame(0, Media::count());
        $this->assertSame([], Storage::disk('media-originals')->allFiles());
        $this->assertSame([], Storage::disk('uploads')->allFiles());
    }

    public function test_a_heic_photo_is_refused_with_what_to_do_whatever_its_name(): void
    {
        foreach (['IMG_0001.HEIC', 'IMG_0001.jpg'] as $name) {
            $page = $this->edit(['photos' => [TestImages::heic($name)]])->assertHasFormErrors(['photos']);

            $this->assertContains(ImageInspector::TYPE_MESSAGE, $page->errors()->all(), $name);
        }

        foreach (['HEIC', 'PNG یا JPEG ذخیره کنید'] as $part) {
            $this->assertStringContainsString($part, ImageInspector::TYPE_MESSAGE);
        }
        $this->assertSame(0, Media::count());
    }

    public function test_the_form_tells_the_browser_to_shrink_photos_within_the_servers_limits(): void
    {
        $html = $this->get(EditProduct::getUrl(['record' => $this->product]))->assertOk()->getContent();

        $this->assertStringContainsString('window.baikuPhotoField', $html);
        $this->assertSame(1, preg_match('/x-effect="pond &amp;&amp; baikuPhotoField\(\$data, JSON\.parse\(\'(.*?)\'\)\)"|x-effect="pond && baikuPhotoField\(\$data, JSON\.parse\(\'(.*?)\'\)\)"/', $html, $match));
        $options = json_decode(json_decode('"'.end($match).'"'), true);
        $this->assertSame(['maxSide' => 2000, 'minSide' => Product::PHOTO_MIN_SIDE, 'maxBytes' => Product::PHOTO_MAX_BYTES], $options['limits']);
        $this->assertSame(ImageInspector::TYPE_MESSAGE, $options['typeMessage']);
    }

    /** What the browser sends for a cut-out that was too heavy as PNG. */
    public function test_a_transparent_photo_stays_transparent_on_the_site(): void
    {
        foreach (['png', 'webp'] as $format) {
            $this->edit(['photos' => [TestImages::cutOut("cut.{$format}", $format)]])->assertHasNoFormErrors();
        }

        $files = Storage::disk('uploads')->allFiles();
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $image = imagecreatefromstring(Storage::disk('uploads')->get($file));
            $this->assertSame(127, imagecolorsforindex($image, imagecolorat($image, 5, 5))['alpha'], "{$file}: clear corner");
            $this->assertSame(0, imagecolorsforindex($image, imagecolorat($image, intdiv(imagesx($image), 2), intdiv(imagesy($image), 2)))['alpha'], "{$file}: solid middle");
        }
    }

    public function test_size_and_dimension_limits(): void
    {
        $cases = [
            'too small' => TestImages::png('small.png', 299, 400),
            'too large' => TestImages::png('wide.png', 6001, 300),
            'too heavy' => TestImages::png('heavy.png')->size(5 * 1024 + 1),
        ];

        foreach ($cases as $case => $file) {
            $this->edit(['photos' => [$file]])->assertHasFormErrors(['photos']);
        }

        $nine = array_map(fn (int $i) => TestImages::png("p{$i}.png"), range(1, Product::MAX_PHOTOS + 1));
        $this->edit(['photos' => $nine])->assertHasFormErrors(['photos']);

        $this->assertSame(0, Media::count());
    }

    public function test_code_appended_to_a_real_image_does_not_reach_the_public_copy(): void
    {
        $this->edit(['photos' => [TestImages::jpeg('photo.jpg', append: '<?php system($_GET["c"]); ?>')]])
            ->assertHasNoFormErrors();

        $media = Media::sole();
        foreach (Storage::disk('uploads')->allFiles() as $file) {
            $this->assertStringNotContainsString('<?php', Storage::disk('uploads')->get($file), $file);
        }
        $this->assertStringEndsWith('.webp', $media->getUrl(Product::CARD));
    }

    public function test_the_order_set_in_the_panel_is_kept_and_the_first_photo_is_the_main_one(): void
    {
        $this->edit(['photos' => [
            TestImages::png('red.png', rgb: [255, 0, 0]),
            TestImages::png('green.png', rgb: [0, 255, 0]),
            TestImages::png('blue.png', rgb: [0, 0, 255]),
        ]])->assertHasNoFormErrors();

        $uuids = $this->photoUuids();
        $this->assertCount(3, $uuids);
        $this->assertSame($uuids, $this->colorsToUuids(['red', 'green', 'blue']), 'upload order kept');

        // drag and drop: blue first, then red, then green
        $page = Livewire::test(EditProduct::class, ['record' => $this->product->getRouteKey()]);
        $state = $page->get('data.photos');
        $this->assertSame($uuids, array_values($state), 'the form shows the saved order');

        [$red, $green, $blue] = $uuids;
        $page->set('data.photos', [$blue => $blue, $red => $red, $green => $green])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([$blue, $red, $green], $this->photoUuids());
        $this->assertSame("/uploads/{$blue}/card.webp", $this->getJson('/api/v1/products/photo-tire')->json('data.image'));
        $this->assertSame(
            ["/uploads/{$blue}/large.webp", "/uploads/{$red}/large.webp", "/uploads/{$green}/large.webp"],
            array_column($this->getJson('/api/v1/products/photo-tire')->json('data.images'), 'large'),
        );
    }

    public function test_removing_a_photo_deletes_its_files(): void
    {
        $this->edit(['photos' => [TestImages::png('a.png'), TestImages::png('b.png')]])->assertHasNoFormErrors();
        [$keep, $drop] = $this->photoUuids();

        Livewire::test(EditProduct::class, ['record' => $this->product->getRouteKey()])
            ->set('data.photos', [$keep => $keep])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([$keep], $this->photoUuids());
        Storage::disk('uploads')->assertMissing("{$drop}/card.webp");
        $this->assertSame([], array_filter(Storage::disk('media-originals')->allFiles(), fn ($path) => str_starts_with($path, $drop)));
    }

    public function test_a_new_product_can_be_created_with_photos(): void
    {
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'category_id' => Category::factory()->create()->id,
                'name' => 'لنت با عکس',
                'slug' => 'part-with-photo',
                'variants' => [['sku' => 'PH-1', 'price' => '100000', 'is_active' => true]],
                'photos' => [TestImages::png('front.png')],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertCount(1, Product::where('slug', 'part-with-photo')->sole()->getMedia(Product::PHOTOS));
    }

    public function test_photos_added_outside_the_panel_get_the_same_checks(): void
    {
        $fake = TestImages::fakes()['php named .jpg'];

        try {
            $this->product->addPhoto($fake->getRealPath());
            $this->fail('a fake photo was added');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('photo', $e->errors());
        }

        $seed = TestImages::png('seed.png'); // keep the object: its temp file goes with it
        $media = $this->product->addPhoto($seed->getRealPath());
        $this->assertTrue($media->hasGeneratedConversion(Product::CARD));
        $ok = TestImages::png('ok.png');
        $this->assertNull(ImageInspector::problem($ok->getRealPath(), Product::PHOTO_MAX_BYTES, Product::PHOTO_MAX_SIDE, Product::PHOTO_MIN_SIDE));
    }

    /* ---------- helpers ---------- */

    private function edit(array $data): Testable
    {
        return Livewire::test(EditProduct::class, ['record' => $this->product->getRouteKey()])
            ->fillForm($data)
            ->call('save');
    }

    /** @return list<string> */
    private function photoUuids(): array
    {
        return $this->product->fresh()->getMedia(Product::PHOTOS)->pluck('uuid')->all();
    }

    /**
     * @param  list<string>  $colors
     * @return list<string>
     */
    private function colorsToUuids(array $colors): array
    {
        $byColor = [];
        foreach ($this->product->fresh()->getMedia(Product::PHOTOS) as $media) {
            $image = imagecreatefromstring(Storage::disk('uploads')->get("{$media->uuid}/card.webp"));
            $rgb = imagecolorsforindex($image, imagecolorat($image, 10, 10));
            $color = array_search(max($rgb['red'], $rgb['green'], $rgb['blue']), ['red' => $rgb['red'], 'green' => $rgb['green'], 'blue' => $rgb['blue']], true);
            $byColor[$color] = $media->uuid;
        }

        return array_map(fn (string $color) => $byColor[$color] ?? 'missing', $colors);
    }
}
