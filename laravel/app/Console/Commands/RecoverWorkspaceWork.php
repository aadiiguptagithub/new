<?php

namespace App\Console\Commands;

use App\Domain\Crm\ClientDocuments;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Support\SupportNotifications;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\WorkspaceRoles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

#[Signature('workspace:recover {--tenant= : Restrict to an internal tenant ID}')]
#[Description('Recover durable workspace notification and document work in bounded database-locked batches')]
class RecoverWorkspaceWork extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(TenantContext $context, SupportNotifications $notifications, ClientDocuments $documents, WorkspaceRoles $roles, LeadDistributor $distributor): int
    {
        $selected = $this->option('tenant');
        if ($selected !== null && (! ctype_digit((string) $selected) || (int) $selected < 1)) {
            return self::INVALID;
        }
        $lock = Cache::lock('atelier:'.config('app.env').':workspace-recovery', 120);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        try {
            $cursorKey = 'atelier:'.config('app.env').':workspace-recovery:cursor';
            $cursor = (int) Cache::get($cursorKey, 0);
            $candidates = fn (int $after) => DB::table('tenants')->where('id', '>', $after)->where(function ($tenants): void {
                $tenants->whereExists(fn ($rows) => $rows->selectRaw('1')->from('support_notification_outbox')->whereColumn('tenant_id', 'tenants.id')
                    ->where(fn ($due) => $due->where('state', 'pending')
                        ->orWhere(fn ($queued) => $queued->where('state', 'queued')->where('queued_at', '<', now()->subMinutes(10)))
                        ->orWhere(fn ($sending) => $sending->where('state', 'sending')->where('started_at', '<', now()->subMinutes(15)))))
                    ->orWhereExists(fn ($rows) => $rows->selectRaw('1')->from('client_documents')->whereColumn('tenant_id', 'tenants.id')->whereNull('removed_at')
                        ->where(fn ($due) => $due->where(fn ($scan) => $scan->where('state', 'quarantine')->whereNull('archived_at'))
                            ->orWhere('archived_at', '<=', now()->subDays(30))))
                    ->orWhereExists(WorkspaceRoles::expiredInvitationCandidates()->selectRaw('1')->whereColumn('tenant_id', 'tenants.id'))
                    ->orWhereExists(LeadDistributor::tenantsWithQueuedLeads()->selectRaw('1')->whereColumn('tenant_id', 'tenants.id'));
            })->orderBy('id')->limit(100)->pluck('id')->all();
            $tenants = $selected === null ? $candidates($cursor) : [(int) $selected];
            if ($selected === null) {
                if ($tenants === [] && $cursor > 0) {
                    $tenants = $candidates(0);
                }
                Cache::put($cursorKey, $tenants === [] ? 0 : end($tenants), now()->addDays(7));
            }
            foreach ($tenants as $tenant) {
                try {
                    $context->set($tenant);
                    $notifications->recover();
                    foreach ($documents->query()->where('state', 'quarantine')->whereNull('archived_at')->orderBy('id')->limit(20)->pluck('public_id') as $document) {
                        if (! $documents->failMissingUpload($document)) {
                            $documents->queueScan($document);
                        }
                    }
                    $documents->prune();
                    $roles->expireInvitations();
                    $distributor->drainFifoQueuesNow((int) $tenant);
                } finally {
                    $context->clear();
                }
            }

            return self::SUCCESS;
        } finally {
            $context->clear();
            $lock->release();
        }
    }
}
