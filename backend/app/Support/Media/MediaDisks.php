<?php

namespace App\Support\Media;

use LogicException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Where uploads live (stage 6, decision 3):
 * - ORIGINALS: the file as uploaded, private, outside public/, never served by any route;
 * - PUBLIC: only Media Library conversions (decoded and re-encoded as WebP), at /uploads/...
 *
 * guard() makes this a rule rather than a default: a media row aimed at any other disk is
 * refused before it is saved (an upload component left on Filament's 'local' default would
 * otherwise put the original where Laravel's /storage route can serve it).
 */
class MediaDisks
{
    public const ORIGINALS = 'media-originals';

    public const PUBLIC = 'uploads';

    public static function guard(): void
    {
        Media::saving(function (Media $media): void {
            if ($media->disk !== self::ORIGINALS) {
                throw new LogicException("Uploaded originals must be stored on the '".self::ORIGINALS."' disk, not '{$media->disk}'.");
            }

            if (! in_array($media->conversions_disk, [null, '', self::PUBLIC], true)) {
                throw new LogicException("Media conversions must be stored on the '".self::PUBLIC."' disk, not '{$media->conversions_disk}'.");
            }
        });
    }
}
