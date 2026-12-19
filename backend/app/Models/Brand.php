<?php

namespace App\Models;

use App\Support\Media\ImageInspector;
use App\Support\Media\MediaDisks;
use Database\Factories\BrandFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

#[Fillable(['name', 'slug', 'is_active'])]
class Brand extends Model implements HasMedia
{
    /** @use HasFactory<BrandFactory> */
    use HasFactory;

    use InteractsWithMedia;

    public const LOGO = 'logo';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * One logo per brand; a new upload replaces the old one (and deletes its files).
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::LOGO)
            ->useDisk(MediaDisks::ORIGINALS)
            ->storeConversionsOnDisk(MediaDisks::PUBLIC)
            ->singleFile()
            ->acceptsMimeTypes(ImageInspector::MIME_TYPES);
    }

    /**
     * The only public file: the logo decoded and re-encoded as WebP (EXIF dropped), at most 256px,
     * made right away (no queue).
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion(self::LOGO)
            ->performOnCollections(self::LOGO)
            ->fit(Fit::Contain, 256, 256)
            ->format('webp')
            ->nonQueued()
            ->nonOptimized();
    }

    /** Relative URL of the public WebP logo, or null. */
    public function logoUrl(): ?string
    {
        return $this->getFirstMediaUrl(self::LOGO, self::LOGO) ?: null;
    }
}
