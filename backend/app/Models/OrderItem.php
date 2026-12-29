<?php

namespace App\Models;

use App\Support\Profit;
use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an order. Everything shown comes from the snapshot columns, not from the variant.
 */
#[Fillable([
    'order_id',
    'variant_id',
    'product_name',
    'variant_label',
    'sku',
    'specs_snapshot',
    'unit_price',
    'unit_cost',
    'quantity',
    'line_total',
])]
#[Hidden(['unit_cost'])] // admin only (User::canSeeCosts), never in JSON
class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'specs_snapshot' => 'array',
            'unit_price' => 'integer',
            'unit_cost' => 'integer',
            'quantity' => 'integer',
            'line_total' => 'integer',
        ];
    }

    /** From the cost at the time of the order; unknown when none was set then. */
    public function profit(): Profit
    {
        return new Profit($this->line_total, $this->unit_cost === null ? null : $this->unit_cost * $this->quantity);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}
