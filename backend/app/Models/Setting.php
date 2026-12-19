<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Shop settings edited by the admin (stage 7-6). A missing row means the default below.
 */
#[Fillable(['key', 'value'])]
class Setting extends Model
{
    public const SHIPPING_FEE = 'shipping_fee';

    /** D12: a fixed shipping fee in toman, 0 until the admin sets one. */
    public const DEFAULTS = [
        self::SHIPPING_FEE => '0',
    ];

    public static function value(string $key): ?string
    {
        return static::query()->where('key', $key)->value('value') ?? (self::DEFAULTS[$key] ?? null);
    }

    public static function put(string $key, ?string $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /**
     * The fixed shipping fee in toman. A stored value that is not a whole, non-negative number
     * falls back to the default instead of reaching an order total.
     */
    public static function shippingFee(): int
    {
        $value = static::value(self::SHIPPING_FEE);

        return is_string($value) && preg_match('/^\d{1,12}$/', $value) === 1
            ? (int) $value
            : (int) self::DEFAULTS[self::SHIPPING_FEE];
    }
}
