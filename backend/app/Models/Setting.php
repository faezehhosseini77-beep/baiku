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
    /** پست پیشتاز to the city of Tehran, in toman. */
    public const SHIPPING_POST_TEHRAN = 'shipping_post_tehran';

    /** پست پیشتاز to every other city, in toman. */
    public const SHIPPING_POST_OTHER = 'shipping_post_other';

    public const DEFAULTS = [
        self::SHIPPING_POST_TEHRAN => '340000',
        self::SHIPPING_POST_OTHER => '390000',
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
     * An amount in toman. A stored value that is not a whole, non-negative number falls back
     * to the default instead of reaching an order total.
     */
    public static function amount(string $key): int
    {
        $value = static::value($key);

        return is_string($value) && preg_match('/^\d{1,12}$/', $value) === 1
            ? (int) $value
            : (int) self::DEFAULTS[$key];
    }
}
