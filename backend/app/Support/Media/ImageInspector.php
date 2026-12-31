<?php

namespace App\Support\Media;

use finfo;

/**
 * Checks an uploaded image before it is stored (stage 6 decision 3), on the file's bytes,
 * never on its name or the browser's claimed type:
 *   - the real type (Fileinfo) is JPEG, PNG or WebP; SVG and everything else is refused,
 *   - the image header agrees with that type,
 *   - size and dimensions are within limits (pixel count capped, against decompression bombs),
 *   - the whole image decodes (truncated or polyglot files fail here).
 * The public copies are then re-encoded to WebP by the media conversions, which drops EXIF
 * and anything appended to the image.
 */
final class ImageInspector
{
    public const MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** Also shown by the browser. HEIC is what an iPhone saves; GD cannot read it. */
    public const TYPE_MESSAGE = 'فقط عکس JPEG، PNG یا WebP پذیرفته می‌شود. اگر عکس آیفون (HEIC) است، آن را با فرمت PNG یا JPEG ذخیره کنید و دوباره بفرستید.';

    /** File extension for each accepted type. */
    public const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Above this many pixels an image is refused before it is decoded. */
    public const MAX_PIXELS = 30_000_000;

    private const GETIMAGESIZE_TYPES = [
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_PNG => 'image/png',
        IMAGETYPE_WEBP => 'image/webp',
    ];

    /**
     * Why the file may not be stored, or null when it may.
     */
    public static function problem(string $path, int $maxBytes, int $maxSide, int $minSide = 1): ?string
    {
        if (! is_file($path) || ! is_readable($path)) {
            return 'فایل خوانده نشد.';
        }

        if (filesize($path) > $maxBytes) {
            return 'حجم فایل بیش از '.self::megabytes($maxBytes).' مگابایت است.';
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);

        if (! in_array($mime, self::MIME_TYPES, true)) {
            return self::TYPE_MESSAGE;
        }

        $info = @getimagesize($path);

        if ($info === false || (self::GETIMAGESIZE_TYPES[$info[2]] ?? null) !== $mime) {
            return 'این فایل یک عکس سالم نیست.';
        }

        [$width, $height] = $info;

        if (max($width, $height) > $maxSide) {
            return "ابعاد عکس حداکثر {$maxSide} پیکسل است.";
        }

        if (min($width, $height) < $minSide) {
            return "ابعاد عکس حداقل {$minSide} پیکسل است.";
        }

        if ($width * $height > self::MAX_PIXELS) {
            return 'تعداد پیکسل‌های عکس بیش از حد مجاز است.';
        }

        $image = @imagecreatefromstring((string) file_get_contents($path));

        if ($image === false) {
            return 'این فایل یک عکس سالم نیست.';
        }

        imagedestroy($image);

        return null;
    }

    private static function megabytes(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.');
    }
}
