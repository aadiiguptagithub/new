<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Ai\AiCompanyControl;
use App\Domain\Ai\AiKnowledge;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\Models\Subscription;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\SubscriptionStatus;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Platform\Actions\QueueCompanyDocument;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Tenancy\Actions\ManageCompanies;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Requests\Platform\CompanyMutationRequest;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use App\Support\SpreadsheetText;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompanyController
{
    public function index(Request $request, CompanyDocumentScanner $scanner): View|JsonResponse
    {
        Gate::authorize('viewAny', Tenant::class);
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:80'], 'status' => ['nullable', 'in:trial,active,suspended'], 'page' => ['nullable', 'integer', 'between:1,10000'], 'per_page' => PerPage::VALIDATION_RULE]);
        $directory = DB::table('tenants as t')->leftJoin('tenant_subscriptions as s', 's.tenant_id', '=', 't.id')->leftJoin('plan_versions as v', 'v.id', '=', 's.plan_version_id');
        $now = now();
        $perPage = $request->expectsJson()
            ? (is_numeric($filters['per_page'] ?? null) ? (int) $filters['per_page'] : 20)
            : PerPage::resolve(20, $request);
        $companies = $this->filterDirectory(clone $directory, $filters)
            ->orderBy('t.name')->orderBy('t.id')->paginate($perPage, $request->expectsJson()
                ? ['t.public_id', 't.name', 't.slug', 't.status', 't.city', 't.created_at']
                : ['t.public_id', 't.url_reference', 't.name', 't.slug', 't.status', 't.contact_name', 't.contact_email', 'v.name as plan_name', 's.status as subscription_status', 's.ends_at'])->appends($filters);
        if ($request->expectsJson()) {
            return response()->json($companies);
        }
        $metrics = $directory->selectRaw("count(*) as total, count(case when t.status = 'active' then 1 end) as enabled, count(case when t.status = 'active' and s.status = 'trial' and s.ends_at > ? then 1 end) as trials, count(case when t.status = 'suspended' then 1 end) as suspended", [$now])->firstOrFail();
        $canAssignPlan = Gate::allows('manage', Subscription::class);
        $plans = $canAssignPlan ? DB::table('plans as p')->join('plan_versions as v', 'v.id', '=', 'p.published_version_id')->where('p.status', 'published')
            ->where('p.code', 'not like', Plan::OWN_PREFIX.'%')->where('v.seat_limit', '>', 0)->orderBy('v.name')->limit(100)->get(['p.public_id', 'v.name', 'v.monthly_amount_minor', 'v.annual_amount_minor']) : collect();

        return view('platform.companies.index', ['panel' => Panel::Platform, 'account' => $request->user(), 'companies' => $companies, 'filters' => $filters,
            'metrics' => $metrics, 'plans' => $plans, 'canAssignPlan' => $canAssignPlan, 'scannerReady' => $canAssignPlan && $scanner->available(), 'documentTypes' => QueueCompanyDocument::ONBOARDING_TYPES]);
    }

    public function export(Request $request, RecordPlatformAudit $audit): StreamedResponse
    {
        Gate::authorize('manage', Tenant::class);
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:80'], 'status' => ['nullable', 'in:trial,active,suspended']]);
        $directory = DB::table('tenants as t')->leftJoin('tenant_subscriptions as s', 's.tenant_id', '=', 't.id')->leftJoin('plan_versions as v', 'v.id', '=', 's.plan_version_id');
        $rows = $this->filterDirectory($directory, $filters)->orderBy('t.name')->orderBy('t.id')->limit(5001)
            ->get(['t.public_id', 't.name', 't.slug', 't.status', 'v.name as plan', 's.status as subscription_status', 's.ends_at']);
        if ($rows->count() > 5000) {
            throw ValidationException::withMessages(['search' => 'Filter the directory to export up to 5,000 companies.']);
        }
        $actor = $request->user();
        $audit->handle($actor->id, 'company.directory.exported', $actor->public_id, changes: ['rows' => $rows->count()]);

        return response()->streamDownload(function () use ($rows): void {
            $stream = fopen('php://output', 'wb');
            if ($stream === false) {
                throw new \RuntimeException('Cannot open the directory export stream.');
            }
            try {
                fputcsv($stream, ['Company ID', 'Company', 'Workspace', 'Account status', 'Plan', 'Subscription status', 'Period end'], escape: '');
                foreach ($rows as $row) {
                    fputcsv($stream, [$row->public_id, SpreadsheetText::safe($row->name), $row->slug, $row->status,
                        SpreadsheetText::safe($row->plan ?? ''), $row->subscription_status, $row->ends_at], escape: '');
                }
            } finally {
                fclose($stream);
            }
        }, 'companies.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filterDirectory(Builder $query, array $filters): Builder
    {
        $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) ($filters['search'] ?? ''))).'%';
        $now = now();

        return $query->when(($filters['status'] ?? null) === 'trial', fn ($query) => $query->where('t.status', 'active')->where('s.status', 'trial')->where('s.ends_at', '>', $now),
            fn ($query) => $query->when($filters['status'] ?? null, fn ($query, $status) => $query->where('t.status', $status)))
            ->when(trim((string) ($filters['search'] ?? '')) !== '', fn ($query) => $query->where(fn ($query) => $query->where('t.name', 'like', $term)->orWhere('t.slug', 'like', $term)->orWhere('t.contact_name', 'like', $term)->orWhere('t.contact_email', 'like', $term)));
    }

    public function show(Request $request, string $company, CompanyDocumentScanner $scanner): View|JsonResponse
    {
        Gate::authorize('viewAny', Tenant::class);
        $filters = $request->validate([
            'tab' => ['nullable', 'in:overview,access,documents,subscription,billing,support'],
            'edit' => ['nullable', 'boolean'],
            'members' => ['nullable', 'integer', 'between:1,10000'],
            'events' => ['nullable', 'integer', 'between:1,10000'],
            'documents' => ['nullable', 'integer', 'between:1,10000'],
            'members_per_page' => PerPage::VALIDATION_RULE,
            'events_per_page' => PerPage::VALIDATION_RULE,
            'documents_per_page' => PerPage::VALIDATION_RULE,
        ]);
        $tab = $filters['tab'] ?? 'overview';
        $canAccessFiles = Gate::allows('manageAccess', Tenant::class);
        abort_if($tab === 'documents' && ! $canAccessFiles, 403);
        $row = FriendlyUrl::where(DB::table('tenants'), $company)->firstOrFail([
            'id', 'public_id', 'url_reference', 'name', 'slug', 'status', 'city', 'contact_email', 'contact_name', 'phone', 'revision', 'created_at',
            'business_type', 'business_address', 'gstin', 'registration_reference', 'onboarding_notes',
        ]);
        $profile = collect($row)->only(['public_id', 'url_reference', 'name', 'slug', 'status', 'city', 'contact_email', 'contact_name', 'phone', 'revision', 'created_at',
            'business_type', 'business_address', 'gstin', 'registration_reference', 'onboarding_notes'])->all();
        $revealState = $request->session()->get('reveal_company_access');
        $revealValid = is_array($revealState)
            && ($revealState['company'] ?? null) === $row->public_id
            && (int) ($revealState['expires_at'] ?? 0) >= now()->timestamp;
        $freshCutoff = now()->subMinutes(5)->timestamp;
        $revealed = $tab === 'access'
            && $canAccessFiles
            && $request->boolean('reveal')
            && $revealValid
            && (int) $request->session()->get('password_confirmed_at') >= $freshCutoff;
        $memberColumns = $revealed
            ? ['m.public_id', 'm.role', 'm.status', 'u.name', 'u.email']
            : ['m.public_id', 'm.role', 'm.status', 'u.name'];
        $needMembersAndEvents = $request->expectsJson() || in_array($tab, ['overview', 'access'], true);
        $members = $needMembersAndEvents
            ? DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.tenant_id', $row->id)
                ->orderBy('m.id')->paginate(PerPage::resolve(20, $request, 'members_per_page'), $memberColumns, 'members')->withQueryString()
            : null;
        $canViewSensitiveAudit = Gate::allows('manage', PlatformUser::class);
        $events = $needMembersAndEvents
            ? DB::table('platform_audit_events')
                ->where('tenant_id', $row->id)
                ->when(! $canViewSensitiveAudit, fn ($q) => $q->where('action', 'not like', 'billing.%'))
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(
                    PerPage::resolve(20, $request, 'events_per_page'),
                    $canViewSensitiveAudit
                        ? ['public_id', 'action', 'subject', 'changes', 'created_at']
                        : ['public_id', 'action', 'subject', 'created_at'],
                    'events'
                )
                ->withQueryString()
            : null;

        $subscription = DB::table('tenant_subscriptions as s')->join('plan_versions as v', 'v.id', '=', 's.plan_version_id')->join('plans as p', 'p.id', '=', 's.plan_id')->where('s.tenant_id', $row->id)
            ->first(['s.public_id', 's.revision', 's.plan_version_id', 's.cycle', 's.status', 's.ends_at', 's.grace_ends_at', 'v.name', 'v.version', 'v.seat_limit', 'v.project_limit', 'v.boq_limit', 'v.quotation_limit', 'v.widget_limit', 'v.personal_whatsapp', 'v.whatsapp_business_api', 'v.whatsapp_qr_limit', 'v.whatsapp_api_limit', 'v.storage_limit_bytes', 'p.public_id as plan', 'p.code as plan_code']);
        if ($subscription !== null) {
            $subscription->effective_status = SubscriptionStatus::from($subscription->status)->effective($subscription->ends_at, $subscription->grace_ends_at)->value;
        }
        $documents = $tab === 'documents' ? DB::table('company_documents')->where('tenant_id', $row->id)->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(PerPage::resolve(20, $request, 'documents_per_page'), ['public_id', 'label', 'extension', 'size_bytes', 'state', 'scanned_at', 'created_at'], 'documents')->appends(['tab' => 'documents']) : null;
        $support = $tab === 'support' && Gate::allows('support.manage')
            ? DB::table('support_tickets')->where('tenant_id', $row->id)->latest('updated_at')->latest('id')->limit(20)->get(['public_id', 'url_reference', 'subject', 'state', 'updated_at'])
            : collect();
        $billingSummary = null;
        $recentInvoices = collect();
        if ($tab === 'billing' && Gate::allows('finance.manage')) {
            $refundByInvoice = DB::table('saas_refunds')
                ->where('tenant_id', $row->id)
                ->where('state', 'approved')
                ->selectRaw('invoice_id, SUM(amount_minor) as refunded_minor')
                ->groupBy('invoice_id');
            $billingSummary = DB::table('saas_invoices as inv')
                ->leftJoinSub($refundByInvoice, 'rf', fn ($j) => $j->on('rf.invoice_id', '=', 'inv.id'))
                ->where('inv.tenant_id', $row->id)
                ->whereNull('inv.cancelled_at')
                ->selectRaw("COUNT(*) as invoices, COALESCE(SUM(CASE WHEN inv.currency = 'INR' THEN inv.amount_minor ELSE 0 END), 0) as received_minor, COALESCE(SUM(CASE WHEN inv.currency = 'INR' THEN COALESCE(rf.refunded_minor, 0) ELSE 0 END), 0) as refunded_minor")
                ->first();
            $recentInvoices = DB::table('saas_invoices')
                ->where('tenant_id', $row->id)
                ->orderByDesc('issued_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get(['id', 'number', 'plan_name', 'channel', 'amount_minor', 'currency', 'issued_at', 'cancelled_at']);
        }

        if ($request->expectsJson()) {
            return response()->json(['company' => $profile, 'memberships' => $members, 'history' => $events, 'subscription' => $subscription, 'documents' => $documents]);
        }
        $ownerActive = $tab === 'overview' && $canAccessFiles && DB::table('memberships')->where('tenant_id', $row->id)->where('role', 'owner')->where('status', 'active')->exists();
        $canInviteOwner = $tab === 'overview' && $canAccessFiles && $row->status === 'active' && $row->contact_email && $row->contact_name && ! $ownerActive;
        $ownerInvited = $canInviteOwner && DB::table('account_invitations')->where('tenant_id', $row->id)->where('role', 'owner')->where('expires_at', '>', now())->whereNull('accepted_at')->whereNull('revoked_at')->exists();
        $onboarding = $tab === 'overview' && $canAccessFiles ? DB::table('company_documents')->where('tenant_id', $row->id)->whereNotNull('onboarding_type')->pluck('state', 'onboarding_type') : collect();
        $usage = $tab === 'overview' && $subscription !== null ? DB::table('entitlement_usage')->where('tenant_id', $row->id)->pluck('used', 'resource') : collect();

        return view('platform.companies.show', [
            'panel' => Panel::Platform, 'account' => $request->user(), 'company' => $profile, 'members' => $members, 'events' => $events,
            'tab' => $tab, 'subscription' => $subscription, 'planVersion' => $tab === 'subscription' && $subscription !== null ? PlanVersion::query()->find($subscription->plan_version_id) : null, 'documents' => $documents, 'support' => $support,
            'ai' => $tab === 'subscription' ? app(AiCompanyControl::class)->usage((int) $row->id) + ['enabled' => app(AiCompanyControl::class)->enabled((int) $row->id), 'records' => AiKnowledge::count((int) $row->id)] : null,
            'billingSummary' => $billingSummary, 'recentInvoices' => $recentInvoices,
            'scannerReady' => $scanner->available(), 'canAccessFiles' => $canAccessFiles, 'canInviteOwner' => $canInviteOwner,
            'onboarding' => $onboarding, 'documentTypes' => QueueCompanyDocument::ONBOARDING_TYPES, 'usage' => $usage,
            'ownerActive' => $ownerActive, 'ownerInvited' => $ownerInvited, 'revealedAccess' => $revealed,
            'workspacePin' => $revealed ? app(WorkspaceDeviceToken::class)->ensureTenantToken((int) $row->id)['token'] : null,
            'openEditor' => (bool) ($filters['edit'] ?? false) && Gate::allows('manage', Tenant::class),
        ]);
    }

    public function revealAccess(Request $request, string $company, RecordPlatformAudit $audit): RedirectResponse
    {
        Gate::authorize('manageAccess', Tenant::class);
        $row = FriendlyUrl::where(DB::table('tenants'), $company)->firstOrFail();
        $actor = $request->user();
        $audit->handle($actor->id, 'company.access.revealed', $row->public_id, tenant: $row->id, changes: ['shown' => ['login_ids', 'workspace_pin']]);
        $request->session()->put('reveal_company_access', [
            'company' => $row->public_id,
            'expires_at' => now()->addMinutes(5)->timestamp,
        ]);

        return redirect()->route('platform.companies.show', ['company' => $company, 'tab' => 'access', 'reveal' => 1]);
    }

    public function rotatePin(Request $request, string $company, ManageCompanies $companies): RedirectResponse
    {
        $data = $request->validate(['sign_out_members' => ['nullable', 'boolean']]);
        $sent = $companies->rotatePin($request->user(), $this->canonicalCompany($company), (bool) ($data['sign_out_members'] ?? false));

        return $this->toAccessTab($company, $sent === 0
            ? 'Workspace PIN changed. This company has no one to email it to yet.'
            : 'Workspace PIN changed. The new PIN is being emailed to '.$sent.' '.Str::plural('person', $sent).'.');
    }

    /** AI of one company on or off. Its own AI connection and key stay saved. */
    public function switchAi(Request $request, string $company, AiCompanyControl $ai, RecordPlatformAudit $audit): RedirectResponse
    {
        Gate::authorize('manageAccess', Tenant::class);
        $on = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $tenant = FriendlyUrl::where(DB::table('tenants'), $company)->firstOrFail(['id', 'public_id']);
        DB::transaction(function () use ($request, $tenant, $ai, $audit, $on): void {
            if ($ai->enabled((int) $tenant->id) !== $on) {
                $ai->set((int) $tenant->id, $on);
                $audit->handle($request->user()->id, $on ? 'company.ai_on' : 'company.ai_off', (string) $tenant->public_id, (int) $tenant->id);
            }
        });

        return redirect()->route('platform.companies.show', ['company' => $tenant->public_id, 'tab' => 'subscription'])
            ->with('status', $on ? 'AI is on for this company again.' : 'AI is off for this company. Everything else keeps working.');
    }

    public function emailPin(Request $request, string $company, ManageCompanies $companies): RedirectResponse
    {
        $sent = $companies->emailPin($request->user(), $this->canonicalCompany($company));

        return $this->toAccessTab($company, 'The workspace PIN is being emailed to '.implode(', ', $sent).'.');
    }

    private function toAccessTab(string $company, string $message): RedirectResponse
    {
        return redirect()->route('platform.companies.show', ['company' => $company, 'tab' => 'access', 'reveal' => 1])->with('status', $message);
    }

    public function store(CompanyMutationRequest $request, ManageCompanies $companies): JsonResponse|RedirectResponse
    {
        $validated = $request->validated();
        $directPassword = is_string($validated['owner_password'] ?? null) && trim($validated['owner_password']) !== '';
        $message = $directPassword
            ? 'Company created. The workspace PIN is being emailed to the owner, who needs it with this password to sign in. You can also see it under Login & access.'
            : 'Company created. The owner invitation was queued. It includes the workspace PIN.';

        return $this->result($request, $companies->create($request->actor(), $validated), $message);
    }

    public function update(CompanyMutationRequest $request, string $company, ManageCompanies $companies): JsonResponse|RedirectResponse
    {
        return $this->result($request, $companies->update($request->actor(), $this->canonicalCompany($company), $request->validated()), 'Company profile updated.');
    }

    public function status(CompanyMutationRequest $request, string $company, ManageCompanies $companies): JsonResponse|RedirectResponse
    {
        return $this->result($request, $companies->status($request->actor(), $this->canonicalCompany($company), $request->validated()), 'Company status updated.');
    }

    public function invite(CompanyMutationRequest $request, string $company, ManageCompanies $companies): JsonResponse|RedirectResponse
    {
        return $this->result($request, $companies->inviteOwner($request->actor(), $this->canonicalCompany($company), $request->validated()), 'A new owner invitation was queued.');
    }

    public function member(CompanyMutationRequest $request, string $company, string $member, ManageCompanies $companies): JsonResponse|RedirectResponse
    {
        $canonicalCompany = $this->canonicalCompany($company);
        $canonicalMember = FriendlyUrl::where(DB::table('memberships'), $member)->value('public_id') ?? abort(404);

        try {
            $result = $companies->updateMember($request->actor(), $canonicalCompany, (string) $canonicalMember, $request->validated());
        } catch (PlanConflict $conflict) {
            throw_if($request->expectsJson(), $conflict);

            // Saving without a change, or on a page that is out of date: say so on the company's page.
            return redirect()->route('platform.companies.show', FriendlyUrl::of('tenants', $canonicalCompany))->withErrors(['member' => $conflict->getMessage()]);
        }

        return $this->result($request, $result, 'Membership updated and sessions revoked.');
    }

    public function destroy(CompanyMutationRequest $request, string $company, ManageCompanies $companies): JsonResponse|RedirectResponse
    {
        $result = $companies->delete($request->actor(), $this->canonicalCompany($company), $request->validated());

        return $request->expectsJson()
            ? response()->json($result['body'], $result['status'])
            : redirect()->route('platform.companies.index')->with('status', 'Company permanently deleted.');
    }

    private function canonicalCompany(string $company): string
    {
        return (string) FriendlyUrl::where(DB::table('tenants'), $company)->firstOrFail(['public_id'])->public_id;
    }

    private function result(Request $request, array $result, string $message): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json($result['body'], $result['status']) : redirect()->route('platform.companies.show', FriendlyUrl::of('tenants', $result['body']['company']))->with('status', $message);
    }
}
