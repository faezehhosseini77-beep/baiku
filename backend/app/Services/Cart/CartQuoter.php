<?php

namespace App\Services\Cart;

use App\Enums\ShippingMethod;
use App\Enums\ShippingZone;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Shipping\ShippingRates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Prices a cart from [variant_id, quantity] pairs only; the browser's prices are never read.
 *
 * The number of queries does not depend on the number of lines: one for the buyable
 * variants, one per eager-loaded relation, and one for the shipping price
 * when the zone is known.
 */
class CartQuoter
{
    public function __construct(private readonly ShippingRates $rates) {}

    /**
     * @param  list<array{variant_id: int, quantity: int}>  $lines
     * @param  ShippingZone|null  $zone  null while the customer has not given a city
     * @param  ShippingMethod|null  $method  dropped when the zone does not offer it (the city changed)
     */
    public function quote(array $lines, ?ShippingZone $zone = null, ?ShippingMethod $method = null): CartQuote
    {
        $variants = $this->buyableVariants(array_map(fn (array $line) => $line['variant_id'], $lines));

        $options = $zone === null ? [] : $this->rates->options($zone);

        return new CartQuote(
            array_map(
                fn (array $line) => QuoteLine::for($line['variant_id'], $line['quantity'], $variants->get($line['variant_id'])),
                $lines,
            ),
            $options,
            ShippingRates::pick($options, $method),
        );
    }

    /**
     * Active variants of visible products (same rule as the public catalog), keyed by id.
     * A variant that is missing here is unavailable.
     *
     * @param  list<int>  $ids
     * @return Collection<int, ProductVariant>
     */
    private function buyableVariants(array $ids): Collection
    {
        if ($ids === []) {
            return new Collection;
        }

        $photos = Product::photosRelation();

        return ProductVariant::query()
            ->whereKey($ids)
            ->where('is_active', true)
            ->whereHas('product', fn (Builder $product) => $product->visible())
            ->with([
                'product.category',
                'product.media' => $photos['media'],
                'tireSpec',
                'oilVariantSpec',
            ])
            ->get()
            ->keyBy('id');
    }
}
