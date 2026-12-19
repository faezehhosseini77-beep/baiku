<?php

namespace App\Services\Inventory;

use App\Models\ProductVariant;
use Illuminate\Support\Facades\Validator;

/**
 * Sets a variant's stock from the panel's stock page (stage 7-6).
 *
 * The new count is written only if the stock is still what the staff member saw
 * ("where stock_quantity = expected"). Orders take stock at the same time (OrderPlacer), so a
 * plain overwrite could undo a sale that happened while the form was open; here that case
 * throws StockChanged and nothing is written.
 */
class StockAdjuster
{
    public const MAX = 1_000_000;

    public function set(ProductVariant $variant, int $expected, mixed $quantity): ProductVariant
    {
        $validated = Validator::make(
            ['stock_quantity' => $quantity],
            ['stock_quantity' => ['required', 'integer', 'min:0', 'max:'.self::MAX]],
            [
                'stock_quantity.required' => 'موجودی را وارد کنید.',
                'stock_quantity.integer' => 'موجودی باید عدد صحیح باشد.',
                'stock_quantity.min' => 'موجودی نمی‌تواند منفی باشد.',
                'stock_quantity.max' => 'موجودی حداکثر '.self::MAX.' است.',
            ],
        )->validate();

        $new = (int) $validated['stock_quantity'];

        $updated = ProductVariant::query()
            ->whereKey($variant->getKey())
            ->where('stock_quantity', $expected)
            ->update(['stock_quantity' => $new, 'updated_at' => now()]);

        $fresh = $variant->fresh();

        if ($updated !== 1) {
            throw new StockChanged((int) $fresh?->stock_quantity);
        }

        return $fresh;
    }
}
