<?php

namespace App\Domain\Retention;

use App\Domain\Boq\QuotationFiles;
use App\Domain\Boq\QuotationPdf;
use App\Domain\Crm\ClientDocuments;
use App\Domain\Crm\VisitFileCleanup;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\WhatsApp\MediaStore;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** The private files a company saved with its work, whatever part of the CRM they belong to: client documents, site visit files, quotation PDFs and WhatsApp files. */
class StudioFiles
{
    /** Folder of each kind in the download. */
    public const FOLDERS = ['document' => 'Client documents', 'visit' => 'Site visits', 'quotation' => 'Quotation PDFs', 'whatsapp' => 'WhatsApp files'];

    public const REMOVED = 'This old file was deleted because the studio kept more than the Free plan allows.';

    public function __construct(private ManageQuota $quota, private ClientDocuments $documents, private QuotationFiles $quotations, private QuotationPdf $pdf, private MediaStore $media) {}

    /** Every file with its kind, id, name, size and date. */
    public static function of(int $tenantId): Builder
    {
        $files = DB::table('client_documents')->where('tenant_id', $tenantId)->whereNull('removed_at')->whereIn('state', ['clean', 'archived'])
            ->selectRaw("'document' as kind, id, CONCAT(label, '.', extension) as name, size_bytes as bytes, created_at")
            ->unionAll(DB::table('lead_task_attachments')->where('tenant_id', $tenantId)->selectRaw("'visit', id, original_name, size_bytes, created_at"))
            ->unionAll(DB::table('boq_quotation_deliveries')->where('tenant_id', $tenantId)->whereNull('pruned_at')->where('pdf_bytes', '>', 0)
                ->whereNotIn('status', ['pending', 'rendering', 'handing_off'])->selectRaw("'quotation', id, 'Quotation.pdf', pdf_bytes, created_at"))
            ->unionAll(DB::table('whatsapp_messages')->where('tenant_id', $tenantId)->where('media_state', 'ready')->whereNotNull('media_path')
                ->selectRaw("'whatsapp', id, COALESCE(media_name, 'WhatsApp file'), COALESCE(media_size, 0), created_at"));

        return DB::query()->fromSub($files, 'file');
    }

    public static function oldestFirst(int $tenantId): Builder
    {
        return self::of($tenantId)->orderBy('created_at')->orderBy('kind')->orderBy('id');
    }

    public static function bytes(int $tenantId): int
    {
        return (int) self::of($tenantId)->sum('bytes');
    }

    /** Where the file is on this server, or null when it is no longer there. */
    public function path(int $tenantId, string $kind, int $id): ?string
    {
        $path = match ($kind) {
            'document' => $this->documentPath($tenantId, $id),
            'visit' => $this->localPath($tenantId, DB::table('lead_task_attachments')->where('tenant_id', $tenantId)->where('id', $id)->value('stored_path')),
            'whatsapp' => $this->localPath($tenantId, DB::table('whatsapp_messages')->where('tenant_id', $tenantId)->where('id', $id)->value('media_path')),
            'quotation' => ($delivery = $this->delivery($tenantId, $id)) === null ? null : $this->pdf->path($delivery),
            default => null,
        };

        return $path !== null && is_file($path) && ! is_link($path) ? $path : null;
    }

    /** Deletes one file and gives its storage back. The record it belongs to stays. Runs as the company, inside a transaction. */
    public function remove(int $tenantId, string $kind, int $id): void
    {
        match ($kind) {
            'document' => $this->documents->discard($id),
            'visit' => $this->removeVisitFile($tenantId, $id),
            'quotation' => ($delivery = $this->delivery($tenantId, $id)) === null ? null : $this->quotations->discard($delivery),
            'whatsapp' => $this->removeWhatsAppFile($tenantId, $id),
            default => throw new \LogicException('Unknown kind of file.'),
        };
    }

    private function removeVisitFile(int $tenantId, int $id): void
    {
        $file = DB::table('lead_task_attachments')->where('tenant_id', $tenantId)->where('id', $id)->lockForUpdate()->first();
        if ($file === null) {
            return;
        }
        DB::table('lead_task_attachments')->where('id', $file->id)->delete();
        $this->quota->release(QuotaResource::Storage, 'visit-attachment:'.$file->public_id);
        VisitFileCleanup::schedule($tenantId, [$file->stored_path]);
    }

    private function removeWhatsAppFile(int $tenantId, int $id): void
    {
        $message = DB::table('whatsapp_messages')->where('tenant_id', $tenantId)->where('id', $id)->lockForUpdate()->first(['id', 'media_path']);
        if ($message === null) {
            return;
        }
        // Without its Meta number the file cannot be fetched again, which would only fill the storage once more.
        DB::table('whatsapp_messages')->where('id', $message->id)->update(['media_state' => 'failed', 'media_path' => null, 'media_id' => null, 'error' => self::REMOVED, 'updated_at' => now()]);
        $this->media->discard($message->media_path);
    }

    private function delivery(int $tenantId, int $id): ?object
    {
        return DB::table('boq_quotation_deliveries')->where('tenant_id', $tenantId)->where('id', $id)->first();
    }

    private function documentPath(int $tenantId, int $id): ?string
    {
        $public = DB::table('client_documents')->where('tenant_id', $tenantId)->where('id', $id)->value('public_id');

        return $public === null ? null : $this->documents->disk()->path($tenantId.'/'.$public);
    }

    /** Paths saved with a record are followed only inside the company's own folder. */
    private function localPath(int $tenantId, ?string $path): ?string
    {
        return $path === null || ! str_starts_with($path, 'tenants/'.$tenantId.'/') || str_contains($path, '..') ? null : Storage::disk('local')->path($path);
    }
}
