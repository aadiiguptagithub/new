<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

/**
 * A logo with a transparent background, drawn for white paper, made readable on a dark menu: its black and grey
 * lettering is turned light, its colours stay. The uploaded file itself is never changed; quotations keep using it.
 */
final class LogoOnDark
{
    /** The menu shows the logo about 260 pixels wide. */
    private const WIDTH = 900;

    /** Less colour than this between the strongest and the weakest channel is black, grey or a very dark tint. */
    private const GREY = 60;

    /** The picture for a dark menu, made once per logo; null when the logo is not transparent or cannot be read. */
    public static function file(string $source): ?string
    {
        $made = storage_path('app/private/logos-on-dark/'.sha1($source.'|'.filemtime($source).'|'.filesize($source)).'.png');
        if (is_file($made)) {
            return $made;
        }
        $size = @getimagesize($source);
        if (! function_exists('imagecreatefromstring') || $size === false || $size[0] * $size[1] > 40_000_000) {
            return null;
        }
        $image = @imagecreatefromstring((string) file_get_contents($source));
        if ($image === false) {
            return null;
        }
        $width = min(self::WIDTH, imagesx($image));
        $height = max(1, (int) round(imagesy($image) * $width / imagesx($image)));
        $logo = imagecreatetruecolor($width, $height);
        imagealphablending($logo, false);
        imagesavealpha($logo, true);
        imagecopyresampled($logo, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        if (! self::isTransparent($logo, $width, $height)) {
            return null;
        }
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $pixel = imagecolorat($logo, $x, $y);
                [$red, $green, $blue] = [($pixel >> 16) & 255, ($pixel >> 8) & 255, $pixel & 255];
                $strongest = max($red, $green, $blue);
                $weakest = min($red, $green, $blue);
                $lighter = 255 - $strongest - $weakest;
                if ((($pixel >> 24) & 127) < 127 && $lighter > 0 && $strongest - $weakest < self::GREY) {
                    imagesetpixel($logo, $x, $y, (($pixel >> 24) & 127) << 24 | ($red + $lighter) << 16 | ($green + $lighter) << 8 | ($blue + $lighter));
                }
            }
        }
        File::ensureDirectoryExists(dirname($made));
        $draft = $made.'.'.bin2hex(random_bytes(4));

        return imagepng($logo, $draft) && @rename($draft, $made) ? $made : (is_file($made) ? $made : null);
    }

    /** All four corners are see-through. */
    private static function isTransparent(\GdImage $logo, int $width, int $height): bool
    {
        foreach ([[0, 0], [$width - 1, 0], [0, $height - 1], [$width - 1, $height - 1]] as [$x, $y]) {
            if (((imagecolorat($logo, $x, $y) >> 24) & 127) < 100) {
                return false;
            }
        }

        return true;
    }
}
