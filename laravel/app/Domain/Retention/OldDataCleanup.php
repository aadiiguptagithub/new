<?php

namespace App\Domain\Retention;

use App\Domain\Boq\QuotationFiles;
use App\Domain\Crm\BoqRequests;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deletes the oldest data of one company until it fits the Free plan again: projects, BOQs, quotations, then files.
 * Leads, clients, team, forms, chats and settings are never touched.
 *
 * It works in small steps. Before each one the company is locked and everything is checked again, so a payment,
 * a longer date or the switch in SaaS Admin stops it at once.
 */
class OldDataCleanup
{
    private const FILES_PER_STEP = 50;

    public const REASON = 'Deleted because the studio had no paid plan and kept more than the Free plan allows.';

    /** @var list<string> files that could not be deleted in this run, as "kind:id" */
    private array $stuck = [];

    public function __construct(
        private TenantContext $context,
        private FreeLimitRules $rules,
        private FreeLimitExcess $excess,
        private StudioFiles $files,
        private QuotationFiles $quotations,
        private ManageQuota $quota,
        private LeadDirectory $leads,
        private BoqRequests $requests,
    ) {}

    /** @return array{done: bool, deleted: array<string, int>} done: the company is within the Free plan now */
    public function run(int $tenantId, float $until): array
    {
        $this->stuck = [];
        $deleted = [];
        $this->context->set($tenantId);
        try {
            do {
                $step = DB::transaction(fn (): array|bool => $this->step($tenantId), 3);
                if (is_bool($step)) {
                    return ['done' => $step, 'deleted' => $deleted];
                }
                foreach ($step as $kind => $amount) {
                    $deleted[$kind] = ($deleted[$kind] ?? 0) + $amount;
                }
            } while (microtime(true) < $until);
        } finally {
            $this->context->clear();
        }

        return ['done' => false, 'deleted' => $deleted];
    }

    /** @return array<string, int>|bool what this step deleted, true when nothing is left to delete, false when it has to stop */
    private function step(int $tenantId): array|bool
    {
        DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
        DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->lockForUpdate()->first();
        $notice = DB::table(FreeLimitRules::TABLE)->where('tenant_id', $tenantId)->lockForUpdate()->first();
        $due = $notice !== null && ! $notice->exempt && $notice->delete_after !== null && $notice->delete_after <= now()->toDateTimeString();
        if (! $due || ! $this->rules->deletes() || ! $this->excess->studios($tenantId)->exists()) {
            return false;
        }
        $excess = $this->excess->of($tenantId);
        if ($excess === []) {
            return true;
        }

        return match (array_key_first($excess)) {
            'projects' => $this->forgetWork($tenantId, (int) DB::table('projects as p')->join('boq_quotations as q', 'q.id', '=', 'p.quotation_id')->where('p.tenant_id', $tenantId)->orderBy('p.id')->value('q.template_id')),
            'boqs' => $this->forgetWork($tenantId, (int) DB::table('boq_templates')->where('tenant_id', $tenantId)->where('kind', 'scope')->where('status', 'active')->orderBy('id')->value('id')),
            'quotations' => $this->forgetWork($tenantId, (int) DB::table('boq_quotations')->where('tenant_id', $tenantId)->orderBy('id')->value('template_id'), keepBoq: true),
            default => $this->forgetFiles($tenantId, $excess['storage']['over']),
        };
    }

    /**
     * Deletes one BOQ with everything made from it. Its lead, its client and the client's documents stay.
     *
     * @return array<string, int>
     */
    private function forgetWork(int $tenantId, int $templateId, bool $keepBoq = false): array
    {
        $owned = static fn (string $table) => DB::table($table)->where('tenant_id', $tenantId);
        $boq = $owned('boq_templates')->where('id', $templateId)->where('kind', 'scope')->lockForUpdate()->firstOrFail();
        $lead = $owned('leads')->where('id', $boq->lead_id)->lockForUpdate()->firstOrFail();
        $quotes = $owned('boq_quotations')->where('template_id', $boq->id)->lockForUpdate()->pluck('id')->all();

        $projects = $owned('projects')->whereIn('quotation_id', $quotes)->lockForUpdate()->pluck('name', 'id');
        if ($projects->isNotEmpty()) {
            // The lead was known as this client's only through the project. It stays the client's lead.
            $owned('leads')->where('id', $lead->id)->whereNull('client_id')->update(['client_id' => $owned('lead_conversions')->where('lead_id', $lead->id)->value('client_id')]);
            $owned('client_documents')->whereIn('project_id', $projects->keys())->update(['project_id' => null]);
            $owned('lead_conversions')->whereIn('project_id', $projects->keys())->delete();
            $owned('projects')->whereIn('id', $projects->keys())->delete();
            $this->quota->release(QuotaResource::Projects, 'conversion:'.$lead->public_id);
        }
        foreach ($owned('boq_quotation_deliveries')->whereIn('quotation_id', $quotes)->get() as $delivery) {
            $this->quotations->discard($delivery);
        }
        foreach (['boq_quotation_remarks', 'boq_quotation_deliveries', 'boq_quotation_events'] as $table) {
            $owned($table)->whereIn('quotation_id', $quotes)->delete();
        }
        $owned('boq_quotations')->whereIn('previous_id', $quotes)->update(['previous_id' => null]);
        $owned('boq_quotations')->whereIn('id', $quotes)->delete();

        if (! $keepBoq) {
            $owned('boq_template_lines')->where('template_id', $boq->id)->update(['current_calculation_id' => null]);
            foreach (['boq_line_calculations', 'boq_template_lines'] as $table) {
                $owned($table)->where('template_id', $boq->id)->delete();
            }
            $owned('boq_template_groups')->where('template_id', $boq->id)->update(['parent_id' => null]);
            foreach (['boq_template_groups', 'boq_workspace_versions'] as $table) {
                $owned($table)->where('template_id', $boq->id)->delete();
            }
            $owned('boq_templates')->where('id', $boq->id)->delete();
            $this->requests->closeAfterDeletion($lead, self::REASON);
        }
        $this->leads->activity($lead, null, 'lead.old_work_deleted', self::REASON, array_filter([
            'title' => $projects->isEmpty() ? $boq->name : $projects->first(), 'quotations' => count($quotes),
        ]));

        return array_filter(['projects' => $projects->count(), 'boqs' => $keepBoq ? 0 : 1, 'quotations' => $quotes === [] ? 0 : 1]);
    }

    /** @return array<string, int>|false */
    private function forgetFiles(int $tenantId, int $over): array|false
    {
        $gone = ['files' => 0, 'bytes' => 0];
        $files = StudioFiles::oldestFirst($tenantId)
            ->when($this->stuck !== [], fn ($files) => $files->whereNotIn(DB::raw("CONCAT(kind, ':', id)"), $this->stuck))
            ->limit(self::FILES_PER_STEP)->get();
        foreach ($files as $file) {
            if ($gone['bytes'] >= $over) {
                break;
            }
            try {
                DB::transaction(fn () => $this->files->remove($tenantId, (string) $file->kind, (int) $file->id));
                $gone['files']++;
                $gone['bytes'] += (int) $file->bytes;
            } catch (Throwable $exception) {
                // One file that cannot be deleted must not keep the others. It is tried again in the next run.
                report($exception);
                $this->stuck[] = $file->kind.':'.$file->id;
            }
        }
        if ($gone['files'] > 0) {
            return $gone;
        }

        // Only files that cannot be deleted are left, or none at all: stop here instead of going round for ever.
        return $files->isEmpty() ? false : [];
    }
}
