<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;

/**
 * Real and fake image files for upload tests, built in memory.
 */
final class TestImages
{
    public static function png(string $name, int $width = 800, int $height = 600, array $rgb = [200, 30, 30]): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::bytes('png', $width, $height, $rgb));
    }

    public static function jpeg(string $name, int $width = 800, int $height = 600, array $rgb = [30, 120, 200], string $append = ''): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::bytes('jpeg', $width, $height, $rgb).$append);
    }

    /** A JPEG with an EXIF block (camera data, possibly GPS) right after the start marker. */
    public static function jpegWithExif(string $name, string $secret = 'SECRET-GPS-AND-CAMERA'): UploadedFile
    {
        $jpeg = self::bytes('jpeg', 800, 600, [90, 90, 90]);
        $payload = "Exif\0\0".'MM'."\0*\0\0\0\x08".$secret;
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

        return UploadedFile::fake()->createWithContent($name, substr($jpeg, 0, 2).$app1.substr($jpeg, 2));
    }

    /** The start of an iPhone photo: enough for its real type to be seen. */
    public static function heic(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, pack('N', 24).'ftypheic'.pack('N', 0).'mif1heic'.str_repeat("\0", 400));
    }

    /** A solid square on a transparent background, as a phone cuts it out. */
    public static function cutOut(string $name, string $format): UploadedFile
    {
        $image = imagecreatetruecolor(1800, 1800);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 500, 500, 1300, 1300, imagecolorallocate($image, 200, 30, 30));
        ob_start();
        $format === 'png' ? imagepng($image) : imagewebp($image, null, 90);

        return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
    }

    /**
     * Files that claim to be images and are not, or are images of a refused kind.
     *
     * @return array<string, UploadedFile>
     */
    public static function fakes(): array
    {
        $png = self::bytes('png', 800, 600, [10, 10, 10]);

        return [
            'php named .jpg' => UploadedFile::fake()->createWithContent('photo.jpg', '<?php system($_GET["c"]);'),
            'html named .png' => UploadedFile::fake()->createWithContent('photo.png', '<html><script>alert(1)</script></html>'),
            'svg' => UploadedFile::fake()->createWithContent('photo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="600"><script>alert(1)</script></svg>'),
            'svg named .png' => UploadedFile::fake()->createWithContent('photo.png', '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="600"><script>alert(1)</script></svg>'),
            'gif' => UploadedFile::fake()->createWithContent('photo.gif', self::bytes('gif', 800, 600, [0, 0, 0])),
            'png header, broken body' => UploadedFile::fake()->createWithContent('photo.png', substr($png, 0, 64).str_repeat("\0garbage", 200)),
            'jpeg named .png' => UploadedFile::fake()->createWithContent('photo.png', substr(self::bytes('jpeg', 800, 600, [0, 0, 0]), 0, 300)),
        ];
    }

    private static function bytes(string $format, int $width, int $height, array $rgb): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, ...$rgb));
        ob_start();
        match ($format) {
            'png' => imagepng($image),
            'jpeg' => imagejpeg($image, null, 90),
            'gif' => imagegif($image),
        };

        return (string) ob_get_clean();
    }
}
