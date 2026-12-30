<?php

namespace App\Support;

use GdImage;

/**
 * A phone saves a photo as the sensor saw it and only notes which side is up. That note is lost when the photo is
 * converted, so the picture itself is turned first. Read here directly: the PHP exif extension is not on every server.
 */
final class PhotoOrientation
{
    public static function upright(GdImage $image, string $bytes): GdImage
    {
        $side = self::of($bytes);
        if (in_array($side, [2, 4, 5, 7], true)) {
            imageflip($image, $side === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($side) {
            3 => 180, 5, 8 => 90, 6, 7 => 270, default => 0,
        };
        $turned = $angle === 0 ? false : imagerotate($image, $angle, 0);
        if ($turned === false) {
            return $image;
        }
        imagesavealpha($turned, true);

        return $turned;
    }

    /** The orientation of a JPEG or WebP photo, 1 to 8. 1 is upright, and what anything unreadable counts as. */
    public static function of(string $bytes): int
    {
        $exif = self::exif($bytes);
        $little = str_starts_with($exif, 'II');
        if (strlen($exif) < 14 || (! $little && ! str_starts_with($exif, 'MM'))) {
            return 1;
        }
        $short = static fn (int $at): int => $at + 2 <= strlen($exif) ? unpack($little ? 'v' : 'n', $exif, $at)[1] : 0;
        $start = unpack($little ? 'V' : 'N', $exif, 4)[1];
        $entries = min($short($start), 200);
        for ($entry = 0; $entry < $entries; $entry++) {
            $at = $start + 2 + $entry * 12;
            if ($short($at) === 0x0112) {
                $side = $short($at + 8);

                return $side >= 1 && $side <= 8 ? $side : 1;
            }
        }

        return 1;
    }

    /** The block with the camera's notes, or nothing. */
    private static function exif(string $bytes): string
    {
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            for ($at = 12; $at + 8 <= strlen($bytes); $at += 8 + $size + ($size % 2)) {
                $size = unpack('V', $bytes, $at + 4)[1];
                if (substr($bytes, $at, 4) === 'EXIF') {
                    $block = substr($bytes, $at + 8, min($size, 65536));

                    return str_starts_with($block, "Exif\0\0") ? substr($block, 6) : $block;
                }
            }

            return '';
        }
        if (! str_starts_with($bytes, "\xFF\xD8")) {
            return '';
        }
        for ($at = 2; $at + 4 <= strlen($bytes) && $bytes[$at] === "\xFF"; $at += 2 + $size) {
            $marker = ord($bytes[$at + 1]);
            $size = unpack('n', $bytes, $at + 2)[1];
            // The picture itself begins: no notes after it.
            if ($marker === 0xDA || $size < 2) {
                break;
            }
            if ($marker === 0xE1 && substr($bytes, $at + 4, 6) === "Exif\0\0") {
                return substr($bytes, $at + 10, $size - 8);
            }
        }

        return '';
    }
}
