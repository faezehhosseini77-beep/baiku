<?php

namespace App\Filament\Support;

use App\Support\Media\ImageInspector;
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Js;

/**
 * What the browser does with a photo before it is sent (partials/photo-upload).
 *
 * A refused type is explained in a sentence, HEIC included. With shrink(), a large photo is also
 * drawn smaller first, keeping its transparency, so a 48-megapixel or 40 MB file fits the upload
 * limits and the server's memory. Filament's own resizing is not used: it always keeps the type
 * (a photographic PNG stays above the limit) and copies the EXIF orientation onto a picture that
 * is already turned. This is a convenience only; the server still checks every file (ValidImage).
 */
final class PhotoUpload
{
    /** Long side after shrinking; the largest size on the site is 1600. */
    public const MAX_SIDE = 2000;

    /** The largest file that may be chosen, before it is made smaller. */
    public const ORIGINAL_MAX_BYTES = 50 * 1024 * 1024;

    /**
     * @template T of FileUpload
     *
     * @param  T  $field
     * @return T
     */
    public static function explainTypes(FileUpload $field): FileUpload
    {
        return self::attach($field);
    }

    /**
     * @template T of FileUpload
     *
     * @param  T  $field
     * @param  int  $maxBytes  what the server accepts
     * @param  int  $minSide  the shortest side the server accepts
     * @return T
     */
    public static function shrink(FileUpload $field, int $maxBytes, int $minSide): FileUpload
    {
        return self::attach($field, [
            'limits' => ['maxSide' => self::MAX_SIDE, 'minSide' => $minSide, 'maxBytes' => $maxBytes],
            'originalMaxBytes' => self::ORIGINAL_MAX_BYTES,
            'unreadableMessage' => 'مرورگر این عکس را نتوانست باز کند. آن را با فرمت PNG یا JPEG ذخیره کنید و دوباره بفرستید.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private static function attach(FileUpload $field, array $options = []): FileUpload
    {
        $options += [
            'typeLabel' => 'فرمت نامجاز',
            'typeHint' => 'PNG یا JPEG',
            'typeMessage' => ImageInspector::TYPE_MESSAGE,
        ];

        return $field
            ->validationMessages(['mimetypes' => ImageInspector::TYPE_MESSAGE, 'image' => ImageInspector::TYPE_MESSAGE])
            ->extraAlpineAttributes(['x-effect' => 'pond && baikuPhotoField($data, '.Js::from($options).')']);
    }
}
