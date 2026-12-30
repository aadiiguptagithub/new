<?php

namespace App\Domain\Crm\Jobs;

use App\Domain\Crm\ClientDocuments;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ScanClientDocument implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public int $tries = 3;

    public int $timeout = 75;

    public int $uniqueFor = 600;

    public array $backoff = [15, 60, 120];

    public function __construct(public int $tenant, public string $document)
    {
        $this->onQueue('documents')->afterCommit();
    }

    /**
     * Execute the job.
     */
    public function uniqueId(): string
    {
        return 'client-document:'.$this->tenant.':'.$this->document;
    }

    public function durableKey(): string
    {
        return hash('sha256', $this->uniqueId());
    }

    public function handle(CompanyDocumentScanner $scanner, ClientDocuments $documents, TenantContext $context): void
    {
        try {
            $context->set($this->tenant);
            $row = $documents->query()->where('public_id', $this->document)->where('state', 'quarantine')->first();
            if ($row === null) {
                return;
            }
            $path = $documents->disk()->path($this->tenant.'/'.$this->document);
            $clean = is_file($path) && hash_equals($row->digest, (string) hash_file('sha256', $path)) && $scanner->clean($path);
            DB::transaction(function () use ($documents, $row, $clean): void {
                if ($documents->query()->where('id', $row->id)->where('state', 'quarantine')->update(['state' => $clean ? 'clean' : 'rejected', 'scanned_at' => now(), 'updated_at' => now()]) === 1) {
                    if (! $clean) {
                        $this->releaseRejectedClientDocument($documents);
                    }
                    $documents->event($row, $clean ? 'clean' : 'rejected');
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
        $context->set($this->tenant);
        try {
            $documents = app(ClientDocuments::class);
            DB::transaction(function () use ($documents): void {
                $row = $documents->query()->where('public_id', $this->document)->where('state', 'quarantine')->first();
                if ($row !== null && $documents->query()->where('id', $row->id)->where('state', 'quarantine')->update(['state' => 'rejected', 'scanned_at' => now(), 'updated_at' => now()]) === 1) {
                    $this->releaseRejectedClientDocument($documents);
                    $documents->event($row, 'rejected');
                }
            });
        } catch (Throwable) {
            // Never throw inside failed() handler.
        } finally {
            $context->clear();
        }
    }

    private function releaseRejectedClientDocument(ClientDocuments $documents): void
    {
        if (DB::table('tenant_subscriptions')->where('tenant_id', $this->tenant)->exists()) {
            app(ManageQuota::class)->release(QuotaResource::Storage, 'client-document:'.$this->document);
        }
        $diskPath = $this->tenant.'/'.$this->document;
        DB::afterCommit(static function () use ($documents, $diskPath): void {
            $documents->disk()->delete($diskPath);
        });
    }
}
