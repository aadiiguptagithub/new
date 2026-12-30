<?php

namespace App\Domain\WhatsApp;

use App\Domain\Crm\VisitMedia;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/** Private WhatsApp files of one company. They count towards its storage. */
class MediaStore
{
    private const UPLOADS = [
        'image/jpeg' => ['image', 'jpg'], 'image/png' => ['image', 'png'],
        'application/pdf' => ['document', 'pdf'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['document', 'xlsx'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['document', 'docx'],
        'video/mp4' => ['video', 'mp4'],
    ];

    /** What a customer may send that is kept here. Everything else stays in WhatsApp. */
    private const RECEIVED = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'video/mp4' => 'mp4', 'video/3gpp' => '3gp',
        'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/amr' => 'amr',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'application/msword' => 'doc', 'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];

    public function __construct(private TenantContext $context, private ManageQuota $quota, private CompanyDocumentScanner $scanner) {}

    /**
     * Checks a file by its content and keeps a private copy.
     *
     * @param  list<string>  $kinds  image, document, video or pdf
     * @return array{kind: string, path: string, mime: string, name: string, size: int}
     */
    public function keepUpload(UploadedFile $file, array $kinds, string $field = 'file'): array
    {
        $source = (string) $file->getRealPath();
        if (! $file->isValid() || ! is_file($source) || filesize($source) < 1 || filesize($source) > config('whatsapp.upload_kilobytes') * 1024) {
            throw ValidationException::withMessages([$field => 'Choose a file up to 5 MB that is not empty.']);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($source);
        $typed = strtolower($file->getClientOriginalExtension());
        // Office files are ZIP archives; their own check below looks inside.
        if ($mime === 'application/zip' && in_array($typed, ['xlsx', 'docx'], true)) {
            $mime = (string) array_find_key(self::UPLOADS, static fn (array $type): bool => $type[1] === $typed);
        }
        [$kind, $extension] = self::UPLOADS[$mime] ?? [null, null];
        if ($kind === null || ! (in_array($kind, $kinds, true) || in_array($extension, $kinds, true))) {
            throw ValidationException::withMessages([$field => 'This file type cannot be used here. Choose another file.']);
        }
        if ($kind === 'image' && ! $this->isImage($source, $mime)) {
            throw ValidationException::withMessages([$field => 'The image could not be read. Choose another one.']);
        }
        if ($kind === 'document') {
            try {
                VisitMedia::inspect(new UploadedFile($source, 'file.'.$extension, $mime, null, true));
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages([$field => collect($exception->errors())->flatten()->first()]);
            }
        }
        $this->scan($source, $field);
        $size = (int) filesize($source);
        $path = $this->reserve($size, $extension);
        try {
            if (Storage::disk('local')->putFileAs(dirname($path), $file, basename($path)) === false) {
                throw new RuntimeException('The file could not be stored.');
            }
        } catch (Throwable $exception) {
            $this->discard($path);
            throw $exception;
        }

        return ['kind' => $kind, 'path' => $path, 'mime' => $mime, 'name' => $this->name($file->getClientOriginalName(), $extension), 'size' => $size];
    }

    /**
     * Keeps a file fetched from Meta. The source file is left for the caller to delete.
     *
     * @return array{path: string, mime: string}
     */
    public function keepReceived(string $source, string $claimed): array
    {
        $found = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($source);
        $family = static fn (string $mime): string => explode('/', $mime)[0];
        $mime = isset(self::RECEIVED[$found]) ? $found : $claimed;
        // The stated type only settles what the content cannot tell; it never turns a page or program into a file we keep.
        $plausible = $found === $mime || $family($found) === $family($mime)
            || in_array($found, ['application/zip', 'application/octet-stream', 'application/x-ole-storage', 'application/CDFV2', 'application/ogg'], true)
            || ($found === 'video/mp4' && $mime === 'audio/mp4');
        if (! isset(self::RECEIVED[$mime]) || ! $plausible || (str_starts_with($found, 'text/') && $mime !== 'text/plain')) {
            throw new GraphFailure('This type of file is not kept here. Open it in WhatsApp on a phone.');
        }
        try {
            $this->scan($source, 'file');
        } catch (ValidationException) {
            throw new GraphFailure('This file did not pass the safety check.');
        }
        $path = $this->reserve((int) filesize($source), self::RECEIVED[$mime]);
        $stream = fopen($source, 'rb');
        try {
            if ($stream === false || Storage::disk('local')->put($path, $stream) === false) {
                throw new RuntimeException('The file could not be stored.');
            }
        } catch (Throwable $exception) {
            $this->discard($path);
            throw $exception;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return ['path' => $path, 'mime' => $mime];
    }

    /**
     * A copy of its own, so removing one record never removes the file of another.
     *
     * @return non-empty-string
     */
    public function copy(string $path): string
    {
        $disk = Storage::disk('local');
        if (! $this->owns($path) || ! $disk->exists($path)) {
            throw new GraphFailure('The file is no longer available. Choose it again.');
        }
        $new = $this->reserve((int) $disk->size($path), pathinfo($path, PATHINFO_EXTENSION));
        $disk->copy($path, $new);

        return $new;
    }

    public function discard(?string $path): void
    {
        if ($path !== null && $this->owns($path)) {
            Storage::disk('local')->delete($path);
            $this->quota->release(QuotaResource::Storage, 'whatsapp:'.basename($path));
        }
    }

    public function absolute(string $path): string
    {
        if (! $this->owns($path) || ! Storage::disk('local')->exists($path)) {
            throw new GraphFailure('The file is no longer available. Choose it again.');
        }

        return Storage::disk('local')->path($path);
    }

    public function owns(string $path): bool
    {
        return str_starts_with($path, $this->folder().'/') && ! str_contains($path, '..');
    }

    private function folder(): string
    {
        return 'tenants/'.$this->context->id().'/whatsapp';
    }

    /** @return non-empty-string */
    private function reserve(int $bytes, string $extension): string
    {
        $name = strtolower((string) Str::ulid()).'.'.$extension;
        $this->quota->reserve(QuotaResource::Storage, 'whatsapp:'.$name, max(1, $bytes));

        return $this->folder().'/'.$name;
    }

    private function isImage(string $source, string $mime): bool
    {
        $size = @getimagesize($source);

        return $size !== false && $size['mime'] === $mime;
    }

    private function scan(string $source, string $field): void
    {
        if (! $this->scanner->configured()) {
            return;
        }
        try {
            $clean = $this->scanner->clean($source);
        } catch (RuntimeException) {
            throw ValidationException::withMessages([$field => 'The file could not be checked right now. Try again in a minute.']);
        }
        if (! $clean) {
            throw ValidationException::withMessages([$field => 'This file could not be accepted.']);
        }
    }

    private function name(string $original, string $extension): string
    {
        $base = Str::of(pathinfo($original, PATHINFO_FILENAME))->replaceMatches('/[^\p{L}\p{N}._ ()-]+/u', '')->trim(' .')->limit(120, '')->value();

        return ($base !== '' ? $base : 'file').'.'.$extension;
    }
}
