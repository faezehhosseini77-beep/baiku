<?php

namespace App\Support;

use App\Support\Formatting\Toman;
use NumberFormatter;

/**
 * Profit on goods, without shipping: what they sold for minus what they cost. An unknown cost
 * (null) makes the profit unknown too, never the whole sale. The margin is a share of the sale.
 */
final readonly class Profit
{
    public const UNKNOWN = 'نامشخص';

    public function __construct(public int $sales, public ?int $cost) {}

    /** Below zero when the goods sold under their cost. */
    public function amount(): ?int
    {
        return $this->cost === null ? null : $this->sales - $this->cost;
    }

    /** Percent of the sale with one decimal. */
    public function margin(): ?float
    {
        return $this->cost === null || $this->sales === 0 ? null : round($this->amount() / $this->sales * 100, 1);
    }

    public function costText(): string
    {
        return self::toman($this->cost);
    }

    public function amountText(): string
    {
        return self::toman($this->amount());
    }

    public function marginText(): string
    {
        $margin = $this->margin();
        if ($margin === null) {
            return self::UNKNOWN;
        }
        $format = new NumberFormatter('fa_IR', NumberFormatter::DECIMAL);
        $format->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 1);

        return $format->format($margin).'٪';
    }

    public function color(): string
    {
        return match (true) {
            $this->cost === null => 'gray',
            $this->amount() < 0 => 'danger',
            default => 'success',
        };
    }

    public static function toman(?int $amount): string
    {
        return $amount === null ? self::UNKNOWN : Toman::format($amount);
    }
}
