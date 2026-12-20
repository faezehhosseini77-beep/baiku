<?php

namespace App\Services\Inventory;

use App\Support\Formatting\Toman;
use RuntimeException;

/**
 * The stock moved (an order, a cancel or another staff member) between opening the form and
 * saving it; nothing was written.
 */
final class StockChanged extends RuntimeException
{
    public function __construct(public readonly int $current)
    {
        parent::__construct('موجودی این تنوع در این فاصله تغییر کرد (مثلاً با ثبت یا لغو یک سفارش). موجودی فعلی '.Toman::number($current).' است؛ دوباره امتحان کنید.');
    }
}
