<?php

namespace App\Domain\Platform\Jobs;

use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ScanCompanyDocument implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 75;

    public array $backoff = [15, 60, 120];

    public function __construct(public int $tenant, public string $document)
    {
        $this->onQueue('documents')->afterCommit();
    }

    public function handle(CompanyDocumentScanner $scanner, RecordPlatformAudit $audit, TenantContext $context): void
    {
        $context->clear();
        try {
            $row = DB::table('company_documents')->where('tenant_id', $this->tenant)->where('public_id', $this->document)->where('state', 'quarantine')->first();
            if ($row === null) {
                return;
            }

            $path = Storage::disk('company-documents')->path($this->tenant.'/'.$this->document);
            $integrityVerified = is_file($path) && hash_equals($row->digest, (string) hash_file('sha256', $path));
            $state = $integrityVerified && $scanner->clean($path) ? 'clean' : 'rejected';

            DB::transaction(function () use ($audit, $row, $state, $context) {
                $changed = DB::table('company_documents')->where('tenant_id', $this->tenant)->where('id', $row->id)->where('state', 'quarantine')
                    ->update(['state' => $state, 'scanned_at' => now(), 'updated_at' => now()]);
                if ($changed === 1) {
                    if ($state === 'rejected') {
                        $this->releaseRejectedDocument($context);
                    }
                    $audit->handle(null, 'document.scanned', $this->document, $this->tenant, ['state' => $state]);
                }
            });
        } finally {
            $context->clear();
        }
    }

    public function failed(?Throwable $e): void
    {
        $context = app(TenantContext::class);
        $context->clear();
        try {
            DB::transaction(function () use ($context): void {
                $changed = DB::table('company_documents')
                    ->where('tenant_id', $this->tenant)
                    ->where('public_id', $this->document)
                    ->where('state', 'quarantine')
                    ->update(['state' => 'rejected', 'scanned_at' => now(), 'updated_at' => now()]);
                if ($changed === 1) {
                    $this->releaseRejectedDocument($context);
                    app(RecordPlatformAudit::class)->handle(null, 'document.scanned', $this->document, $this->tenant, ['state' => 'rejected', 'reason' => 'scan_job_failed']);
                }
            });
        } catch (Throwable) {
            // Never throw inside failed() handler.
        } finally {
            $context->clear();
        }
    }

    private function releaseRejectedDocument(TenantContext $context): void
    {
        if (DB::table('tenant_subscriptions')->where('tenant_id', $this->tenant)->exists()) {
            $context->set($this->tenant);
            try {
                app(ManageQuota::class)->release(QuotaResource::Storage, 'company-document:'.$this->document);
            } finally {
                $context->clear();
            }
        }
        $rel = $this->tenant.'/'.$this->document;
        DB::afterCommit(static function () use ($rel): void {
            Storage::disk('company-documents')->delete($rel);
        });
    }
}
