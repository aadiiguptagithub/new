<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class SiteVisitWorkflowController extends Controller
{
    public function settings(Request $request, SiteVisitWorkflow $workflow): View
    {
        Gate::authorize(Permission::ManageCompany->value);

        return view('workspace.leads.visit-settings', [
            'panel' => Panel::Workspace, 'account' => $request->user(), 'settings' => $workflow->settings(),
            'revision' => app(WorkspaceSettings::class)->read(fresh: true)['revision'], 'roles' => $workflow->roleChoices(),
        ]);
    }

    public function saveSettings(Request $request, SiteVisitWorkflow $workflow): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'reviewer_roles' => ['required', 'array', 'min:1', 'max:35'],
            'reviewer_roles.*' => ['required', 'string', 'max:48', 'distinct'], 'tenant_id' => ['prohibited'],
        ]);
        $workflow->saveSettings($request->user(), $data);

        return $request->expectsJson() ? response()->json(['saved' => true])
            : back()->with('status', 'Site Visit settings saved. All report fields are optional.');
    }

    public function act(Request $request, string $lead, string $task, string $operation, SiteVisitWorkflow $workflow): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'answers' => ['nullable', 'array', 'max:20'], 'answers.*' => ['nullable', 'string', 'max:4000'],
            'remarks' => ['nullable', 'string', 'max:4000'], 'state' => ['nullable', 'string', 'max:26'],
            'decision' => ['nullable', 'in:approved,needs_follow_up'],
            'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i'], 'request_key' => ['nullable', 'uuid'],
            'gps_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'gps_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'gps_accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'confirm_status' => ['nullable', 'in:confirmed,reconfirm,reschedule,cancelled'],
            'confirm_method' => ['nullable', 'in:call,whatsapp'],
            'confirm_reason' => ['nullable', 'string', 'max:150'],
            'custom_reason' => ['nullable', 'string', 'max:255'],
            'confirm_notes' => ['nullable', 'string', 'max:2000'],
            'location' => ['nullable', 'string', 'max:255'],
            'boq_answer' => ['nullable', 'in:yes,later,no'],
            'boq_follow_up_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'boq_reason' => ['nullable', 'string', 'max:500'],
            'reach_reason' => ['nullable', 'string', 'max:500'],
            'tenant_id' => ['prohibited'],
        ]);
        $checkinPayload = null;
        $confirmPayload = null;
        $reachPayload = null;
        DB::transaction(function () use ($request, $lead, $task, $operation, $workflow, $data, &$checkinPayload, &$confirmPayload, &$reachPayload): void {
            $tenant = app(TenantContext::class)->id();
            DB::table('tenants')->where('id', $tenant)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $member = DB::table('memberships as member')
                ->leftJoin('workspace_roles as role', fn ($join) => $join->on('role.id', '=', 'member.custom_role_id')->on('role.tenant_id', '=', 'member.tenant_id'))
                ->where('member.tenant_id', $tenant)->where('member.user_id', $request->user()->id)
                ->where('member.status', 'active')->lockForUpdate()
                ->firstOrFail(['member.*', 'role.permissions as custom_role_permissions']);
            [$leadRow, $visit] = $workflow->task($lead, $task);
            if ($operation === 'review') {
                abort_unless($workflow->canReview($member), 403, 'Only Site Visitor Lead (or configured reviewer) can review submitted site visits.');
                abort_unless($visit->visit_submitted_at !== null, 422, 'Only submitted visits can be reviewed.');
                abort_unless($workflow->canReviewVisit($member, $visit), 403, 'Your own visit is reviewed by the Site Visitor Lead.');
                $review = $request->validate(['decision' => ['required', 'in:approved,needs_follow_up']]);
                if ($visit->visit_review_state !== 'pending') {
                    abort(409, 'This visit has already been reviewed.');
                }
                DB::table('lead_tasks')->where('tenant_id', $tenant)->where('id', $visit->id)->update([
                    'visit_review_state' => $review['decision'], 'visit_review_remarks' => $data['remarks'] ?? null,
                    'visit_reviewed_at' => now(), 'visit_reviewed_by' => $request->user()->id, 'updated_at' => now(),
                ]);
                app(LeadDirectory::class)->activity($leadRow, $request->user()->id, 'visit.reviewed', details: [
                    'task' => $visit->public_id, 'decision' => $review['decision'], 'remarks' => $data['remarks'] ?? null,
                ]);

                return;
            }
            if ($operation === 'schedule') {
                abort_unless($workflow->canAssign($member), 403, 'Only Owner/Admin or Site Visitor Lead can schedule future visits.');
            } else {
                abort_unless($workflow->canHandleVisit($member, $visit), 403, 'Only the assigned Site Visitor, the Site Visitor Lead or the Owner can work on this site visit.');
            }
            if ($operation === 'confirm') {
                $confirmData = $request->validate([
                    'confirm_status' => ['required', 'in:confirmed,reconfirm,reschedule,cancelled'],
                    'confirm_method' => ['required', 'in:call,whatsapp'],
                    'confirm_reason' => ['nullable', 'string', 'max:150'],
                    'custom_reason' => ['nullable', 'string', 'max:255'],
                    'confirm_notes' => ['nullable', 'string', 'max:2000'],
                    'starts_at' => ['nullable', 'required_if:confirm_status,reschedule', 'date_format:Y-m-d\TH:i'],
                    'location' => ['nullable', 'string', 'max:255'],
                ]);
                $confirmPayload = $workflow->confirm($leadRow, $visit, $confirmData, $request->user());
            } elseif ($operation === 'start') {
                $workflow->start($leadRow, $visit, $request->user()->id, $data);
            } elseif ($operation === 'reach') {
                $coords = $request->validate([
                    'gps_lat' => ['required', 'numeric', 'between:-90,90'],
                    'gps_lng' => ['required', 'numeric', 'between:-180,180'],
                    'gps_accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
                ]);
                $reachPayload = $workflow->reach($leadRow, $visit, $coords + ['reach_reason' => $data['reach_reason'] ?? null], $request->user());
            } elseif ($operation === 'checkin') {
                $coords = $request->validate([
                    'gps_lat' => ['required', 'numeric', 'between:-90,90'],
                    'gps_lng' => ['required', 'numeric', 'between:-180,180'],
                    'gps_accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
                ]);
                $checkinPayload = $workflow->recordCheckin($leadRow, $visit, $coords, $request->user());
            } elseif ($operation === 'submit') {
                $workflow->submit($leadRow, $visit, $data, $request->user()->id);
            } else {
                abort_unless($workflow->canAssign($member), 403, 'Only Owner/Admin or Site Visitor Lead can schedule future visits.');
                $schedule = $request->validate(['starts_at' => ['required', 'date_format:Y-m-d\TH:i'], 'request_key' => ['required', 'uuid']]);
                $time = CarbonImmutable::parse($schedule['starts_at'], 'Asia/Kolkata')->utc();
                abort_unless($time->isFuture(), 422, 'Choose a future visit time.');
                $assignee = DB::table('memberships')->where('tenant_id', $tenant)->where('id', $visit->assignee_id)->value('public_id');
                app(LeadWork::class)->schedule($leadRow->public_id, [
                    'kind' => 'site_visit', 'starts_at' => $time->toDateTimeString(), 'assignee' => $assignee,
                    'location' => $visit->location, 'title' => 'Follow-up site visit', 'notes' => $data['remarks'] ?? null,
                    'request_key' => $schedule['request_key'],
                ], $request->user()->id);
            }
        }, 3);

        $statusMessage = match ($operation) {
            'confirm' => match ($confirmPayload['status'] ?? null) {
                'confirmed' => 'Site visit confirmed. You can start the visit now.',
                'reschedule' => 'Site visit rescheduled. Re-confirm before starting.',
                'cancelled' => 'Site visit marked as cancelled.',
                default => 'Re-confirmation logged for this site visit.',
            },
            'start' => 'Visit started. Start GPS coordinates recorded.',
            'reach' => 'Reached site recorded with live GPS coordinates.',
            'checkin' => 'GPS check-in location captured with coordinates.',
            'submit' => 'Visit submitted for review with checkout GPS.',
            'review' => 'Visit review saved.',
            default => 'Future site visit scheduled.',
        };

        $isModal = $request->boolean('modal') || $request->header('X-Visit-Modal') === '1';
        $redirectParams = [$lead, $task, 'section' => $operation === 'review' ? 'review' : 'report'];
        if ($isModal) {
            $redirectParams['modal'] = 1;
        }

        return $request->expectsJson()
            ? response()->json(array_filter([
                'saved' => true,
                'checkin' => $checkinPayload,
                'confirmation' => $confirmPayload,
                'reached' => $reachPayload,
            ], fn ($v) => $v !== null))
            : redirect()->route('workspace.site-visits.show', $redirectParams)->with('status', $statusMessage);
    }
}
