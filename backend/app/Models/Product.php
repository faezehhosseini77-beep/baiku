<?php

namespace App\Models;

use App\Enums\CategoryKind;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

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
}
