<?php

namespace App\Services\Shipping;

use App\Enums\ShippingMethod;
use App\Enums\ShippingZone;
use App\Models\Setting;

/**
 * The shipping options of a zone with their prices now. Only پست پیشتاز costs something in the
 * order; collect methods and pickup add 0.
 */
class ShippingRates
{
    /**
     * @return list<ShippingOption>
     */
    public function options(ShippingZone $zone): array
    {
        $post = Setting::amount($zone->postSetting());

        return array_map(
            fn (ShippingMethod $method) => new ShippingOption($method, $method === ShippingMethod::Post ? $post : 0),
            $zone->methods(),
        );
    }

    /**
     * The option for $method, or null when the zone does not offer it (or none was chosen).
     *
     * @param  list<ShippingOption>  $options
     */
    public static function pick(array $options, ?ShippingMethod $method): ?ShippingOption
    {
        foreach ($options as $option) {
            if ($option->method === $method) {
                return $option;
            }
        }

        return null;
    }
}
