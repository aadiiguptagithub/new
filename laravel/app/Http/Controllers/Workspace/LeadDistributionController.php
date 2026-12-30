<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\LeadDistributor;
use App\Domain\Crm\LeadHandlers;
use App\Domain\Crm\LeadRoutingContext;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class LeadDistributionController extends Controller
{
    public function __construct(
        private LeadDistributor $distributor,
        private TenantContext $context,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize(Permission::EditLeads->value);

        $tenantId = $this->context->id();
        $canManage = Gate::allows(Permission::ManageTeam->value) || Gate::allows(Permission::ManageCompany->value);
        $activeMembership = $request->attributes->get('membership');
        $currentMemberId = isset($activeMembership->membership_id) ? (int) $activeMembership->membership_id : null;

        $dashboard = $this->distributor->dashboardData($tenantId, $canManage ? null : $currentMemberId);
        $discovery = $canManage
            ? $this->distributor->discoverCustomFieldsAndSuggestions($tenantId)
            : ['custom_fields' => [], 'suggestions' => []];

        // Only co-workers who can open a lead may receive one from a rule.
        $members = LeadHandlers::constrain(DB::table('memberships as member'))
            ->join('users as user', 'user.id', '=', 'member.user_id')
            ->leftJoin('workspace_roles as wr', function ($join): void {
                $join->on('wr.id', '=', 'member.custom_role_id')
                    ->on('wr.tenant_id', '=', 'member.tenant_id');
            })
            ->where('member.tenant_id', $tenantId)
            ->where('member.status', 'active')
            ->where('user.status', 'active')
            ->orderBy('user.name')
            ->limit(150)
            ->select([
                'member.id',
                'member.public_id',
                'member.role',
                'wr.name as custom_role_name',
                'user.name',
                'user.email',
            ])
            ->get()
            ->map(static function (object $m): object {
                $m->role_label = ! empty($m->custom_role_name) ? (string) $m->custom_role_name : (string) ($m->role ?? 'member');

                return $m;
            });

        $distributedIds = array_flip($this->distributor->distributedMemberIds($tenantId));
        $manualOnlyMembers = $members->filter(static fn (object $m): bool => ! isset($distributedIds[(int) $m->id]))->values();

        $activeTab = (string) $request->query('tab', $canManage ? 'rules' : 'completions');
        $allowedTabs = $canManage ? ['rules', 'queue', 'logs', 'completions'] : ['completions'];
        if (! in_array($activeTab, $allowedTabs, true)) {
            $activeTab = $canManage ? 'rules' : 'completions';
        }

        // Prepare rule JSON map for instant Edit modal hydration (CSP-safe via data attribute)
        $rulesJson = $canManage ? $dashboard['rules']->mapWithKeys(static function (object $rule): array {
            return [(string) $rule->public_id => [
                'public_id' => (string) $rule->public_id,
                'name' => (string) $rule->name,
                'description' => (string) ($rule->description ?? ''),
                'is_active' => (bool) $rule->is_active,
                'is_fallback' => (bool) $rule->is_fallback,
                'priority' => (int) $rule->priority,
                'match_mode' => (string) $rule->match_mode,
                'method' => (string) $rule->method,
                'fifo_max_active' => (int) $rule->fifo_max_active,
                'sla_minutes' => $rule->sla_minutes !== null ? (int) $rule->sla_minutes : null,
                'send_email_notification' => (bool) $rule->send_email_notification,
                'conditions' => $rule->conditions->map(static fn (object $c): array => [
                    'field_key' => (string) $c->field_key,
                    'custom_key' => (string) ($c->custom_key ?? ''),
                    'operator' => (string) $c->operator,
                    'value' => (string) ($c->value ?? ''),
                ])->values()->all(),
                'targets' => $rule->targets->map(static fn (object $t): array => [
                    'member' => (string) $t->member_public_id,
                    'weight' => (int) $t->weight,
                    'is_active' => (bool) $t->is_active,
                    'daily_cap' => $t->daily_cap !== null ? (int) $t->daily_cap : null,
                    'monthly_cap' => $t->monthly_cap !== null ? (int) $t->monthly_cap : null,
                ])->values()->all(),
                'update_url' => route('workspace.distribution.rules.update', $rule->public_id),
            ]];
        })->all() : [];

        return view('workspace.leads.distribution', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'canManage' => $canManage,
            'activeTab' => $activeTab,
            'kpis' => $dashboard['kpis'],
            'rules' => $dashboard['rules'],
            'fifoQueue' => $dashboard['fifoQueue'],
            'logs' => $dashboard['logs'],
            'completions' => $dashboard['completions'],
            'members' => $members,
            'manualOnlyMembers' => $manualOnlyMembers,
            'fieldGroups' => LeadRoutingContext::FIELD_GROUPS,
            'customFields' => $discovery['custom_fields'],
            'suggestions' => $discovery['suggestions'],
            'operators' => LeadRoutingContext::OPERATORS,
            'methods' => LeadDistributor::METHODS,
            'methodShortLabels' => LeadDistributor::METHOD_SHORT_LABELS,
            'rulesJson' => $rulesJson,
            'storeUrl' => route('workspace.distribution.rules.store'),
            'simulateUrl' => route('workspace.distribution.simulate'),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $data = $this->validateRulePayload($request);
        $rule = $this->distributor->saveRule($this->context->id(), null, $data, (int) $request->user()->id);

        if ($request->expectsJson()) {
            return response()->json(['data' => ['id' => $rule->public_id, 'name' => $rule->name]], 201);
        }

        return redirect()->route('workspace.distribution.index')->with('status', 'Auto-assign rule "'.$rule->name.'" created.');
    }

    public function update(Request $request, string $rule): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $data = $this->validateRulePayload($request);
        $saved = $this->distributor->saveRule($this->context->id(), $rule, $data, (int) $request->user()->id);

        if ($request->expectsJson()) {
            return response()->json(['data' => ['id' => $saved->public_id, 'name' => $saved->name]]);
        }

        return redirect()->route('workspace.distribution.index')->with('status', 'Auto-assign rule "'.$saved->name.'" updated.');
    }

    public function toggle(Request $request, string $rule): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $updated = $this->distributor->toggleRule($this->context->id(), $rule);
        $label = $updated->is_active ? 'activated' : 'paused';

        if ($request->expectsJson()) {
            return response()->json(['data' => ['id' => $updated->public_id, 'is_active' => (bool) $updated->is_active]]);
        }

        return redirect()->route('workspace.distribution.index')->with('status', 'Rule "'.$updated->name.'" '.$label.'.');
    }

    public function duplicate(Request $request, string $rule): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $copy = $this->distributor->duplicateRule($this->context->id(), $rule, (int) $request->user()->id);

        if ($request->expectsJson()) {
            return response()->json(['data' => ['id' => $copy->public_id, 'name' => $copy->name]], 201);
        }

        return redirect()->route('workspace.distribution.index')->with('status', 'Rule duplicated as "'.$copy->name.'" (paused — review & activate when ready).');
    }

    public function destroy(Request $request, string $rule): JsonResponse|RedirectResponse
    {
        $this->authorizeManage();
        $this->distributor->deleteRule($this->context->id(), $rule);

        if ($request->expectsJson()) {
            return response()->json(['deleted' => true]);
        }

        return redirect()->route('workspace.distribution.index')->with('status', 'Auto-assign rule deleted.');
    }

    public function simulate(Request $request): JsonResponse
    {
        $this->authorizeManage();
        $sample = $request->validate([
            'source' => ['nullable', 'string', 'max:40'],
            'source_platform' => ['nullable', 'string', 'max:40'],
            'form_name' => ['nullable', 'string', 'max:160'],
            'form_id' => ['nullable', 'string', 'max:120'],
            'ad_name' => ['nullable', 'string', 'max:160'],
            'adset_name' => ['nullable', 'string', 'max:160'],
            'campaign_name' => ['nullable', 'string', 'max:160'],
            'campaign_id' => ['nullable', 'string', 'max:120'],
            'page_name' => ['nullable', 'string', 'max:160'],
            'site_domain' => ['nullable', 'string', 'max:160'],
            'page_url' => ['nullable', 'string', 'max:1500'],
            'city' => ['nullable', 'string', 'max:120'],
            'utm_source' => ['nullable', 'string', 'max:120'],
            'utm_medium' => ['nullable', 'string', 'max:120'],
            'utm_campaign' => ['nullable', 'string', 'max:160'],
            'keyword' => ['nullable', 'string', 'max:160'],
            'custom_field_key' => ['nullable', 'string', 'max:120'],
            'custom_field_value' => ['nullable', 'string', 'max:250'],
        ]);

        return response()->json($this->distributor->simulate($this->context->id(), $sample));
    }

    private function authorizeManage(): void
    {
        if (! Gate::allows(Permission::ManageTeam->value) && ! Gate::allows(Permission::ManageCompany->value)) {
            abort(403, 'Only workspace administrators can manage auto-distribution rules.');
        }
    }

    /** @return array<string, mixed> */
    private function validateRulePayload(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'is_fallback' => ['nullable', 'boolean'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'match_mode' => ['nullable', 'in:all,any'],
            'method' => ['required', 'in:least_busy,round_robin,percentage,fifo'],
            'fifo_max_active' => ['nullable', 'integer', 'min:1', 'max:50'],
            'sla_minutes' => ['nullable', 'integer', 'min:1', 'max:43200'],
            'send_email_notification' => ['nullable', 'boolean'],
            'conditions' => ['nullable', 'array', 'max:25'],
            'conditions.*.field_key' => ['nullable', 'string', 'max:120'],
            'conditions.*.custom_key' => ['nullable', 'string', 'max:120'],
            'conditions.*.operator' => ['nullable', 'string', 'max:24'],
            'conditions.*.value' => ['nullable', 'string', 'max:2000'],
            'targets' => ['required', 'array', 'min:1', 'max:100'],
            'targets.*.member' => ['required', 'ulid'],
            'targets.*.weight' => ['nullable', 'integer', 'min:0', 'max:100'],
            'targets.*.is_active' => ['nullable', 'boolean'],
            'targets.*.daily_cap' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'targets.*.monthly_cap' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ]);
    }
}
