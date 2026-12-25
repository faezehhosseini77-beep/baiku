<?php

namespace App\Enums;

use App\Models\Setting;

/**
 * Where an order goes: the city of Tehran, or anywhere else (also the other cities of Tehran
 * province). Decided only here, from the province and city the customer typed.
 */
enum ShippingZone: string
{
    case Tehran = 'tehran';
    case Other = 'other';

    public static function of(string $province, string $city): self
    {
        return self::firstWord($province, 'استان') === 'تهران' && self::firstWord($city, 'شهر') === 'تهران'
            ? self::Tehran
            : self::Other;
    }

    /**
     * The methods this zone offers, in the order they are shown.
     *
     * @return list<ShippingMethod>
     */
    public function methods(): array
    {
        return match ($this) {
            self::Tehran => [ShippingMethod::Courier, ShippingMethod::Post, ShippingMethod::Tipax, ShippingMethod::Pickup],
            self::Other => [ShippingMethod::Post, ShippingMethod::Tipax],
        };
    }

    /** The setting that holds this zone's price for پست پیشتاز. */
    public function postSetting(): string
    {
        return match ($this) {
            self::Tehran => Setting::SHIPPING_POST_TEHRAN,
            self::Other => Setting::SHIPPING_POST_OTHER,
        };
    }

    /**
     * The first word without $prefix: "تهران، منطقه ۵" and "شهر تهران" are both تهران, while
     * "شهریار" stays شهریار. Arabic letters become Persian and invisible marks go.
     */
    private static function firstWord(string $text, string $prefix): string
    {
        $text = str_replace(['ي', 'ك'], ['ی', 'ک'], $text);
        $text = (string) preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\x{0640}\p{Mn}]/u', '', $text);
        $words = preg_split('/[^\p{L}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return ($words[0] ?? '') === $prefix ? ($words[1] ?? '') : ($words[0] ?? '');
    }
}
