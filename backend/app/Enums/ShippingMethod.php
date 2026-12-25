<?php

namespace App\Enums;

/**
 * How an order reaches the customer. Which methods a city gets is in ShippingZone, and what
 * they cost is in App\Services\Shipping\ShippingRates.
 *
 * Collect («پس‌کرایه») means the customer pays the carrier on delivery: the shop adds 0 toman
 * to the order, and every page says «پس‌کرایه» so it is never read as free shipping.
 */
enum ShippingMethod: string
{
    case Courier = 'courier';
    case Post = 'post';
    case Tipax = 'tipax';
    case Pickup = 'pickup';

    public function label(): string
    {
        return match ($this) {
            self::Courier => 'پیک فوری',
            self::Post => 'پست پیشتاز',
            self::Tipax => 'تیپاکس',
            self::Pickup => 'تحویل حضوری',
        };
    }

    public function isCollect(): bool
    {
        return match ($this) {
            self::Courier, self::Tipax => true,
            self::Post, self::Pickup => false,
        };
    }
}
