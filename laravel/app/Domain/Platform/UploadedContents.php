<?php

namespace App\Domain\Platform;

use App\Domain\Crm\PdfActions;

/** What can be said about a picture or PDF without a virus scanner: it is what its name says, and nothing in it runs. */
final class UploadedContents
{
    public static function safe(string $path, string $mime): bool
    {
        if ($mime !== 'application/pdf') {
            $picture = @getimagesize($path);

            return is_array($picture) && $picture['mime'] === $mime;
        }
        $bytes = (string) @file_get_contents($path);

        return str_starts_with($bytes, '%PDF-') && str_contains(substr($bytes, -1024), '%%EOF') && ! PdfActions::found($bytes);
    }
}
