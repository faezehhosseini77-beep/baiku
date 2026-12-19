<?php

namespace App\Models;

use App\Enums\CategoryKind;
use App\Support\Media\ImageInspector;
use App\Support\Media\MediaDisks;
use Database\Factories\ProductFactory;
use finfo;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * search_text and search_compact are intentionally not fillable:
 * only App\Services\Catalog\SearchTextBuilder writes them.
 */
#[Fillable([
    'category_id',
    'brand_id',
    'name',
    'slug',
    'description',
    'specs',
    'is_active',
    'is_featured',
    'is_demo',
    'sales_count',
])]
class Product extends Model implements HasMedia
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    use InteractsWithMedia;

    public const PHOTOS = 'photos';

    /** Public sizes, both re-encoded WebP: the listing card and the product page. */
    public const CARD = 'card';

    public const LARGE = 'large';

    public const MAX_PHOTOS = 8;

    public const PHOTO_MAX_BYTES = 5 * 1024 * 1024;

    public const PHOTO_MAX_SIDE = 6000;

    public const PHOTO_MIN_SIDE = 300;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'specs' => 'array',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'is_demo' => 'boolean',
            'sales_count' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    /**
     * Active variants in display order (lowest sort_order, then lowest id).
     */
    public function activeVariants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * The primary variant: the active variant with the lowest sort_order, then the lowest id.
     */
    public function primaryVariant(): HasOne
    {
        return $this->hasOne(ProductVariant::class)->ofMany(
            ['sort_order' => 'min', 'id' => 'min'],
            fn (Builder $query) => $query->where('is_active', true),
        );
    }

    public function oilSpec(): HasOne
    {
        return $this->hasOne(OilSpec::class);
    }

    public function kind(): CategoryKind
    {
        return $this->category->kind;
    }

    /**
     * Products a customer may see: active product, visible category (Category::visible),
     * at least one active variant.
     */
    public function scopeVisible(Builder $query): void
    {
        $query->where('is_active', true)
            ->whereHas('category', fn (Builder $category) => $category->visible())
            ->whereHas('variants', fn (Builder $variant) => $variant->where('is_active', true));
    }

    /**
     * Adds min_price: the lowest price among active variants only.
     */
    public function scopeWithMinActivePrice(Builder $query): void
    {
        $query->withMin(['variants as min_price' => fn (Builder $variant) => $variant->where('is_active', true)], 'price');
    }

    /**
     * Adds in_stock: whether any active variant has stock. The exact quantity is never selected.
     */
    public function scopeWithInStock(Builder $query): void
    {
        $query->withExists(['variants as in_stock' => fn (Builder $variant) => $variant->where('is_active', true)->where('stock_quantity', '>', 0)]);
    }

    /**
     * Product photos (B-9): ordered (order_column, set by drag and drop in the panel); the first
     * is the main photo. Originals stay on the private disk; only the WebP sizes are public.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::PHOTOS)
            ->useDisk(MediaDisks::ORIGINALS)
            ->storeConversionsOnDisk(MediaDisks::PUBLIC)
            ->acceptsMimeTypes(ImageInspector::MIME_TYPES);
    }

    /**
     * Each photo decoded and re-encoded as WebP (EXIF and anything appended dropped), never
     * enlarged, made right away (no queue).
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion(self::CARD)
            ->performOnCollections(self::PHOTOS)
            ->fit(Fit::Max, 600, 600)
            ->format('webp')
            ->quality(80)
            ->nonQueued()
            ->nonOptimized();

        $this->addMediaConversion(self::LARGE)
            ->performOnCollections(self::PHOTOS)
            ->fit(Fit::Max, 1600, 1600)
            ->format('webp')
            ->quality(82)
            ->nonQueued()
            ->nonOptimized();
    }

    /**
     * Adds a photo from a file path (seeders, imports): the same checks as the panel upload.
     *
     * @throws ValidationException
     */
    public function addPhoto(string $path): Media
    {
        $problem = ImageInspector::problem($path, self::PHOTO_MAX_BYTES, self::PHOTO_MAX_SIDE, self::PHOTO_MIN_SIDE);

        if ($problem !== null) {
            throw ValidationException::withMessages(['photo' => $problem]);
        }

        if ($this->getMedia(self::PHOTOS)->count() >= self::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photo' => 'هر محصول حداکثر '.self::MAX_PHOTOS.' عکس دارد.']);
        }

        // The extension comes from the real type, never from the name of the file given.
        $extension = ImageInspector::EXTENSIONS[(new finfo(FILEINFO_MIME_TYPE))->file($path)];

        return $this->addMedia($path)
            ->preservingOriginal()
            ->usingFileName('photo.'.$extension) // replaced by a random name (MediaFileNamer)
            ->toMediaCollection(self::PHOTOS);
    }

    /**
     * Public URLs of the photos in display order, from the loaded media relation (no query when
     * it was eager loaded, see ProductQuery and the product page). Photos whose WebP sizes were
     * not made are left out.
     *
     * @return Collection<int, array{card: string, large: string}>
     */
    public function photoUrls(): Collection
    {
        return $this->media
            ->where('collection_name', self::PHOTOS)
            ->sortBy([['order_column', 'asc'], ['id', 'asc']])
            ->filter(fn (Media $media) => $media->hasGeneratedConversion(self::CARD) && $media->hasGeneratedConversion(self::LARGE))
            ->map(fn (Media $media) => [
                'card' => $media->getUrl(self::CARD),
                'large' => $media->getUrl(self::LARGE),
            ])
            ->values();
    }

    /**
     * Eager load for the photos: only this collection, in display order.
     *
     * @return array<string, \Closure>
     */
    public static function photosRelation(): array
    {
        return ['media' => fn ($query) => $query->where('collection_name', self::PHOTOS)->orderBy('order_column')->orderBy('id')];
    }
}
