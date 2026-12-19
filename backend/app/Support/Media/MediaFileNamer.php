<?php

namespace App\Support\Media;

use Illuminate\Support\Str;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Support\FileNamer\FileNamer;

/**
 * A conversion is named after the conversion only (e.g. <uuid>/logo.webp), never after
 * the uploaded file. The original keeps the random storage name Filament gives it, on
 * the private disk.
 */
class MediaFileNamer extends FileNamer
{
    /**
     * Stored originals get a random name: the uploader's file name (which can hold a person's
     * name or anything else) is never written to disk.
     */
    public function originalFileName(string $fileName): string
    {
        return Str::random(40);
    }

    public function conversionFileName(string $fileName, Conversion $conversion): string
    {
        return $conversion->getName();
    }

    public function responsiveFileName(string $fileName): string
    {
        return 'responsive';
    }
}
