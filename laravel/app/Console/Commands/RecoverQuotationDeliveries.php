<?php

namespace App\Console\Commands;

use App\Domain\Boq\Jobs\PrepareQuotation;
use App\Domain\Boq\QuotationFiles;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecoverQuotationDeliveries extends Command
{
    protected $signature = 'quotations:recover';

    protected $description = 'Recover committed pending document outbox work without replaying an SMTP handoff';

    public function handle(): int
    {
        $rows = DB::table('boq_quotation_deliveries')->where(function ($query) {
            $query->where(function ($pending) {
                $pending->where('status', 'pending')->where(fn ($lease) => $lease->whereNull('dispatched_at')->orWhere('dispatched_at', '<=', now()->subMinutes(10)));
            })->orWhere(fn ($stale) => $stale->whereIn('status', ['rendering', 'handing_off'])->where('updated_at', '<', now()->subMinutes(5)));
        })->orderBy('id')->limit(100)->get();
        foreach ($rows as $row) {
            if ($row->status === 'pending') {
                if ($row->job_key !== null && DB::table('jobs')->where(fn ($q) => $q->where('quotation_delivery_key', $row->job_key)->orWhere('payload', 'like', '%"quotation_delivery_key":"'.addcslashes((string) $row->job_key, '\\%_"').'"%'))->exists()) {
                    continue;
                }
                $reserved = DB::table('boq_quotation_deliveries')->where('id', $row->id)->where('status', 'pending')
                    ->where(fn ($lease) => $lease->whereNull('dispatched_at')->orWhere('dispatched_at', '<=', now()->subMinutes(10)))
                    ->update(['dispatched_at' => now()]);
                if ($reserved === 1) {
                    PrepareQuotation::dispatch($row->tenant_id, $row->public_id);
                }

                continue;
            }
            if (now()->subMinutes(5)->lessThanOrEqualTo($row->updated_at)) {
                continue;
            }
            $context = app(TenantContext::class);
            try {
                $context->set($row->tenant_id);
                DB::transaction(function () use ($row): void {
                    DB::table('tenants')->where('id', $row->tenant_id)->lockForUpdate()->firstOrFail();
                    $status = $row->status === 'handing_off' ? 'uncertain' : 'failed';
                    $changed = DB::table('boq_quotation_deliveries')->where('id', $row->id)->where('status', $row->status)->where('updated_at', $row->updated_at)
                        ->update(['status' => $status, 'failure_code' => 'worker_interrupted', 'updated_at' => now()]);
                    if ($changed === 1 && $row->mode === 'email') {
                        DB::table('boq_quotations')->where('tenant_id', $row->tenant_id)->where('id', $row->quotation_id)->where('status', 'send_queued')
                            ->update(['status' => 'draft', 'revision' => DB::raw('revision + 1'), 'updated_at' => now()]);
                    }
                    if ($changed === 1) {
                        if ($row->status === 'rendering' && $row->pdf_hash === null) {
                            app(QuotationFiles::class)->discard($row);
                        } else {
                            app(QuotationFiles::class)->releaseReservation($row->public_id);
                        }
                    }
                });
            } finally {
                $context->clear();
            }
        }

        return self::SUCCESS;
    }
}
