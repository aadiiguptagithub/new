<?php

namespace App\Domain\Crm;

use App\Domain\Platform\UploadedContents;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use ZipArchive;

final class VisitMedia
{
    private const TYPES = [
        'jpeg' => ['photo', 'image/jpeg'], 'jpg' => ['photo', 'image/jpeg'],
        'png' => ['photo', 'image/png'], 'gif' => ['photo', 'image/gif'], 'webp' => ['photo', 'image/webp'],
        'mp4' => ['video', 'video/mp4'], 'mov' => ['video', 'video/quicktime'], 'webm' => ['video', 'video/webm'],
        'pdf' => ['pdf', 'application/pdf'],
        'docx' => ['document', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xlsx' => ['document', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    ];

    /** A photo as a phone makes it. It is stored much smaller, as WebP. */
    public const PHOTO_MEGABYTES = 10;

    private const PROGRAM_ENDING = '/\.(?:php\d?|phtml|phar|exe|msi|com|scr|bat|cmd|ps1|vbs|js|mjs|jar|sh|cgi|pl|py|asp|aspx|jsp|html?|xhtml|svg|htaccess)(?:\.|\s*$)/i';

    public static function inspect(UploadedFile $file): array
    {
        $name = $file->getClientOriginalName();
        $ext = strtolower($file->getClientOriginalExtension());
        if ($file->isValid() && in_array($ext, ['heic', 'heif'], true)) {
            self::reject('This is an iPhone HEIC photo, which this browser could not turn into a JPG. On the iPhone choose Settings > Camera > Formats > Most Compatible, or send the photo as JPG.');
        }
        // "WhatsApp Image 2026-12-29 at 10.15.32.jpeg" is an ordinary name. A program's ending inside the name is not.
        if (! $file->isValid() || ! isset(self::TYPES[$ext]) || preg_match(self::PROGRAM_ENDING, pathinfo($name, PATHINFO_FILENAME)) === 1 ||
            trim(pathinfo($name, PATHINFO_FILENAME)) === '' || preg_match('/[\x00-\x1f\x7f:\x{202A}-\x{202E}]/u', $name)) {
            self::reject('Choose a photo (JPG, PNG, GIF, WebP), video (MP4, MOV, WebM), PDF, DOCX or XLSX file, for example kitchen.jpg.');
        }
        [$kind, $mime] = self::TYPES[$ext];
        $max = match ($kind) {
            'photo' => self::PHOTO_MEGABYTES, 'video' => 10, default => 5
        };
        $path = $file->getRealPath();
        if (! $path || ! is_file($path) || filesize($path) < 1 || max(filesize($path), $file->getSize()) > $max * 1024 * 1024) {
            self::reject("The maximum size for this file type is {$max} MB.");
        }
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if ($detected !== $mime && ! ($kind === 'document' && $detected === 'application/zip')) {
            self::reject('The file content does not match its extension.');
        }
        if ($kind === 'document') {
            self::office($path, $ext);
        } elseif ($kind === 'pdf') {
            if (! UploadedContents::safe($path, $mime)) {
                self::reject('Choose a valid PDF without scripts or embedded actions.');
            }
        } elseif ($kind === 'photo' && ! UploadedContents::safe($path, $mime)) {
            self::reject('The image could not be read.');
        }

        return [$kind, $mime, $ext];
    }

    private static function office(string $path, string $ext): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            self::reject('Invalid Office document.');
        }
        try {
            $total = 0;
            if ($zip->numFiles > 2000) {
                self::reject('Too many entries in Office document.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $total += $entry['size'];
                if ($total > 64 * 1024 * 1024 || ! empty($entry['encryption_method'])
                    || preg_match('~vbaProject|embeddings/|activeX/|(?:^|/)\.\./|\.(exe|js|cmd|bat|ps1|php)$~i', $entry['name'])) {
                    self::reject('Encrypted, oversized or active Office documents are not allowed.');
                }
            }
            [$main, $type, $root] = $ext === 'docx'
                ? ['word/document.xml', 'wordprocessingml.document', 'document']
                : ['xl/workbook.xml', 'spreadsheetml.sheet', 'workbook'];
            $types = $zip->getFromName('[Content_Types].xml', 524288);
            $content = $zip->getFromName($main, 8192);
            if (! $types || ! $content || stripos($types, 'macroEnabled') !== false
                || ! str_contains($types, $type.'.main+xml') || ! str_contains($types, '/'.$main)
                || ! preg_match('/<(?:\w+:)?'.$root.'\b/', $content)) {
                self::reject('Office document content does not match its extension.');
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Whether this server has the ffmpeg program. Ordinary web hosting often has not: a video is then kept as the
     * phone made it, instead of being refused.
     */
    public static function converts(): bool
    {
        $ffmpeg = (string) config('visit_media.ffmpeg');

        return (bool) Cache::remember('visit-media:converts:'.md5($ffmpeg), now()->addHour(), static function () use ($ffmpeg): int {
            try {
                return (int) ((new Process([$ffmpeg, '-version']))->disableOutput()->setTimeout(10)->run() === 0);
            } catch (\Throwable) {
                return 0;
            }
        });
    }

    public static function transcode(string $input, string $output, string $ext): void
    {
        $ffmpeg = config('visit_media.ffmpeg');
        $process = new Process([$ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error', '-xerror', '-n',
            '-protocol_whitelist', 'file', '-f', $ext === 'webm' ? 'matroska' : 'mov',
            '-max_pixels', '16777216', '-threads', '2', '-i', $input,
            '-map', '0:V:0', '-map', '0:a:0?', '-map_metadata', '-1', '-map_chapters', '-1',
            '-vf', "scale='min(1280,iw)':'min(1280,ih)':force_original_aspect_ratio=decrease:force_divisible_by=2",
            '-c:v', 'libvpx-vp9', '-deadline', 'realtime', '-cpu-used', '6', '-threads', '2',
            '-pix_fmt', 'yuv420p', '-crf', '34', '-b:v', '0', '-c:a', 'libopus', '-b:a', '64k',
            '-fs', '11534336', '-f', 'webm', $output]);
        try {
            $process->disableOutput()->setTimeout(90)->run();
        } catch (\Throwable) {
            self::reject('Video conversion unavailable or timed out. Please try a shorter clip.');
        }
        if (! $process->isSuccessful() || ! is_file($output) || filesize($output) > 10485760
            || (new \finfo(FILEINFO_MIME_TYPE))->file($output) !== 'video/webm') {
            self::reject('Video conversion failed. Check the clip, WebM size and server FFmpeg installation.');
        }
    }

    private static function reject(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
