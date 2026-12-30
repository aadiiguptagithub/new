<?php

namespace App\Domain\Crm;

use App\Models\User;
use App\Support\DocumentImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The pictures a studio uploads for its quotations: the banner of the cover page and the signature. They are made
 * ready once, at the upload, and leave the server only inside a document or on the studio's own settings page.
 */
class StudioImages
{
    public const FOLDER = 'studio-documents';

    /** Each kind with the name people see, the largest upload in KB, and what is best to upload. */
    public const KINDS = [
        'quotation_banner' => ['label' => 'Quotation banner', 'kb' => 4096,
            'size' => 'Best size: 1600 × 900 px (16:9, landscape) · PNG, JPG or WebP · max 4 MB',
            'hint' => 'At least 1000 × 560 px. A picture of another shape is cut from the middle to 16:9.'],
        'signature' => ['label' => 'Signature', 'kb' => 2048,
            'size' => 'Best size: 600 × 200 px · PNG, JPG or WebP · max 2 MB',
            'hint' => 'A clear photo of your signature in dark ink on white paper is fine too: the paper is removed for you.'],
    ];

    public function __construct(private WorkspaceSettings $settings) {}

    public function save(User $actor, int $tenantId, string $kind, UploadedFile $file): void
    {
        $size = @getimagesize((string) $file->getRealPath());
        $refuse = fn (string $why) => throw ValidationException::withMessages([$kind => $why]);
        if ($size === false) {
            $refuse('Upload a valid PNG, JPG or WebP picture.');
        }
        if ($size[0] * $size[1] > DocumentImage::MAX_PIXELS) {
            $refuse('This picture is too large ('.$size[0].' × '.$size[1].' px). '.self::KINDS[$kind]['size'].'.');
        }
        [$wide, $high] = DocumentImage::BANNER_LEAST;
        if ($kind === 'quotation_banner' && (max($size[0], $size[1]) < $wide || min($size[0], $size[1]) < $high)) {
            $refuse('This picture is too small ('.$size[0].' × '.$size[1].' px) and would look blurred in print. Upload at least '.$wide.' × '.$high.' px.');
        }
        $bytes = (string) file_get_contents((string) $file->getRealPath());
        $ready = $kind === 'signature' ? DocumentImage::signature($bytes) : DocumentImage::banner($bytes);
        if ($ready === null) {
            $refuse($kind === 'signature' ? 'No signature could be seen in this picture. Upload dark ink on white paper, or a PNG with a clear background.' : 'This picture could not be read. Try saving it as JPG and upload it again.');
        }

        $disk = Storage::disk('local');
        $path = self::FOLDER.'/'.$tenantId.'/'.$kind.'-'.Str::lower((string) Str::ulid()).($kind === 'signature' ? '.png' : '.jpg');
        $before = $this->path($tenantId, $kind, $this->settings->read(fresh: true)['values']);
        $disk->put($path, (string) $ready);
        try {
            $this->settings->saveImage($actor, $kind, $path);
        } catch (\Throwable $problem) {
            $disk->delete($path);
            throw $problem;
        }
        if ($before !== null) {
            $disk->delete($before);
        }
    }

    public function remove(User $actor, int $tenantId, string $kind): void
    {
        $before = $this->path($tenantId, $kind, $this->settings->read(fresh: true)['values']);
        $this->settings->saveImage($actor, $kind, '');
        if ($before !== null) {
            Storage::disk('local')->delete($before);
        }
    }

    /**
     * The picture for a page or a PDF, or null while the studio has none.
     *
     * @param  array<string, mixed>  $values  the studio's saved settings
     */
    public function dataUri(int $tenantId, string $kind, array $values): ?string
    {
        $path = $this->path($tenantId, $kind, $values);
        $bytes = $path === null ? null : Storage::disk('local')->get($path);

        return is_string($bytes) ? DocumentImage::dataUri($bytes) : null;
    }

    /**
     * Only a file in the studio's own folder counts, whatever the settings say.
     *
     * @param  array<string, mixed>  $values
     */
    private function path(int $tenantId, string $kind, array $values): ?string
    {
        $path = (string) ($values[$kind.'_path'] ?? '');

        return preg_match('#\A'.self::FOLDER.'/'.$tenantId.'/'.$kind.'-[a-z0-9]+\.(?:png|jpg)\z#', $path) === 1 && Storage::disk('local')->exists($path) ? $path : null;
    }
}
