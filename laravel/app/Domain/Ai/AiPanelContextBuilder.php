<?php

namespace App\Domain\Ai;

use App\Domain\Boq\BoqLeadScope;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\FriendlyUrl;
use App\Support\WorkScheduleClock;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class AiPanelContextBuilder
{
    public function __construct(private TenantContext $tenant, private BoqLeadScope $boqScope, private AiKnowledge $knowledge) {}

    /**
     * Build a strictly isolated, role-gated, PII/secret-free context snapshot
     * for ONLY the currently authenticated panel and active tenant.
     *
     * $privacy decides what stands in the place of a client's name. Whoever sends the result outside passes the one
     * of the studio; without one the names stand as they are.
     *
     * With a question, the records of the studio that fit it are part of the result, as far as this member may see them.
     *
     * @return array{scope_label: string, role_label: string, context: array<string, mixed>}
     */
    public function build(Request $request, Panel $panel, ?string $currentPath = null, ?AiPrivacy $privacy = null, ?string $question = null, string $before = ''): array
    {
        if ($panel === Panel::Platform) {
            return $this->buildPlatformContext($request);
        }
        $privacy ??= new AiPrivacy(shared: true);
        $built = $this->buildWorkspaceContext($request, $currentPath, $privacy);

        // Everything typed by people is data: one line each, no control characters, no other client's name inside it.
        $context = AiText::cleanAll($built['context']);
        if ($question !== null && $this->knowledge->on($this->tenant->id())) {
            try {
                // These texts are cleaned where they are read, with a length of their own.
                $context += $this->knowledge->forQuestion($question, $before, $privacy, $this->cleanPath($currentPath));
            } catch (QueryException $e) {
                // The assistant still answers, with what it sees without the look-up.
                report($e);
            }
        }
        $texts = [$built['scope_label']];
        array_walk_recursive($context, function (mixed $value) use (&$texts): void {
            if (is_string($value)) {
                $texts[] = $value;
            }
        });
        $privacy->learn($this->tenant->id(), $texts);
        $built['context'] = $privacy->maskAll($context);
        $built['role_label'] = AiText::clean($built['role_label'], 60);

        return $built;
    }

    /**
     * @return array{scope_label: string, role_label: string, context: array<string, mixed>}
     */
    private function buildWorkspaceContext(Request $request, ?string $currentPath, AiPrivacy $privacy): array
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->status === 'active', 403);
        Gate::authorize(Permission::ReadWorkspace->value);

        // Fail closed if no tenant context is bound
        $tenantId = $this->tenant->id();
        abort_unless($tenantId > 0, 403);

        // Re-verify live active membership in DB for this exact (user_id, tenant_id)
        $membership = DB::table('memberships')
            ->join('tenants', 'tenants.id', '=', 'memberships.tenant_id')
            ->where('memberships.tenant_id', $tenantId)
            ->where('memberships.user_id', $user->id)
            ->where('memberships.status', 'active')
            ->where('tenants.status', 'active')
            ->first(['memberships.id as membership_id', 'memberships.role', 'tenants.name as studio_name']);
        abort_if($membership === null, 403);

        $studioName = (string) $membership->studio_name;
        $role = (string) $membership->role;

        $canLeads = Gate::allows(Permission::EditLeads->value);
        $canViewAllLeads = Gate::allows(Permission::ViewAllLeads->value);
        $canBoq = Gate::allows(Permission::EditBoq->value);
        $canManage = Gate::allows(Permission::ManageCompany->value);
        $currentMemberId = (int) ($membership->membership_id ?? 0);

        $snapshot = [
            'panel' => 'client_workspace',
            'studio_name' => $studioName,
            'signed_in_role' => $role,
            'current_screen' => $this->cleanPath($currentPath),
            'counts' => ($canViewAllLeads || $canBoq) ? [
                'confirmed_clients' => DB::table('clients')->where('tenant_id', $tenantId)->count(),
                'confirmed_projects' => DB::table('projects')->where('tenant_id', $tenantId)->count(),
            ] : [],
        ];

        if ($canLeads) {
            $snapshot['counts']['total_leads'] = DB::table('leads')
                ->where('tenant_id', $tenantId)
                ->when(! $canViewAllLeads, fn ($q) => $q->where('assignee_id', $currentMemberId))
                ->count();
            $snapshot['counts']['open_tasks_due_today'] = WorkScheduleClock::current()
                ->dueByTonight($tenantId, $canViewAllLeads ? null : $currentMemberId)
                ->count();

            $recentLeads = DB::table('leads as lead')
                ->leftJoin('lead_statuses as st', fn ($j) => $j->on('st.id', '=', 'lead.status_id')->on('st.tenant_id', '=', 'lead.tenant_id'))
                ->where('lead.tenant_id', $tenantId)
                ->when(! $canViewAllLeads, fn ($q) => $q->where('lead.assignee_id', $currentMemberId))
                ->orderByDesc('lead.id')
                ->limit(8)
                ->get(['lead.name', 'lead.source', 'st.name as status_name']);

            $snapshot['recent_leads'] = $recentLeads->map(fn (object $l): array => [
                'lead_name' => $privacy->name((string) $l->name),
                'status' => (string) ($l->status_name ?? 'New'),
                'source' => (string) $l->source,
            ])->values()->all();
        }

        if ($canBoq) {
            $snapshot['counts']['rate_catalogue_items'] = DB::table('boq_catalogue_items')
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->count();
            // A BOQ Maker's assistant knows only the BOQs and quotations of the leads given to them.
            $snapshot['counts']['active_boqs'] = $this->boqScope->limitDocuments(DB::table('boq_templates'))
                ->where('boq_templates.tenant_id', $tenantId)
                ->where('boq_templates.kind', 'scope')
                ->count();
            $snapshot['counts']['saved_quotations'] = $this->quotations($tenantId)->count();

            $approvedMinor = (int) $this->quotations($tenantId)
                ->where('status', 'accepted')
                ->where('is_final', true)
                ->sum('grand_total_minor');
            $snapshot['approved_quotations_value_inr'] = '₹'.PlanPrice::formatIndian($approvedMinor);

            $recentQuotes = $this->boqScope->limit(DB::table('boq_quotations as q'), 'q.lead_id')
                ->leftJoin('leads as lead', fn ($j) => $j->on('lead.id', '=', 'q.lead_id')->on('lead.tenant_id', '=', 'q.tenant_id'))
                ->where('q.tenant_id', $tenantId)
                ->orderByDesc('q.id')
                ->limit(6)
                ->get(['q.number', 'q.edition', 'q.status', 'q.grand_total_minor', 'lead.name as lead_name']);

            $snapshot['recent_quotations'] = $recentQuotes->map(fn (object $q): array => [
                'number' => (string) $q->number,
                'edition' => 'V'.(int) $q->edition,
                'lead_or_client' => $q->lead_name === null ? 'Studio Lead' : $privacy->name((string) $q->lead_name),
                'status' => (string) $q->status,
                'grand_total_inr' => '₹'.PlanPrice::formatIndian((int) $q->grand_total_minor),
            ])->values()->all();

            $sampleCatalogue = DB::table('boq_catalogue_items as item')
                ->join('boq_catalogue_item_versions as ver', fn ($j) => $j->on('ver.id', '=', 'item.current_version_id')->on('ver.tenant_id', '=', 'item.tenant_id'))
                ->leftJoin('boq_categories as cat', fn ($j) => $j->on('cat.id', '=', 'item.category_id')->on('cat.tenant_id', '=', 'item.tenant_id'))
                ->leftJoin('boq_units as unit', fn ($j) => $j->on('unit.id', '=', 'ver.unit_id')->on('unit.tenant_id', '=', 'ver.tenant_id'))
                ->where('item.tenant_id', $tenantId)
                ->where('item.status', 'active')
                ->orderBy('ver.name')
                ->limit(15)
                ->get(['item.code', 'ver.name', 'cat.name as category_name', 'unit.code as unit_code', 'ver.material_rate_minor', 'ver.labour_rate_minor']);

            $snapshot['rate_catalogue_sample'] = $sampleCatalogue->map(fn (object $it): array => [
                'code' => (string) ($it->code ?? ''),
                'item' => (string) $it->name,
                'category' => (string) ($it->category_name ?? 'General'),
                'unit' => (string) ($it->unit_code ?? 'sqft'),
                'base_rate_inr' => '₹'.PlanPrice::format(((int) $it->material_rate_minor) + ((int) $it->labour_rate_minor)),
            ])->values()->all();
        }

        if ($canManage) {
            $snapshot['counts']['published_lead_forms'] = DB::table('lead_forms')
                ->where('tenant_id', $tenantId)
                ->where('kind', 'lead')
                ->whereNull('archived_at')
                ->count();
            $snapshot['counts']['team_members'] = DB::table('memberships')
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->count();
        }

        // Enrich with active page entity ONLY within this exact tenant_id
        $pageDetail = $this->resolveCurrentPageDetail($privacy, $tenantId, $this->cleanPath($currentPath), $canLeads, $canBoq, $canViewAllLeads, $currentMemberId);
        if ($pageDetail !== null) {
            $snapshot['focused_record'] = $pageDetail;
        }

        return [
            'scope_label' => "Client Workspace: {$studioName}",
            'role_label' => ucfirst($role),
            'context' => $snapshot,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveCurrentPageDetail(AiPrivacy $privacy, int $tenantId, string $path, bool $canLeads, bool $canBoq, bool $canViewAllLeads = false, int $currentMemberId = 0): ?array
    {
        if ($canBoq && preg_match('#\A/quotations/([A-Za-z0-9-]+)\z#', $path, $m) === 1) {
            $q = FriendlyUrl::where($this->quotations($tenantId), $m[1])->first([
                'number', 'edition', 'status', 'grand_total_minor', 'snapshot',
            ]);
            if ($q !== null) {
                $snap = is_string($q->snapshot) ? json_decode($q->snapshot, true) : null;
                $lines = [];
                foreach (array_slice((array) ($snap['lines'] ?? []), 0, 12) as $line) {
                    if (is_array($line)) {
                        $lines[] = [
                            'description' => (string) ($line['name'] ?? $line['description'] ?? ''),
                            'qty' => (string) ($line['quantity'] ?? $line['billable_quantity'] ?? ''),
                            'unit' => (string) ($line['unit'] ?? $line['unit_code'] ?? ''),
                            'amount_inr' => '₹'.PlanPrice::formatIndian((int) ($line['amounts']['total_minor'] ?? $line['total_minor'] ?? 0)),
                        ];
                    }
                }

                return [
                    'type' => 'quotation',
                    'number' => (string) $q->number,
                    'edition' => 'V'.(int) $q->edition,
                    'status' => (string) $q->status,
                    'grand_total_inr' => '₹'.PlanPrice::formatIndian((int) $q->grand_total_minor),
                    'client_name' => $privacy->name((string) ($snap['recipient']['name'] ?? $snap['client']['name'] ?? 'Client')),
                    'line_items' => $lines,
                ];
            }
        }

        if ($canBoq && preg_match('#\A/boqs/([A-Za-z0-9-]+)#', $path, $m) === 1) {
            $boq = FriendlyUrl::where($this->boqScope->limitDocuments(DB::table('boq_templates'))
                ->where('boq_templates.tenant_id', $tenantId)->where('boq_templates.kind', 'scope'), $m[1], 'boq_templates')->first([
                    'boq_templates.id', 'boq_templates.name', 'boq_templates.status', 'boq_templates.budget_minor', 'boq_templates.lead_id',
                ]);
            if ($boq !== null) {
                // A BOQ is mostly named after its client: that name is recognised in the title below.
                $privacy->name((string) DB::table('leads')->where('tenant_id', $tenantId)->where('id', $boq->lead_id)->value('name'));
                $groups = DB::table('boq_template_groups')
                    ->where('tenant_id', $tenantId)
                    ->where('template_id', $boq->id)
                    ->pluck('name')
                    ->all();
                $items = DB::table('boq_template_lines as line')
                    ->join('boq_catalogue_item_versions as rate', fn ($j) => $j->on('rate.id', '=', 'line.catalogue_version_id')->on('rate.tenant_id', '=', 'line.tenant_id'))
                    ->where('line.tenant_id', $tenantId)
                    ->where('line.template_id', $boq->id)
                    ->whereNull('line.archived_at')
                    ->where('line.included', true)
                    ->limit(15)
                    ->get(['rate.name', 'line.quantity']);

                return [
                    'type' => 'boq_workspace',
                    'boq_name' => (string) $boq->name,
                    'status' => (string) $boq->status,
                    'target_budget_inr' => '₹'.PlanPrice::formatIndian((int) ($boq->budget_minor ?? 0)),
                    'rooms_or_groups' => $groups,
                    'included_items' => $items->map(fn (object $i): string => "{$i->name} (qty {$i->quantity})")->all(),
                ];
            }
        }

        if ($canLeads && preg_match('#\A/leads/([A-Za-z0-9-]+)#', $path, $m) === 1) {
            $lead = FriendlyUrl::where(
                DB::table('leads')
                    ->where('tenant_id', $tenantId)
                    ->when(! $canViewAllLeads, fn ($q) => $q->where('assignee_id', $currentMemberId)),
                $m[1]
            )->first([
                'name', 'source',
            ]);
            if ($lead !== null) {
                return [
                    'type' => 'lead',
                    'lead_name' => $privacy->name((string) $lead->name),
                    'source' => (string) $lead->source,
                ];
            }
        }

        return null;
    }

    /** The studio's quotations this member may read: a BOQ Maker only those of the leads given to them. */
    private function quotations(int $tenantId): Builder
    {
        return $this->boqScope->limit(DB::table('boq_quotations')->where('boq_quotations.tenant_id', $tenantId), 'boq_quotations.lead_id');
    }

    /**
     * @return array{scope_label: string, role_label: string, context: array<string, mixed>}
     */
    private function buildPlatformContext(Request $request): array
    {
        $staff = $request->user();
        abort_unless($staff instanceof PlatformUser && $staff->status === 'active', 403);

        $role = (string) $staff->role;
        $snapshot = [
            'panel' => 'saas_super_admin',
            'signed_in_role' => $role,
        ];

        $canOps = in_array($role, ['owner', 'operations'], true);
        $canFinance = in_array($role, ['owner', 'finance'], true);
        $canSupport = in_array($role, ['owner', 'support'], true);

        if ($canOps || $canFinance || $canSupport) {
            $statsQuery = DB::query();
            if ($canOps) {
                $statsQuery
                    ->selectSub(DB::table('tenants')->where('status', 'active')->selectRaw('COUNT(*)'), 'active_studios')
                    ->selectSub(DB::table('tenants')->where('status', '!=', 'active')->selectRaw('COUNT(*)'), 'suspended_studios')
                    ->selectSub(DB::table('tenant_subscriptions')->whereIn('status', ['active', 'trial'])->selectRaw('COUNT(*)'), 'active_subscriptions');
            }
            if ($canFinance) {
                $statsQuery
                    ->selectSub(DB::table('saas_invoices')->whereNull('cancelled_at')->where('currency', 'INR')->selectRaw('COALESCE(SUM(amount_minor), 0)'), 'paid_minor')
                    ->selectSub(DB::table('saas_invoices')->whereNull('cancelled_at')->selectRaw('COUNT(*)'), 'paid_invoices_count');
            }
            if ($canSupport) {
                $statsQuery
                    ->selectSub(DB::table('support_tickets')->where('state', 'open')->selectRaw('COUNT(*)'), 'open_tickets')
                    ->selectSub(DB::table('support_tickets')->where('state', 'closed')->selectRaw('COUNT(*)'), 'closed_tickets');
            }
            $stats = $statsQuery->first();

            if ($canOps) {
                $snapshot['companies'] = [
                    'active_studios' => (int) ($stats->active_studios ?? 0),
                    'suspended_studios' => (int) ($stats->suspended_studios ?? 0),
                    'active_subscriptions' => (int) ($stats->active_subscriptions ?? 0),
                ];
            }
            if ($canFinance) {
                $paidMinor = (int) ($stats->paid_minor ?? 0);
                $snapshot['finance'] = [
                    'paid_invoices_count' => (int) ($stats->paid_invoices_count ?? 0),
                    'total_collected_inr' => '₹'.PlanPrice::formatIndian($paidMinor),
                ];
            }
            if ($canSupport) {
                $snapshot['support_desk'] = [
                    'open_tickets' => (int) ($stats->open_tickets ?? 0),
                    'closed_tickets' => (int) ($stats->closed_tickets ?? 0),
                ];
            }
        }

        return [
            'scope_label' => 'SaaS Super Admin Control Plane',
            'role_label' => ucfirst($role),
            'context' => $snapshot,
        ];
    }

    private function cleanPath(?string $raw): string
    {
        if (! is_string($raw) || $raw === '') {
            return '/';
        }
        $parsed = parse_url($raw, PHP_URL_PATH);
        if (! is_string($parsed) || ! str_starts_with($parsed, '/')) {
            return '/';
        }

        return substr($parsed, 0, 160);
    }
}
