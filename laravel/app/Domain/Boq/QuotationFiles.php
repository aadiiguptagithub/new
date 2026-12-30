<?php

namespace App\Domain\Boq;

use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

class QuotationFiles
{
    public const MAX_BYTES = 20_000_000;

    public function reserve(string $delivery): void
    {
        app(ManageQuota::class)->reserve(QuotaResource::Storage, 'quotation-reservation:'.$delivery, self::MAX_BYTES);
    }

    public function record(object $row, string $hash): void
    {
        DB::transaction(function () use ($row, $hash): void {
            app(BoqAccess::class)->lock();
            $bytes = app(QuotationPdf::class)->bytes($row);
            if ($bytes < 1 || $bytes > self::MAX_BYTES) {
                throw new RuntimeException('PDF exceeds the reserved storage limit.');
            }
            $quota = app(ManageQuota::class);
            $quota->release(QuotaResource::Storage, 'quotation-reservation:'.$row->public_id);
            $quota->reserve(QuotaResource::Storage, 'quotation-file:'.$row->public_id, $bytes);
            DB::table('boq_quotation_deliveries')->where('tenant_id', $row->tenant_id)->where('id', $row->id)->where('status', 'rendering')
                ->update(['pdf_hash' => $hash, 'pdf_bytes' => $bytes, 'updated_at' => now()]);
        });
    }

    public function releaseReservation(string $delivery): void
    {
        app(ManageQuota::class)->release(QuotaResource::Storage, 'quotation-reservation:'.$delivery);
    }

    public function discard(object $row): void
    {
        DB::transaction(function () use ($row): void {
            $tenant = app(TenantContext::class)->id();
            DB::table('tenants')->where('id', $tenant)->lockForUpdate()->firstOrFail();
            $row = DB::table('boq_quotation_deliveries')->where('tenant_id', $tenant)->where('id', $row->id)->lockForUpdate()->firstOrFail();
            $pdf = app(QuotationPdf::class);
            $path = $pdf->path($row);
            if (is_file($path) && ! File::delete($path)) {
                throw new RuntimeException('Private document could not be removed. Storage remains reserved.');
            }
            $temporary = $pdf->temporaryPath($row);
            if (is_dir($temporary) && ! File::deleteDirectory($temporary)) {
                throw new RuntimeException('Temporary document could not be removed.');
            }
            $quota = app(ManageQuota::class);
            $quota->release(QuotaResource::Storage, 'quotation-reservation:'.$row->public_id);
            $quota->release(QuotaResource::Storage, 'quotation-file:'.$row->public_id);
            DB::table('boq_quotation_deliveries')->where('id', $row->id)->update(['pdf_hash' => null, 'pdf_bytes' => 0, 'pruned_at' => now(), 'revoked_at' => now(), 'updated_at' => now()]);
        });
    }
}
