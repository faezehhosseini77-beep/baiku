<?php

namespace App\Services\Catalog;

/**
 * The size label of a motorcycle tire, built from its parts so the two can never disagree.
 *
 *   metric: width in mm, aspect ratio, rim in inches  → 90/90-17
 *   inch:   width in inches (two decimals), no aspect → 2.75-17, 3.00-18
 */
final class TireSize
{
    /** Widest inch-sized tire; metric widths are larger than this. */
    public const MAX_INCH_WIDTH = 10;

    /**
     * The size label, or null when the parts do not make one (see problem()).
     */
    public static function format(mixed $width, mixed $aspectRatio, mixed $rimDiameter): ?string
    {
        if (! is_numeric($width) || ! is_numeric($rimDiameter) || (float) $width <= 0) {
            return null;
        }

        if (self::problem($width, $aspectRatio) !== null) {
            return null; // never round 90.5 into a size that looks valid
        }

        $rim = (int) $rimDiameter;

        if ($aspectRatio === null || $aspectRatio === '') {
            return number_format((float) $width, 2, '.', '').'-'.$rim;
        }

        if (! is_numeric($aspectRatio)) {
            return null;
        }

        return self::wholeNumber($width).'/'.(int) $aspectRatio.'-'.$rim;
    }

    /**
     * Why these parts do not make a tire size, or null when they do.
     */
    public static function problem(mixed $width, mixed $aspectRatio): ?string
    {
        if (! is_numeric($width)) {
            return null; // the field rules report it
        }

        if ($aspectRatio === null || $aspectRatio === '') {
            return (float) $width > self::MAX_INCH_WIDTH
                ? 'سایز اینچی (بدون نسبت ابعاد) پهنای حداکثر '.self::MAX_INCH_WIDTH.' دارد، مثل 2.75. برای سایز میلی‌متری نسبت ابعاد را وارد کنید.'
                : null;
        }

        return fmod((float) $width, 1.0) !== 0.0
            ? 'در سایز میلی‌متری (مثل 90/90-17) پهنا عدد صحیح است.'
            : null;
    }

    private static function wholeNumber(mixed $width): string
    {
        return (string) (int) round((float) $width);
    }
}
