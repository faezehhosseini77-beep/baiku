<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Brands\Pages\CreateBrand;
use App\Filament\Resources\Brands\Pages\EditBrand;
use App\Models\Brand;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

/**
 * Brands and their logo (stage 6 decision 3): the uploaded original stays on the private
 * media-originals disk; /uploads only gets a re-encoded WebP with no uploaded file name in it.
 */
class BrandAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('/uploads', config('filesystems.disks.uploads.url'), 'the real disk config');
        $this->assertSame(public_path('uploads'), config('filesystems.disks.uploads.root'));
        $this->assertSame(storage_path('app/media-originals'), config('filesystems.disks.media-originals.root'));
        $this->assertArrayNotHasKey('serve', config('filesystems.disks.media-originals'), 'no route serves originals');

        Storage::fake('media-originals');
        Storage::fake('uploads', ['url' => '/uploads']); // a fake disk forgets the url setting
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->admin()->create());
    }

    private function createBrand(array $data): Testable
    {
        return Livewire::test(CreateBrand::class)
            ->fillForm(['name' => 'میشلن', 'slug' => 'michelin', 'is_active' => true, ...$data])
            ->call('create');
    }

    /** A JPEG with an EXIF block (camera data, possibly GPS) right after the start marker. */
    private function jpegWithExif(): UploadedFile
    {
        $image = imagecreatetruecolor(600, 300);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();

        $payload = "Exif\0\0".'MM'."\0*\0\0\0\x08".'SECRET-GPS-AND-CAMERA';
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

        return UploadedFile::fake()->createWithContent('my-private-photo-name.jpg', substr($jpeg, 0, 2).$app1.substr($jpeg, 2));
    }

    public function test_admin_creates_a_brand_with_a_logo(): void
    {
        $upload = $this->jpegWithExif();
        $this->assertStringContainsString('SECRET-GPS', $upload->getContent(), 'the test file really has EXIF');

        $this->createBrand(['logo' => $upload])->assertHasNoFormErrors();

        $brand = Brand::where('slug', 'michelin')->sole();
        $media = $brand->getFirstMedia(Brand::LOGO);
        $this->assertNotNull($media);

        // the original: only on the private disk
        $this->assertSame('media-originals', $media->disk);
        Storage::disk('media-originals')->assertExists($media->getPathRelativeToRoot());
        Storage::disk('uploads')->assertMissing($media->getPathRelativeToRoot());

        // the public file: <uuid>/logo.webp, re-encoded, no EXIF, at most 256px
        $url = $brand->logoUrl();
        $this->assertSame("/uploads/{$media->uuid}/logo.webp", $url);
        $this->assertStringNotContainsString('my-private-photo-name', $url);
        // A path segment, not any "1/": a random uuid can end in the id's digit (flaky 1 in 16).
        $this->assertStringNotContainsString('/'.$media->id.'/', $url, 'no database id in the URL');

        $webp = Storage::disk('uploads')->get("{$media->uuid}/logo.webp");
        $this->assertSame('RIFF', substr($webp, 0, 4));
        $this->assertSame('WEBP', substr($webp, 8, 4));
        $this->assertStringNotContainsString('SECRET-GPS', $webp, 'EXIF is gone');
        [$width, $height] = getimagesizefromstring($webp);
        $this->assertLessThanOrEqual(256, max($width, $height));

        $this->assertSame(['media-originals' => 1], Media::all()->countBy('disk')->all());
    }

    public function test_media_on_any_other_disk_is_refused(): void
    {
        $brand = Brand::factory()->create();
        Storage::fake('local');

        foreach ([['local', 'uploads'], ['uploads', 'uploads'], ['public', 'uploads'], ['media-originals', 'local']] as [$disk, $conversions]) {
            try {
                $brand->addMedia(UploadedFile::fake()->image('x.png', 50, 50))
                    ->storingConversionsOnDisk($conversions)
                    ->toMediaCollection(Brand::LOGO, $disk);
                $this->fail("media on {$disk}/{$conversions} was accepted");
            } catch (\LogicException $e) {
                $this->assertStringContainsString('must be stored on', $e->getMessage());
            }
        }

        $this->assertSame(0, Media::count());
    }

    public function test_a_brand_without_a_logo_is_fine(): void
    {
        $this->createBrand([])->assertHasNoFormErrors();

        $this->assertNull(Brand::where('slug', 'michelin')->sole()->logoUrl());
    }

    public function test_disguised_svg_huge_or_heavy_files_are_refused(): void
    {
        $files = [
            'php disguised as png' => UploadedFile::fake()->createWithContent('logo.png', '<?php echo "pwned";'),
            'svg' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            'too many pixels' => UploadedFile::fake()->image('wide.png', 4001, 10),
            'too heavy' => UploadedFile::fake()->image('heavy.jpg', 100, 100)->size(2049),
        ];

        foreach ($files as $case => $file) {
            $this->createBrand(['slug' => 'brand-'.md5($case), 'logo' => $file])->assertHasFormErrors(['logo']);
        }

        $this->assertSame(0, Brand::count());
        $this->assertSame(0, Media::count());
        $this->assertSame([], Storage::disk('uploads')->allFiles());
        $this->assertSame([], Storage::disk('media-originals')->allFiles());
    }

    public function test_a_new_logo_replaces_the_old_one_and_its_files(): void
    {
        $this->createBrand(['logo' => UploadedFile::fake()->image('first.png', 300, 300)])->assertHasNoFormErrors();
        $brand = Brand::where('slug', 'michelin')->sole();
        $old = $brand->getFirstMedia(Brand::LOGO);

        Livewire::test(EditBrand::class, ['record' => $brand->getRouteKey()])
            ->fillForm(['logo' => UploadedFile::fake()->image('second.png', 300, 300)])
            ->call('save')
            ->assertHasNoFormErrors();

        $new = $brand->fresh()->getFirstMedia(Brand::LOGO);
        $this->assertNotSame($old->uuid, $new->uuid);
        $this->assertSame(1, Media::count());
        Storage::disk('uploads')->assertMissing("{$old->uuid}/logo.webp");
        Storage::disk('media-originals')->assertMissing($old->getPathRelativeToRoot());
        Storage::disk('uploads')->assertExists("{$new->uuid}/logo.webp");
    }

    public function test_renaming_a_brand_goes_through_the_service(): void
    {
        $brand = Brand::factory()->create(['name' => 'قدیمی']);
        $product = Product::factory()->create(['brand_id' => $brand->id]);

        Livewire::test(EditBrand::class, ['record' => $brand->getRouteKey()])
            ->fillForm(['name' => 'Pirelli'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertStringContainsString('pirelli', $product->fresh()->search_text, 'BrandService rebuilt the search text');
    }

    public function test_only_a_brand_without_products_offers_delete(): void
    {
        $used = Product::factory()->create(['brand_id' => Brand::factory()])->brand;
        Livewire::test(EditBrand::class, ['record' => $used->getRouteKey()])->assertActionHidden(DeleteAction::class);

        $this->createBrand(['logo' => UploadedFile::fake()->image('l.png', 100, 100)])->assertHasNoFormErrors();
        $empty = Brand::where('slug', 'michelin')->sole();
        $uuid = $empty->getFirstMedia(Brand::LOGO)->uuid;

        Livewire::test(EditBrand::class, ['record' => $empty->getRouteKey()])->callAction(DeleteAction::class);

        $this->assertModelMissing($empty);
        $this->assertSame(0, Media::count());
        Storage::disk('uploads')->assertMissing("{$uuid}/logo.webp");
    }
}
