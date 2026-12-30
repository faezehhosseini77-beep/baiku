<?php

namespace App\Models;

use Database\Factories\ProductVariantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'product_id',
    'sku',
    'label',
    'price',
    'compare_at_price',
    'cost_price',
    'stock_quantity',
    'is_active',
    'sort_order',
])]
#[Hidden(['cost_price'])] // admin only (User::canSeeCosts), never in JSON
class ProductVariant extends Model
{
    /** @use HasFactory<ProductVariantFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'compare_at_price' => 'integer',
            'cost_price' => 'integer',
            'stock_quantity' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function tireSpec(): HasOne
    {
        return $this->hasOne(TireSpec::class, 'variant_id');
    }

    public function oilVariantSpec(): HasOne
    {
        return $this->hasOne(OilVariantSpec::class, 'variant_id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'variant_id');
    }

    /**
     * The label with the tire's production date, which is what tells apart two variants of the
     * same size («90/90-17 — تولید ۱۴۰۴/۰۵»). Needs tireSpec loaded.
     */
    public function fullLabel(): ?string
    {
        $date = $this->tireSpec?->production_date;

        return implode(' — ', array_filter([$this->label, $date === null ? null : "تولید {$date}"])) ?: null;
    }

    public function isInStock(): bool
    {
        return $this->is_active && $this->stock_quantity > 0;
    }

    /**
     * What a customer may put in the cart: stock capped at catalog.max_order_quantity, 0 when unavailable.
     */
    public function maxOrderable(): int
    {
        return $this->isInStock()
            ? min($this->stock_quantity, (int) config('catalog.max_order_quantity'))
            : 0;
    }
}
