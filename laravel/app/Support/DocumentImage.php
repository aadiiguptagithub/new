<?php

namespace App\Support;

use GdImage;

/**
 * Uploaded pictures made ready for a document: a logo, a signature or the banner of a quotation cover. Each comes out
 * cut, upright, no larger than print needs, and in a format every PDF writer reads.
 */
final class DocumentImage
{
    /** Largest uploaded logo that is used; the upload forms allow 2 MB. */
    public const LOGO_BYTES = 2_097_152;

    /** Larger pictures would need more memory than shared hosting gives one request. */
    public const MAX_PIXELS = 26_000_000;

    public const BANNER = [1600, 900];

    public const BANNER_LEAST = [1000, 560];

    /** A logo or signature this size is sharp in print; the document shows it at about a third. */
    private const SMALL = [600, 240];

    public static function dataUri(string $bytes): ?string
    {
        $mime = match (true) {
            str_starts_with($bytes, "\x89PNG") => 'image/png',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, 'GIF8') => 'image/gif',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };

        return $mime === null ? null : 'data:'.$mime.';base64,'.base64_encode($bytes);
    }

    /** One of the interior line drawings in resources/images/documents, for the dark parts of a document. */
    public static function drawing(string $name): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode((string) file_get_contents(resource_path('images/documents/'.$name.'.svg')));
    }

    /** Without its empty edge, so it lines up with the text on the paper. A logo that cannot be read stays as uploaded. */
    public static function logo(string $bytes): string
    {
        $source = self::open($bytes);
        if ($source === null) {
            return $bytes;
        }
        $area = self::inked($source) ?? [0, 0, imagesx($source), imagesy($source)];
        $jpeg = str_starts_with($bytes, "\xFF\xD8\xFF");
        $ready = self::write(self::resized($source, $area, self::SMALL), $jpeg);

        return $ready !== '' && ($area[2] < imagesx($source) || $area[3] < imagesy($source) || strlen($ready) < strlen($bytes) || str_starts_with($bytes, 'RIFF'))
            ? $ready
            : $bytes;
    }

    /** A signature as PNG on a clear background, also from a photo of white paper. Null when no ink can be found. */
    public static function signature(string $bytes): ?string
    {
        $source = self::open($bytes);
        if ($source === null) {
            return null;
        }
        $work = self::resized($source, [0, 0, imagesx($source), imagesy($source)], [1200, 1200]);
        if (! self::hasClearBackground($work)) {
            self::clearPaper($work);
        }
        $area = self::inked($work);
        $ready = $area === null ? '' : self::write(self::resized($work, $area, self::SMALL), false);

        return $ready === '' ? null : $ready;
    }

    /** The banner in the shape of the cover: cut from the middle to 16:9, as JPEG. */
    public static function banner(string $bytes): ?string
    {
        $source = self::open($bytes);
        if ($source === null) {
            return null;
        }
        [$width, $height] = [imagesx($source), imagesy($source)];
        $shape = self::BANNER[0] / self::BANNER[1];
        $area = $width / $height > $shape
            ? [(int) (($width - $height * $shape) / 2), 0, (int) ($height * $shape), $height]
            : [0, (int) (($height - $width / $shape) / 2), $width, (int) ($width / $shape)];
        $ready = self::write(self::resized($source, $area, self::BANNER, clear: false), true);

        return $ready === '' ? null : $ready;
    }

    /** The picture, turned the way the camera held it; null when it cannot be read here. */
    private static function open(string $bytes): ?GdImage
    {
        $size = function_exists('imagecreatefromstring') ? @getimagesizefromstring($bytes) : false;
        if (! is_array($size) || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }
        $turn = $size[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')
            ? [3 => 180, 6 => -90, 8 => 90][(int) ((@exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes)) ?: [])['Orientation'] ?? 1)] ?? 0
            : 0;

        return $turn === 0 ? $image : (imagerotate($image, $turn, 0) ?: $image);
    }

    /**
     * One part of a picture, scaled down to fit a size; it is never enlarged.
     *
     * @param  array{0: int, 1: int, 2: int, 3: int}  $area  left, top, width, height
     * @param  array{0: int, 1: int}  $fit
     */
    private static function resized(GdImage $source, array $area, array $fit, bool $clear = true): GdImage
    {
        [$left, $top, $width, $height] = $area;
        $ratio = min(1, $fit[0] / $width, $fit[1] / $height);
        $target = imagecreatetruecolor(max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)));
        imagefill($target, 0, 0, (int) imagecolorallocatealpha($target, 255, 255, 255, $clear ? 127 : 0));
        imagealphablending($target, ! $clear);
        imagesavealpha($target, $clear);
        imagecopyresampled($target, $source, 0, 0, $left, $top, imagesx($target), imagesy($target), $width, $height);

        return $target;
    }

    private static function write(GdImage $image, bool $jpeg): string
    {
        ob_start();
        $jpeg ? imagejpeg($image, null, 84) : imagepng($image, null, 9);

        return (string) ob_get_clean();
    }

    /**
     * The part of the picture that holds the drawing itself, without a clear or white edge; null for an empty picture.
     *
     * @return array{0: int, 1: int, 2: int, 3: int}|null left, top, width, height
     */
    private static function inked(GdImage $source): ?array
    {
        [$width, $height] = [imagesx($source), imagesy($source)];
        $small = self::resized($source, [0, 0, $width, $height], [240, 240]);
        [$across, $down] = [imagesx($small), imagesy($small)];
        [$left, $top, $right, $bottom] = [$across, $down, -1, -1];
        for ($y = 0; $y < $down; $y++) {
            for ($x = 0; $x < $across; $x++) {
                $colour = (int) imagecolorat($small, $x, $y);
                if (($colour >> 24 & 0x7F) <= 115 && min($colour >> 16 & 0xFF, $colour >> 8 & 0xFF, $colour & 0xFF) <= 247) {
                    [$left, $top, $right, $bottom] = [min($left, $x), min($top, $y), max($right, $x), max($bottom, $y)];
                }
            }
        }
        if ($right < 0) {
            return null;
        }
        // One step of the small copy is kept around the drawing, so no soft edge is cut.
        $step = max(1, $width / $across, $height / $down);
        $x = max(0, (int) floor(($left - 1) * $step));
        $y = max(0, (int) floor(($top - 1) * $step));

        return [$x, $y, max(1, min($width, (int) ceil(($right + 2) * $step)) - $x), max(1, min($height, (int) ceil(($bottom + 2) * $step)) - $y)];
    }

    /** Whether at least a tenth of the picture is see-through, as in a signature that was cut out before. */
    private static function hasClearBackground(GdImage $image): bool
    {
        $clear = $seen = 0;
        for ($y = 0; $y < imagesy($image); $y += 4) {
            for ($x = 0; $x < imagesx($image); $x += 4) {
                $seen++;
                $clear += (imagecolorat($image, $x, $y) >> 24 & 0x7F) > 100 ? 1 : 0;
            }
        }

        return $clear * 10 >= $seen;
    }

    /** Takes the paper out of a photo of a signature: everything about as bright as most of the picture turns clear. */
    private static function clearPaper(GdImage $image): void
    {
        $light = fn (int $colour): int => (int) ((($colour >> 16 & 0xFF) * 299 + ($colour >> 8 & 0xFF) * 587 + ($colour & 0xFF) * 114) / 1000);
        $levels = [];
        for ($y = 0; $y < imagesy($image); $y += 4) {
            for ($x = 0; $x < imagesx($image); $x += 4) {
                $levels[] = $light((int) imagecolorat($image, $x, $y));
            }
        }
        sort($levels);
        $paper = max(1, $levels[(int) (count($levels) * 0.6)]);
        [$ink, $blank] = [$paper * 0.55, $paper * 0.8];
        for ($y = 0; $y < imagesy($image); $y++) {
            for ($x = 0; $x < imagesx($image); $x++) {
                $colour = (int) imagecolorat($image, $x, $y);
                $level = $light($colour);
                $alpha = $level <= $ink ? 0 : ($level >= $blank ? 127 : (int) (127 * ($level - $ink) / ($blank - $ink)));
                imagesetpixel($image, $x, $y, $alpha << 24 | ($colour & 0xFFFFFF));
            }
        }
    }
}
