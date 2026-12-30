<?php

namespace App\Enums;

/**
 * What the server says about one cart line (architecture B-6-2).
 */
enum CartLineStatus: string
{
    /** Available in the requested quantity. */
    case Ok = 'ok';

    /** Missing, archived, or its product or category is hidden: cannot be bought. */
    case Unavailable = 'unavailable';

    /** Still sold, but no stock right now. */
    case OutOfStock = 'out_of_stock';

    /** Available, but fewer than requested (stock or the per-line cap). */
    case QuantityReduced = 'quantity_reduced';

    public function label(): string
    {
        return match ($this) {
            self::Ok => 'موجود',
            self::Unavailable => 'دیگر فروخته نمی‌شود',
            self::OutOfStock => 'تماس بگیرید',
            self::QuantityReduced => 'تعداد کمتر از درخواست',
        };
    }
}
