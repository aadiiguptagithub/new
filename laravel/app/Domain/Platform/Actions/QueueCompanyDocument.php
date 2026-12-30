<?php

namespace App\Domain\Platform\Actions;

use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Platform\Jobs\ScanCompanyDocument;
use App\Domain\Platform\UploadedContents;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class QueueCompanyDocument
{
    public const ONBOARDING_TYPES = ['business_registration' => 'Business registration', 'gst_certificate' => 'GST certificate', 'owner_identity' => 'Owner identity proof', 'signed_agreement' => 'Signed agreement'];

    public function __construct(private CompanyDocumentScanner $scanner, private ManageQuota $quota, private TenantContext $context, private RecordPlatformAudit $audit) {}

    public function inspect(UploadedFile $upload, string $field): array
    {
        abort_unless($this->scanner->available(), 503, 'The document scanner is unavailable. Remove the files to onboard without them.');
        $extension = strtolower($upload->getClientOriginalExtension());
        $mime = match ($extension) {
            'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg', 'jpeg' => 'image/jpeg', default => null
        };
        $bytes = $upload->getSize();
        $hash = hash_file('sha256', $upload->getPathname());
        if ($mime === null || $upload->getMimeType() !== $mime || ! is_int($bytes) || $bytes < 1 || ! is_string($hash)) {
            throw ValidationException::withMessages([$field => 'The file contents do not match its extension.']);
        }
        if (! $this->scanner->configured() && ! UploadedContents::safe($upload->getPathname(), $mime)) {
            throw ValidationException::withMessages([$field => 'Choose a readable picture, or a PDF without scripts, forms that send data or files inside it.']);
        }

        return ['extension' => $extension, 'size_bytes' => $bytes, 'digest' => $hash];
    }

    /** Call in the company's transaction. Track the file for cleanup on rollback. */
    public function stage(int $tenant, int $actor, string $id, string $label, UploadedFile $upload, array $metadata, ?string $type = null): void
    {
        $this->context->set($tenant);
        try {
            $this->quota->reserve(QuotaResource::Storage, 'company-document:'.$id, $metadata['size_bytes']);
        } finally {
            $this->context->clear();
        }

        if (Storage::disk('company-documents')->putFileAs((string) $tenant, $upload, $id) === false) {
            throw new RuntimeException('Could not store the private document.');
        }
        $scanConfigured = $this->scanner->configured();
        DB::table('company_documents')->insert($metadata + [
            'public_id' => $id,
            'tenant_id' => $tenant,
            'uploaded_by' => $actor,
            'label' => $label,
            'onboarding_type' => $type,
            'state' => $scanConfigured ? 'quarantine' : 'clean',
            'scanned_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit->handle($actor, 'document.uploaded', $id, $tenant, ['size_bytes' => $metadata['size_bytes']]);
        if ($scanConfigured) {
            ScanCompanyDocument::dispatch($tenant, $id);
        }
    }

    public function removeRolledBackFiles(array $paths): void
    {
        if ($paths === []) {
            return;
        }
        $saved = DB::table('company_documents')->whereIn('public_id', array_keys($paths))->pluck('public_id')->all();
        Storage::disk('company-documents')->delete(array_values(array_diff_key($paths, array_flip($saved))));
    }
}
