<?php

namespace App\Domain\Boq;

use App\Domain\Crm\StudioImages;
use App\Domain\Tenancy\PaperColors;
use App\Support\DocumentImage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * What the studio itself puts on its quotation documents (the client web link, the PDF and the print view): its
 * colour, its logo, the banner of the cover, the signature, and who prepared the quotation.
 *
 * Pictures go into the page as data URIs. The PDF writers run without network access, and a client's web link
 * must not point at a file address inside the studio's workspace.
 */
class QuotationBranding
{
    /** Raised when the quotation paper itself is redesigned, so a PDF of the old design is made again. */
    private const DESIGN = 2;

    /** The settings that change how the paper looks. */
    private const PICTURES = ['brand_logo_path', 'quotation_banner_path', 'signature_path'];

    public function __construct(private StudioImages $images) {}

    /**
     * The variables every quotation view needs next to the snapshot.
     *
     * @param  object  $quote  a row of boq_quotations with at least tenant_id and created_by
     * @return array{colors: array<string, ?string>, companyLogo: ?string, banner: ?string, signature: ?string, preparedBy: ?string}
     */
    public function of(object $quote): array
    {
        $tenantId = (int) $quote->tenant_id;
        $values = $this->values($tenantId);

        return [
            'colors' => PaperColors::ofStudio($tenantId),
            'companyLogo' => $this->logo($tenantId, $values),
            'banner' => $this->images->dataUri($tenantId, 'quotation_banner', $values),
            'signature' => $this->images->dataUri($tenantId, 'signature', $values),
            'preparedBy' => DB::table('users')->where('id', $quote->created_by)->value('name'),
        ];
    }

    /** Changes with the design, the theme colour and every new logo, banner or signature: a PDF belongs to one look. */
    public function look(int $tenantId): string
    {
        $values = $this->values($tenantId);

        return implode('|', [self::DESIGN, PaperColors::ofStudio($tenantId)['main'], ...array_map(fn (string $key): string => (string) ($values[$key] ?? ''), self::PICTURES)]);
    }

    public function logoDataUri(int $tenantId): ?string
    {
        return $this->logo($tenantId, $this->values($tenantId));
    }

    /** @return array<string, mixed> */
    private function values(int $tenantId): array
    {
        $values = json_decode((string) DB::table('workspace_settings')->where('tenant_id', $tenantId)->value('preferences'), true);

        return is_array($values) ? $values : [];
    }

    /** @param  array<string, mixed>  $values */
    private function logo(int $tenantId, array $values): ?string
    {
        $path = (string) ($values['brand_logo_path'] ?? '');
        if (preg_match('#\Aworkspace-logos/'.$tenantId.'/[A-Za-z0-9._-]+\.(?:png|jpe?g|webp)\z#i', $path) !== 1) {
            return null;
        }

        // The file name changes with every upload, so a new logo never reuses an old entry.
        return Cache::remember('quotation-logo:v2:'.$tenantId.':'.sha1($path), now()->addDays(30), function () use ($path): ?string {
            $disk = Storage::disk('local');
            $bytes = $disk->exists($path) && $disk->size($path) <= DocumentImage::LOGO_BYTES ? (string) $disk->get($path) : '';

            return $bytes === '' ? null : DocumentImage::dataUri(DocumentImage::logo($bytes));
        });
    }
}
