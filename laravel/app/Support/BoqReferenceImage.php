<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class BoqReferenceImage
{
    private const MAX_DIMENSION = 220;

    private const FALLBACK_DIMENSION = 160;

    private const MAX_BYTES = 28672;

    /**
     * @var list<string>
     */
    private const ALLOWED_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    public static function toDataUri(UploadedFile $file): string
    {
        $realPath = $file->getRealPath();
        $rawBytes = $realPath !== false ? (string) @file_get_contents($realPath) : '';
        if ($rawBytes === '') {
            throw ValidationException::withMessages(['reference_image' => 'The uploaded image could not be read.']);
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string) $finfo->buffer($rawBytes);
        if (! in_array($detectedMime, self::ALLOWED_MIMES, true)) {
            throw ValidationException::withMessages(['reference_image' => 'Upload a JPG, PNG, or WebP reference image.']);
        }

        $webpBytes = self::encodeWebp($rawBytes, $detectedMime, self::MAX_DIMENSION, 78);
        if (strlen($webpBytes) > self::MAX_BYTES) {
            $webpBytes = self::encodeWebp($rawBytes, $detectedMime, self::FALLBACK_DIMENSION, 64);
        }

        return 'data:image/webp;base64,'.base64_encode($webpBytes);
    }

    private static function encodeWebp(string $rawBytes, string $detectedMime, int $maxDimension, int $quality): string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp')) {
            if ($detectedMime === 'image/webp' && str_starts_with($rawBytes, 'RIFF') && substr($rawBytes, 8, 4) === 'WEBP') {
                return $rawBytes;
            }

            throw ValidationException::withMessages(['reference_image' => 'WebP image conversion requires the PHP GD extension.']);
        }

        if (function_exists('getimagesizefromstring')) {
            $dims = @getimagesizefromstring($rawBytes);
            if (! is_array($dims) || $dims[0] < 1 || $dims[1] < 1 || $dims[0] > 8000 || $dims[1] > 8000 || ($dims[0] * $dims[1]) > 40_000_000) {
                throw ValidationException::withMessages(['reference_image' => 'Reference image dimensions must not exceed 8000×8000 pixels (40 MP).']);
            }
        }

        $source = @imagecreatefromstring($rawBytes);
        if ($source === false) {
            throw ValidationException::withMessages(['reference_image' => 'The uploaded reference image is corrupted or unreadable.']);
        }

        try {
            $width = imagesx($source);
            $height = imagesy($source);

            if (! imageistruecolor($source)) {
                imagepalettetotruecolor($source);
            }
            imagealphablending($source, true);
            imagesavealpha($source, true);

            $target = $source;
            $maxSide = max($width, $height);
            if ($maxSide > $maxDimension) {
                $ratio = $maxDimension / $maxSide;
                $newW = max(1, (int) round($width * $ratio));
                $newH = max(1, (int) round($height * $ratio));
                $resized = imagecreatetruecolor($newW, $newH);
                if ($resized !== false) {
                    imagealphablending($resized, false);
                    imagesavealpha($resized, true);
                    imagecopyresampled($resized, $source, 0, 0, 0, 0, $newW, $newH, $width, $height);
                    $target = $resized;
                }
            }

            $target = PhotoOrientation::upright($target, $rawBytes);

            ob_start();
            $ok = imagewebp($target, null, $quality);
            $webpBytes = (string) ob_get_clean();

            if ($target !== $source) {
                imagedestroy($target);
            }

            if (! $ok || $webpBytes === '' || ! str_starts_with($webpBytes, 'RIFF')) {
                throw ValidationException::withMessages(['reference_image' => 'Could not convert reference image to WebP.']);
            }

            return $webpBytes;
        } finally {
            imagedestroy($source);
        }
    }
}
