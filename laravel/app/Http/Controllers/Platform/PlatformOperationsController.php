<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Entitlements\Actions\RunPlanMutation;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Actions\AccountInvitations;
use App\Domain\Identity\Actions\RevokeSessions;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\PlatformOperationsRequest;
use App\Support\DisplayTime;
use App\Support\PerPage;
use App\Support\SpreadsheetText;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PlatformOperationsController extends Controller
{
    public function __construct(private RunPlanMutation $mutations, private RecordPlatformAudit $audit) {}

    public function staff(Request $request): View
    {
        Gate::authorize('manage', PlatformUser::class);
        $request->validate(['page' => ['nullable', 'integer', 'between:1,10000'], 'per_page' => PerPage::VALIDATION_RULE]);
        $staff = DB::table('platform_users')->orderBy('id')->paginate(PerPage::resolve(20, $request), ['public_id', 'name', 'email', 'status', 'role', 'security_version'])->withQueryString();
        $summary = DB::query()
            ->selectSub(DB::table('platform_users')->selectRaw('count(*)'), 'total_staff')
            ->selectSub(DB::table('platform_users')->where('status', 'active')->selectRaw('count(*)'), 'active_staff')
            ->selectSub(DB::table('account_invitations')->where('panel', Panel::Platform->value)->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->selectRaw('count(*)'), 'pending_invites')
            ->first();

        $pendingInvitations = DB::table('account_invitations')
            ->where('panel', Panel::Platform->value)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['public_id', 'name', 'email', 'role', 'expires_at', 'created_at']);

        return view('platform.operations.staff', [
            'panel' => Panel::Platform,
            'account' => $request->user(),
            'staff' => $staff,
            'pendingInvitations' => $pendingInvitations,
            'staffKpis' => [
                'total' => (int) ($summary->total_staff ?? 0),
                'active' => (int) ($summary->active_staff ?? 0),
                'pending_invites' => (int) ($summary->pending_invites ?? 0),
            ],
        ]);
    }

    public function resendInvitation(PlatformOperationsRequest $request, string $invitation, AccountInvitations $invitations): RedirectResponse
    {
        $actor = $request->actor();
        $this->mutations->handle($actor, $request->validated('request_key'), 'staff.invite-resend', ['invitation' => $invitation], function () use ($actor, $invitation, $invitations) {
            $row = DB::table('account_invitations')
                ->where('panel', Panel::Platform->value)
                ->where('public_id', $invitation)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->firstOrFail();

            if (PlatformUser::where('normalized_email', $row->email)->exists()) {
                throw new PlanConflict('This staff member already has an active platform account.');
            }
            $invitations->issue($actor, Panel::Platform, (string) $row->role, null, (string) $row->name, (string) $row->email);

            return ['body' => [], 'status' => 200];
        }, PlatformUser::class);

        return redirect()->route('platform.staff.index')->with('status', 'Staff invitation resent with a fresh 24-hour link.');
    }

    public function revokeInvitation(PlatformOperationsRequest $request, string $invitation): RedirectResponse
    {
        $actor = $request->actor();
        $this->mutations->handle($actor, $request->validated('request_key'), 'staff.invite-revoke', ['invitation' => $invitation], function () use ($actor, $invitation) {
            $row = DB::table('account_invitations')
                ->where('panel', Panel::Platform->value)
                ->where('public_id', $invitation)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->firstOrFail();

            DB::table('account_invitations')->where('id', $row->id)->update(['revoked_at' => now()]);
            $this->audit->handle($actor->id, 'invitation.revoked', $invitation, null, ['panel' => Panel::Platform->value, 'role' => $row->role]);

            return ['body' => [], 'status' => 200];
        }, PlatformUser::class);

        return redirect()->route('platform.staff.index')->with('status', 'Staff invitation revoked.');
    }

    public function invite(PlatformOperationsRequest $request, AccountInvitations $invitations): RedirectResponse
    {
        $data = $request->safe()->only(['name', 'email', 'role']);
        $data['email'] = Str::lower($data['email']);
        $actor = $request->actor();
        $this->mutations->handle($actor, $request->validated('request_key'), 'staff.invite', $data, function () use ($data, $actor, $invitations) {
            if (PlatformUser::where('normalized_email', $data['email'])->exists()) {
                throw new PlanConflict('An account already uses this email. Use team access controls.');
            }
            $invitations->issue($actor, Panel::Platform, $data['role'], null, $data['name'], $data['email']);

            return ['body' => [], 'status' => 201];
        }, PlatformUser::class);

        return redirect()->route('platform.staff.index')->with('status', 'Staff invitation queued.');
    }

    public function updateStaff(PlatformOperationsRequest $request, string $staff, RevokeSessions $sessions): RedirectResponse
    {
        $data = $request->safe()->only(['status', 'role', 'version']);
        $actor = $request->actor();
        $this->mutations->handle($actor, $request->validated('request_key'), 'staff.update', $data + ['staff' => $staff], function () use ($data, $actor, $staff, $sessions) {
            $account = PlatformUser::where('public_id', $staff)->lockForUpdate()->firstOrFail();
            abort_if($account->role === 'owner' || $account->id === $actor->id, 403);
            if ($account->security_version !== (int) $data['version']) {
                throw new PlanConflict('This account changed. Refresh before updating it.');
            }
            $from = ['role' => $account->role, 'status' => $account->status];
            $to = ['role' => $data['role'], 'status' => $data['status']];
            $account->forceFill($to)->save();
            $sessions->handle($account);
            $this->audit->handle($actor->id, 'staff.updated', $staff, changes: ['from' => $from, 'to' => $to]);

            return ['body' => [], 'status' => 200];
        }, PlatformUser::class);

        return redirect()->route('platform.staff.index')->with('status', 'Staff access updated and sessions revoked.');
    }

    public function announcements(Request $request): View
    {
        Gate::authorize('manage', PlatformUser::class);
        $request->validate(['page' => ['nullable', 'integer', 'between:1,10000'], 'per_page' => PerPage::VALIDATION_RULE]);
        $announcements = DB::table('platform_announcements as a')
            ->leftJoin('tenants as t', 't.id', '=', 'a.tenant_id')
            ->leftJoin('plans as pl', 'pl.id', '=', 'a.target_plan_id')
            ->leftJoin('plan_versions as pv', function ($join) {
                $join->on('pv.plan_id', '=', 'pl.id')->on('pv.id', '=', 'pl.published_version_id');
            })
            ->orderByDesc('a.id')
            ->paginate(PerPage::resolve(20, $request), [
                'a.public_id',
                'a.title',
                'a.message',
                'a.starts_at',
                'a.ends_at',
                'a.published_at',
                'a.withdrawn_at',
                'a.target_subscription_status',
                't.public_id as company_public_id',
                't.name as company',
                'pl.public_id as plan_public_id',
                'pl.code as plan_code',
                'pv.name as plan_name',
            ])->withQueryString();
        $companies = DB::table('tenants')->where('status', 'active')->orderBy('name')->limit(100)->get(['public_id', 'name']);
        $plans = DB::table('plans as pl')
            ->leftJoin('plan_versions as pv', 'pv.id', '=', 'pl.published_version_id')
            ->where('pl.status', 'published')
            ->orderBy('pl.code')
            ->limit(100)
            ->get(['pl.public_id', 'pl.code', 'pv.name']);
        $now = now();
        $summary = DB::query()
            ->selectSub(DB::table('platform_announcements')->selectRaw('count(*)'), 'total')
            ->selectSub(DB::table('platform_announcements')->whereNotNull('published_at')->whereNull('withdrawn_at')->where('starts_at', '<=', $now)->where('ends_at', '>', $now)->selectRaw('count(*)'), 'live')
            ->selectSub(DB::table('platform_announcements')->whereNull('published_at')->whereNull('withdrawn_at')->selectRaw('count(*)'), 'drafts')
            ->selectSub(DB::table('platform_announcements')->whereNotNull('published_at')->whereNull('withdrawn_at')->where('starts_at', '>', $now)->selectRaw('count(*)'), 'scheduled')
            ->first();

        return view('platform.operations.announcements', [
            'panel' => Panel::Platform,
            'account' => $request->user(),
            'announcements' => $announcements,
            'companies' => $companies,
            'plans' => $plans,
            'announcementKpis' => [
                'total' => (int) ($summary->total ?? 0),
                'live' => (int) ($summary->live ?? 0),
                'drafts' => (int) ($summary->drafts ?? 0),
                'scheduled' => (int) ($summary->scheduled ?? 0),
            ],
        ]);
    }

    public function createAnnouncement(PlatformOperationsRequest $request): RedirectResponse
    {
        $data = $request->safe()->only(['tenant', 'plan', 'subscription_status', 'title', 'message', 'starts_on', 'ends_on']);
        $actor = $request->actor();
        $this->mutations->handle($actor, $request->validated('request_key'), 'announcement.create', $data, function () use ($actor, $data) {
            $tenant = $this->announcementCompany($data['tenant'] ?? null);
            $plan = $this->announcementPlan($data['plan'] ?? null);
            $subStatus = ! empty($data['subscription_status']) ? (string) $data['subscription_status'] : null;
            $id = (string) Str::ulid();
            DB::table('platform_announcements')->insert([
                'public_id' => $id,
                'tenant_id' => $tenant?->id,
                'target_plan_id' => $plan?->id,
                'target_subscription_status' => $subStatus,
                'created_by' => $actor->id,
                'title' => $data['title'],
                'message' => $data['message'],
                'starts_at' => $data['starts_on'].' 00:00:00',
                'ends_at' => $data['ends_on'].' 00:00:00',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->handle($actor->id, 'announcement.created', $id, $tenant?->id, [
                'audience' => $tenant === null ? 'all-companies' : 'single-company',
                'plan' => $plan?->code,
                'subscription_status' => $subStatus,
            ]);

            return ['body' => [], 'status' => 201];
        }, PlatformUser::class);

        return redirect()->route('platform.announcements.index')->with('status', 'Announcement draft created.');
    }

    public function updateAnnouncement(PlatformOperationsRequest $request, string $announcement): RedirectResponse
    {
        $data = $request->safe()->only(['tenant', 'plan', 'subscription_status', 'title', 'message', 'starts_on', 'ends_on']);
        $actor = $request->actor();
        $this->mutations->handle($actor, $request->validated('request_key'), 'announcement.update', $data + ['announcement' => $announcement], function () use ($actor, $announcement, $data) {
            $row = DB::table('platform_announcements')->where('public_id', $announcement)->lockForUpdate()->firstOrFail();
            if ($row->published_at !== null || $row->withdrawn_at !== null) {
                throw new PlanConflict('Only unpublished announcement drafts can be edited.');
            }
            // The company this draft was already for stays selectable even when it is no longer active.
            $tenant = $this->announcementCompany($data['tenant'] ?? null, $row->tenant_id === null ? null : (int) $row->tenant_id);
            $plan = $this->announcementPlan($data['plan'] ?? null);
            $subStatus = ! empty($data['subscription_status']) ? (string) $data['subscription_status'] : null;

            DB::table('platform_announcements')->where('id', $row->id)->update([
                'tenant_id' => $tenant?->id,
                'target_plan_id' => $plan?->id,
                'target_subscription_status' => $subStatus,
                'title' => $data['title'],
                'message' => $data['message'],
                'starts_at' => $data['starts_on'].' 00:00:00',
                'ends_at' => $data['ends_on'].' 00:00:00',
                'updated_at' => now(),
            ]);
            $this->audit->handle($actor->id, 'announcement.updated', $announcement, $tenant?->id, [
                'audience' => $tenant === null ? 'all-companies' : 'single-company',
                'plan' => $plan?->code,
                'subscription_status' => $subStatus,
            ]);

            return ['body' => [], 'status' => 200];
        }, PlatformUser::class);

        return redirect()->route('platform.announcements.index')->with('status', 'Announcement draft updated.');
    }

    public function deleteAnnouncement(PlatformOperationsRequest $request, string $announcement): RedirectResponse
    {
        $actor = $request->actor();
        $this->mutations->handle($actor, $request->validated('request_key'), 'announcement.delete', ['announcement' => $announcement], function () use ($actor, $announcement) {
            $row = DB::table('platform_announcements')->where('public_id', $announcement)->lockForUpdate()->firstOrFail();
            if ($row->published_at !== null || $row->withdrawn_at !== null) {
                throw new PlanConflict('Only unpublished announcement drafts can be deleted.');
            }
            DB::table('platform_announcements')->where('id', $row->id)->delete();
            $this->audit->handle($actor->id, 'announcement.deleted', $announcement, $row->tenant_id);

            return ['body' => [], 'status' => 200];
        }, PlatformUser::class);

        return redirect()->route('platform.announcements.index')->with('status', 'Announcement draft deleted.');
    }

    public function changeAnnouncement(PlatformOperationsRequest $request, string $announcement): RedirectResponse
    {
        $action = $request->validated('action');
        $actor = $request->actor();
        $this->mutations->handle($actor, $request->validated('request_key'), 'announcement.change', ['announcement' => $announcement, 'action' => $action], function () use ($actor, $announcement, $action) {
            $row = DB::table('platform_announcements')->where('public_id', $announcement)->lockForUpdate()->firstOrFail();
            if ($row->withdrawn_at !== null || ($action === 'publish' && ($row->published_at !== null || now()->greaterThanOrEqualTo($row->ends_at))) || ($action === 'withdraw' && $row->published_at === null)) {
                throw new PlanConflict('This announcement transition is unavailable.');
            }
            $column = $action === 'publish' ? 'published_at' : 'withdrawn_at';
            DB::table('platform_announcements')->where('id', $row->id)->update([$column => now(), 'updated_at' => now()]);
            $this->audit->handle($actor->id, 'announcement.'.$action, $announcement, $row->tenant_id);

            return ['body' => [], 'status' => 200];
        }, PlatformUser::class);

        return redirect()->route('platform.announcements.index')->with('status', 'Announcement status updated.');
    }

    public function audit(Request $request): View
    {
        Gate::authorize('manage', PlatformUser::class);
        $filters = $this->auditFilters($request);
        $events = $this->auditQuery($filters)->paginate(PerPage::resolve(25, $request))->appends($filters);
        // Resolve only this page. Deleted records retain their audit reference.
        foreach ([
            'document.' => ['company_documents', 'label'],
            'platform.work_task.' => ['platform_work_tasks', 'title'],
            'announcement.' => ['platform_announcements', 'title'],
        ] as $prefix => [$table, $column]) {
            $rows = $events->getCollection()->filter(fn ($event) => str_starts_with($event->action, $prefix));
            if ($rows->isEmpty()) {
                continue;
            }
            $subjects = DB::table($table)->whereIn('public_id', $rows->pluck('subject'))
                ->get(['public_id', 'tenant_id', $column])->keyBy('public_id');
            foreach ($rows as $event) {
                $record = $subjects->get($event->subject);
                if ($record && $record->tenant_id === $event->tenant_id) {
                    $event->subject_label = $record->{$column};
                }
            }
        }
        $summary = DB::query()
            ->selectSub(DB::table('platform_audit_events')->selectRaw('count(*)'), 'total_events')
            ->selectSub(DB::table('platform_audit_events')->where('created_at', '>=', now()->subDay())->selectRaw('count(*)'), 'last_24h')
            ->selectSub(DB::table('platform_audit_events')->where('created_at', '>=', now()->subDays(7))->selectRaw('count(*)'), 'last_7d')
            ->selectSub(DB::table('platform_audit_events')->whereNotNull('actor_id')->selectRaw('count(distinct actor_id)'), 'actors')
            ->first();

        // Sign-in trouble on the admin panel: wrong passwords and sessions ended for guessing.
        $signInAlerts = DB::table('security_events as s')->leftJoin('platform_users as u', 'u.id', '=', 's.actor_id')
            ->where('s.actor_type', Panel::Platform->value)
            ->whereIn('s.action', ['login.failed', 'password.confirm.failed', 'password.confirm.lockout'])
            ->where('s.created_at', '>=', now()->subDays(30))
            ->orderByDesc('s.id')->limit(25)
            ->get(['s.action', 's.ip', 's.user_agent', 's.created_at', 'u.name as account_name', 'u.email as account_email']);

        return view('platform.operations.audit', [
            'panel' => Panel::Platform,
            'account' => $request->user(),
            'signInAlerts' => $signInAlerts,
            'events' => $events,
            'filters' => $filters,
            'auditKpis' => [
                'total' => (int) ($summary->total_events ?? 0),
                'last_24h' => (int) ($summary->last_24h ?? 0),
                'last_7d' => (int) ($summary->last_7d ?? 0),
                'actors' => (int) ($summary->actors ?? 0),
            ],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        Gate::authorize('manage', PlatformUser::class);
        $filters = $this->auditFilters($request);
        if ($this->auditQuery($filters)->offset(5000)->limit(1)->exists()) {
            throw ValidationException::withMessages([
                'from' => 'More than 5,000 audit events match. Narrow the action, company, or date range before exporting.',
            ]);
        }
        $this->audit->handle($request->user()->id, 'audit.exported', $request->user()->public_id);

        return response()->streamDownload(function () use ($filters) {
            $out = fopen('php://output', 'wb');
            fputcsv($out, ['Event', 'Action', 'Subject', 'Actor', 'Company', 'Changes', 'Recorded UTC'], escape: '');
            foreach ($this->auditQuery($filters)->limit(5000)->cursor() as $event) {
                fputcsv($out, [
                    $event->public_id,
                    SpreadsheetText::safe((string) $event->action),
                    SpreadsheetText::safe((string) $event->subject),
                    SpreadsheetText::safe((string) ($event->actor ?? '')),
                    SpreadsheetText::safe((string) ($event->company ?? '')),
                    SpreadsheetText::safe((string) ($event->changes ?? '')),
                    $event->created_at,
                ], escape: '');
            }
            fclose($out);
        }, 'platform-audit.csv', ['Content-Type' => 'text/csv']);
    }

    public function emailOutbox(Request $request): View
    {
        Gate::authorize('manage', PlatformUser::class);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'state' => ['nullable', 'in:pending,sending,sent,uncertain,skipped'],
            'page' => ['nullable', 'integer', 'between:1,10000'],
            'per_page' => PerPage::VALIDATION_RULE,
        ]);

        $query = DB::table('saas_email_outbox as o')
            ->join('tenants as t', 't.id', '=', 'o.tenant_id')
            ->when($filters['state'] ?? null, fn ($q, $st) => $q->where('o.state', $st))
            ->when(trim((string) ($filters['q'] ?? '')), function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($sub) => $sub->where('t.name', 'like', $like)
                    ->orWhere('o.template', 'like', $like)
                    ->orWhere('o.event_key', 'like', $like));
            })
            ->orderByDesc('o.id')
            ->select([
                'o.id',
                'o.template',
                'o.event_key',
                'o.state',
                'o.attempts',
                'o.last_error',
                'o.created_at',
                'o.updated_at',
                't.public_id as company_public_id',
                't.name as company_name',
            ]);

        $items = $query->paginate(PerPage::resolve(25, $request))->appends($filters);
        $summary = DB::query()
            ->selectSub(DB::table('saas_email_outbox')->selectRaw('count(*)'), 'total')
            ->selectSub(DB::table('saas_email_outbox')->where('state', 'sent')->selectRaw('count(*)'), 'sent')
            ->selectSub(DB::table('saas_email_outbox')->whereIn('state', ['pending', 'sending'])->selectRaw('count(*)'), 'pending')
            ->selectSub(DB::table('saas_email_outbox')->whereIn('state', ['uncertain', 'skipped'])->selectRaw('count(*)'), 'attention')
            ->first();

        return view('platform.operations.email-outbox', [
            'panel' => Panel::Platform,
            'account' => $request->user(),
            'items' => $items,
            'filters' => $filters,
            'outboxKpis' => [
                'total' => (int) ($summary->total ?? 0),
                'sent' => (int) ($summary->sent ?? 0),
                'pending' => (int) ($summary->pending ?? 0),
                'attention' => (int) ($summary->attention ?? 0),
            ],
        ]);
    }

    public function retryEmailOutbox(PlatformOperationsRequest $request, int $outbox): RedirectResponse
    {
        $actor = $request->actor();
        $this->mutations->handle($actor, $request->validated('request_key'), 'email-outbox.retry', ['outbox' => $outbox], function () use ($actor, $outbox) {
            $row = DB::table('saas_email_outbox')->where('id', $outbox)->lockForUpdate()->firstOrFail();
            if (! in_array($row->state, ['uncertain', 'skipped'], true)) {
                throw new PlanConflict('Only failed or skipped emails can be queued for retry.');
            }
            DB::table('saas_email_outbox')->where('id', $row->id)->update([
                'state' => 'pending',
                'last_error' => null,
                'updated_at' => now(),
            ]);
            $this->audit->handle($actor->id, 'email-outbox.retried', (string) $row->id, (int) $row->tenant_id, [
                'template' => $row->template,
                'previous_state' => $row->state,
            ]);

            return ['body' => [], 'status' => 200];
        }, PlatformUser::class);

        return redirect()->route('platform.email-outbox.index')->with('status', 'Email re-queued for delivery.');
    }

    /**
     * The company an announcement is for. Only an active company can be chosen; a company that is suspended or gone is
     * refused on the form with its reason. The company a draft was already for ($keep) stays selectable.
     */
    private function announcementCompany(?string $publicId, ?int $keep = null): ?object
    {
        if ($publicId === null || $publicId === '') {
            return null;
        }
        $tenant = DB::table('tenants')->where('public_id', $publicId)->first(['id', 'status']);
        if ($tenant === null) {
            throw ValidationException::withMessages(['tenant' => 'This company no longer exists. Choose another company, or all active companies.']);
        }
        if ($tenant->status !== 'active' && (int) $tenant->id !== $keep) {
            throw ValidationException::withMessages(['tenant' => 'This company is suspended, so it cannot receive an announcement. Choose an active company.']);
        }

        return $tenant;
    }

    /** The plan an announcement is limited to. A plan that is gone is refused on the form instead of the "not found" page. */
    private function announcementPlan(?string $publicId): ?object
    {
        if ($publicId === null || $publicId === '') {
            return null;
        }
        $plan = DB::table('plans')->where('public_id', $publicId)->first(['id', 'code']);
        if ($plan === null) {
            throw ValidationException::withMessages(['plan' => 'This plan no longer exists. Choose another plan, or all plans.']);
        }

        return $plan;
    }

    private function auditFilters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'action' => ['nullable', 'string', 'max:64', 'regex:/^[a-z][a-z0-9._-]*$/'],
            'actor' => ['nullable', 'string', 'max:80'],
            'company' => ['nullable', 'string', 'max:80'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'between:1,10000'],
            'per_page' => PerPage::VALIDATION_RULE,
        ]);
    }

    private function auditQuery(array $filters): Builder
    {
        return DB::table('platform_audit_events as e')->leftJoin('platform_users as p', 'p.id', '=', 'e.actor_id')->leftJoin('tenants as t', 't.id', '=', 'e.tenant_id')
            ->when(trim((string) ($filters['q'] ?? '')), function ($query, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $query->where(function ($sub) use ($like) {
                    $sub->where('e.action', 'like', $like)
                        ->orWhere('e.subject', 'like', $like)
                        ->orWhere('t.name', 'like', $like)
                        ->orWhere('p.name', 'like', $like);
                });
            })
            ->when($filters['action'] ?? null, fn ($query, $action) => $query->where('e.action', 'like', addcslashes($action, '%_\\').'%'))
            ->when(trim((string) ($filters['actor'] ?? '')), function ($query, $actor) {
                if (Str::isUlid($actor)) {
                    $query->where('p.public_id', $actor);
                } else {
                    $like = '%'.addcslashes($actor, '%_\\').'%';
                    $query->where(fn ($sub) => $sub->where('p.name', 'like', $like)->orWhere('p.email', 'like', $like));
                }
            })
            ->when(trim((string) ($filters['company'] ?? '')), function ($query, $company) {
                if (Str::isUlid($company)) {
                    $query->where('t.public_id', $company);
                } else {
                    $like = '%'.addcslashes($company, '%_\\').'%';
                    $query->where(fn ($sub) => $sub->where('t.name', 'like', $like)->orWhere('t.slug', 'like', $like));
                }
            })
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('e.created_at', '>=', DisplayTime::dayStartUtc($from)))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->where('e.created_at', '<', DisplayTime::dayEndUtc($to)))
            ->orderByDesc('e.created_at')->orderByDesc('e.id')
            ->select([
                'e.public_id',
                'e.action',
                'e.subject',
                'e.tenant_id',
                'e.changes',
                'e.created_at',
                'p.public_id as actor',
                'p.name as actor_name',
                't.public_id as company',
                't.name as company_name',
            ]);
    }
}
