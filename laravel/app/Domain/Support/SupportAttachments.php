<?php

namespace App\Domain\Support;

use App\Domain\Crm\VisitMedia;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** One private image or PDF per support message, readable only by the two sides of that chat. */
class SupportAttachments
{
    public const MAX_KILOBYTES = 5120;

    public const RULES = ['nullable', 'file', 'mimetypes:image/jpeg,image/png,image/webp,application/pdf', 'max:'.self::MAX_KILOBYTES];

    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    public function __construct(private CompanyDocumentScanner $scanner) {}

    /** @return array{path: string, name: string, mime: string, bytes: int, digest: string} */
    public function store(UploadedFile $file, string $directory = 'support-attachments', ?string $id = null, string $field = 'attachment'): array
    {
        $source = $file->getRealPath();
        $mime = is_string($source) && is_file($source) ? (string) (new \finfo(FILEINFO_MIME_TYPE))->file($source) : '';
        if (! is_string($source) || ! isset(self::EXTENSIONS[$mime])) {
            throw ValidationException::withMessages([$field => 'Attach a JPG, PNG or WebP image, or a PDF.']);
        }
        if ($mime === 'application/pdf') {
            try {
                VisitMedia::inspect($file);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages([$field => collect($exception->errors())->flatten()->first()]);
            }
        } else {
            $size = @getimagesize($source);
            if ($size === false || $size['mime'] !== $mime) {
                throw ValidationException::withMessages([$field => 'The image could not be read.']);
            }
        }
        if ($this->scanner->configured()) {
            try {
                $clean = $this->scanner->clean($source);
            } catch (RuntimeException) {
                throw ValidationException::withMessages([$field => 'The file could not be checked right now. Please try again in a minute.']);
            }
            if (! $clean) {
                throw ValidationException::withMessages([$field => 'This file could not be accepted.']);
            }
        }
        $path = Storage::disk('local')->putFileAs($directory, $file, $id ?? (string) Str::ulid());
        $digest = hash_file('sha256', $source);
        abort_unless(is_string($path) && is_string($digest), 503, 'The file could not be stored. Please try again.');

        return ['path' => $path, 'name' => $this->displayName($file, $mime), 'mime' => $mime, 'bytes' => (int) $file->getSize(), 'digest' => $digest];
    }

    public function discard(?array $attachment): void
    {
        if ($attachment !== null) {
            Storage::disk('local')->delete($attachment['path']);
        }
    }

    public function respond(object $message): StreamedResponse
    {
        $disk = Storage::disk('local');
        $path = $message->attachment_path;
        abort_unless(is_string($path) && isset(self::EXTENSIONS[$message->attachment_mime]) && $disk->exists($path), 404);
        $image = str_starts_with($message->attachment_mime, 'image/');

        return $disk->response($path, $message->attachment_name, [
            'Content-Type' => $message->attachment_mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ], $image ? 'inline' : 'attachment');
    }

    private function displayName(UploadedFile $file, string $mime): string
    {
        $base = Str::of(pathinfo((string) $file->getClientOriginalName(), PATHINFO_FILENAME))
            ->replaceMatches('/[^A-Za-z0-9._ -]+/', '')->trim(' .')->limit(120, '')->value();

        return ($base !== '' ? $base : 'attachment').'.'.self::EXTENSIONS[$mime];
    }
}
