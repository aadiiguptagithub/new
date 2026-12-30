<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Crm\BoqRequests;
use App\Domain\Crm\FollowUpTime;
use App\Domain\Crm\LeadAccess;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Crm\LeadIntake;
use App\Domain\Crm\LeadJourney;
use App\Domain\Crm\LeadSource;
use App\Domain\Crm\LeadVisitReport;
use App\Domain\Crm\LeadWork;
use App\Domain\Crm\SiteVisitAttachments;
use App\Domain\Crm\SiteVisitClientNotes;
use App\Domain\Crm\SiteVisitMeasurements;
use App\Domain\Crm\SiteVisitStatuses;
use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Crm\TeamClients;
use App\Domain\Crm\VisitMedia;
use App\Domain\Crm\VisitTrail;
use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Integrations\ConversionOutbox;
use App\Domain\WhatsApp\ChatAccess;
use App\Domain\WhatsApp\WhatsAppModule;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use App\Support\ListPage;
use App\Support\PerPage;
use App\Support\WorkScheduleClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

class LeadActivityController extends Controller
{
    private const VISIT_TIMEZONE = 'Asia/Kolkata';

    public const V61_OUTCOMES = [
        'Connected' => [
            'Interested' => 'high',
            'Meeting Agreed' => 'medium',
            'Send More Info' => 'medium',
            'Call Back Later' => 'retry',
            'Not Interested' => 'negative',
            'Budget Mismatch' => 'negative',
            'Cancelled' => 'negative',
            'Rejected' => 'negative',
        ],
        'Not connected' => [
            'Not Picked' => 'retry',
            'RNR' => 'retry',
            'Busy' => 'retry',
            'Cut the call' => 'retry',
            'Not Reachable' => 'retry',
            'Switched Off' => 'retry',
            'Invalid' => 'negative',
            'Multiple RNR' => 'retry',
        ],
    ];

    public const ATTEMPT_STATUSES = [
        'picked' => 'Picked',
        'follow_up' => 'Follow-up',
        'not_picked' => 'Not Picked',
        'rejected' => 'Rejected',
    ];

    /** The lists a call is logged from, by the name the call panel sends back, with the pages each of them has. */
    private const CALL_LISTS = [
        'leads' => ['workspace.leads.index', 'workspace.archive.index'],
        'worked' => ['workspace.worked-leads.index'],
        'followups' => ['workspace.follow-ups.index'],
        'work' => ['workspace.work.index', 'workspace.work.friendly'],
        'dashboard' => ['workspace.home'],
        'visits' => ['workspace.site-visits.index', 'workspace.site-visits.active', 'workspace.site-visits.completed', 'workspace.site-visits.reviews'],
        'boq' => ['workspace.boq.index'],
        'clients' => ['workspace.clients.index'],
    ];

    public function __construct(private LeadDirectory $leads, private LeadWork $work, private WorkspaceSettings $settings) {}

    public function callDrawer(Request $request, string $lead, LeadForms $forms): View
    {
        Gate::authorize(Permission::EditLeads->value);
        $from = $request->validate(['from' => ['nullable', Rule::in(['detail', ...array_keys(self::CALL_LISTS)])]])['from'] ?? 'leads';
        $record = $this->leads->find($lead);
        $this->authorizeLeadAccess($request, $record);
        $templates = $forms->owned()->where('form.kind', 'questionnaire')->where('form.questionnaire_for_leads', true)->orderBy('version.title')->limit(100)->get();
        $rawCalls = $this->leads->history($record)
            ->where('kind', 'lead.call')
            ->orderBy('id')
            ->limit(30)
            ->get(['id', 'body', 'details', 'created_at']);
        $previousAttempts = LeadJourney::formatCallAttempts($rawCalls);
        $isClosedLead = $this->leads->statuses()->where('id', $record->status_id)->value('stage') === 'closed';

        return view('workspace.leads.call-drawer-form', [
            'lead' => $record,
            'templates' => $templates,
            'previousCallAttempts' => $previousAttempts,
            'nextAttemptNumber' => count($previousAttempts) + 1,
            'isClosedLead' => $isClosedLead,
            'fromPage' => $from,
            'formId' => 'call-drawer-form-'.$record->public_id,
        ]);
    }

    /** The follow-ups of one lead, for the drawer of the leads table. */
    public function followUpDrawer(Request $request, string $lead): View
    {
        Gate::authorize(Permission::EditLeads->value);
        $record = $this->leads->find($lead);
        $this->authorizeLeadAccess($request, $record);
        $assignees = $this->work->members()->orderBy('user.name')->limit(200)->get();

        return view('workspace.leads.follow-up-drawer', [
            'lead' => $record,
            'openFollowUps' => $this->work->listing(includeArchived: true)->addSelect(['task.title', 'task.task_type'])
                ->where('task.lead_id', $record->id)->where('task.kind', 'follow_up')->where('task.state', 'open')
                ->orderBy('task.starts_at')->limit(10)->get(),
            'assignees' => $assignees,
            'currentMemberPublicId' => $request->attributes->get('membership')->membership_public_id ?? null,
            'assignedMember' => $record->assignee_id ? $assignees->firstWhere('id', $record->assignee_id) : null,
        ]);
    }

    public function profile(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $phone = $request->input('phone');
        if (is_string($phone)) {
            $request->merge(['phone' => preg_replace('/[ ().-]/', '', $phone)]);
        }
        $intakeInput = $request->input('intake');
        if (is_array($intakeInput)) {
            if (isset($intakeInput['property_area']) && is_string($intakeInput['property_area'])) {
                $cleanArea = preg_replace('/(?:sq\.?\s*ft\.?|sqft|sft|,|\s)+/i', '', trim($intakeInput['property_area']));
                $intakeInput['property_area'] = $cleanArea ?? $intakeInput['property_area'];
            }
            if (isset($intakeInput['budget']) && is_string($intakeInput['budget'])) {
                $cleanBudget = preg_replace('/(?:₹|inr|rs\.?|,|\s)+/i', '', trim($intakeInput['budget']));
                $intakeInput['budget'] = $cleanBudget ?? $intakeInput['budget'];
            }
            $request->merge(['intake' => $intakeInput]);
        }
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'email' => ['required_without:phone', 'nullable', 'email:rfc', 'max:254'],
            'phone' => ['required_without:email', 'nullable', 'regex:/\A\+?[0-9]{7,15}\z/'],
            'source' => ['nullable', Rule::enum(LeadSource::class)],
            'campaign_id' => ['nullable', 'string', 'max:80'],
            'ad_set_id' => ['nullable', 'string', 'max:80'],
            'ad_group_id' => ['nullable', 'string', 'max:80'],
            'ad_id' => ['nullable', 'string', 'max:80'],
            'form_id' => ['nullable', 'string', 'max:80'],
            'requirements' => ['nullable', 'string', 'max:8000'], 'revision' => ['required', 'integer', 'min:1'],
            'tenant_id' => ['prohibited'], 'client_id' => ['prohibited'], 'project_id' => ['prohibited'],
        ] + LeadIntake::rules(), LeadIntake::messages(), LeadIntake::attributes());
        DB::transaction(function () use ($request, $lead, $input): void {
            $record = $this->leads->find($lead, lock: true);
            $this->authorizeLeadAccess($request, $record);
            $this->leads->checkRevision($record, (int) $input['revision']);
            $updates = [
                'name' => $input['name'],
                'email' => isset($input['email']) ? Str::lower($input['email']) : null,
                'phone' => $input['phone'] ?? null,
                'requirements' => $input['requirements'] ?? null,
            ];
            if (! empty($input['source'])) {
                $updates['source'] = $input['source'];
            }
            foreach (['campaign_id', 'ad_set_id', 'ad_group_id', 'ad_id', 'form_id'] as $attrCol) {
                if (array_key_exists($attrCol, $input)) {
                    $val = trim((string) ($input[$attrCol] ?? ''));
                    $updates[$attrCol] = $val !== '' ? $val : null;
                }
            }
            if (array_key_exists('intake', $input)) {
                $priorIntake = json_decode((string) ($record->intake ?? '{}'), true) ?: [];
                $incomingIntake = $input['intake'] ?? [];
                $editableProfileKeys = [
                    'whatsapp', 'service', 'property_type', 'property_area', 'company',
                    'budget', 'city', 'website_page', 'traffic', 'assignee',
                    'property_address', 'internal_notes', 'contact_permission',
                ];
                $mergedIntake = $priorIntake;
                foreach ($editableProfileKeys as $editableKey) {
                    if (array_key_exists($editableKey, $incomingIntake)) {
                        $val = $incomingIntake[$editableKey];
                        if ($val === null || (is_string($val) && trim($val) === '')) {
                            unset($mergedIntake[$editableKey]);
                        } else {
                            $mergedIntake[$editableKey] = $val;
                        }
                    }
                }
                foreach ($incomingIntake as $inKey => $inVal) {
                    if (! in_array($inKey, $editableProfileKeys, true) && $inVal !== null && $inVal !== '') {
                        $mergedIntake[$inKey] = $inVal;
                    }
                }
                $updates['intake'] = LeadIntake::encode($mergedIntake);
            }
            $this->leads->updateProfile($record, $updates);
            $this->leads->activity($record, $request->user()->id, 'lead.profile');
        }, 3);

        return $this->saved($request, $lead, 'Lead details saved.');
    }

    public function conversation(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $this->authorizeLeadAccess($request, $this->leads->find($lead));
        $input = $request->validate([
            'channel' => ['required', 'in:phone,whatsapp,email,meeting,other'],
            'notes' => ['required', 'string', 'max:4000'],
            'request_key' => ['required', 'uuid'],
            'from_list' => ['nullable', 'boolean'],
        ]);
        $this->leads->note($lead, $request->user()->id, 'lead.conversation', $input['notes'], ['channel' => $input['channel']], $input['request_key']);
        if (! $request->expectsJson() && ! $request->is('api/*') && $request->boolean('from_list')) {
            return redirect()->to($this->listBefore('workspace.leads.index', 'workspace.archive.index', 'workspace.worked-leads.index'))->with('status', 'Remark added to lead.');
        }
        if (! $request->expectsJson() && ! $request->is('api/*')) {
            $resolved = $this->leads->find($lead);

            return redirect()->route('workspace.leads.conversations', $resolved->url_reference ?? $resolved->public_id)
                ->with('status', 'Conversation note recorded.');
        }

        return $this->saved($request, $lead, 'Conversation note recorded.');
    }

    public function call(Request $request, string $lead, LeadForms $forms, LeadFormSchema $schema): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $this->authorizeLeadAccess($request, $this->leads->find($lead));
        if ($request->filled('disposition')) {
            return $this->callDisposition($request, $lead, $forms, $schema);
        }

        $input = $request->validate(['outcome' => ['required', 'in:connected,no_answer,callback_requested,wrong_number'],
            'notes' => ['nullable', 'string', 'max:4000'], 'request_key' => ['required', 'uuid'],
            'questionnaire' => ['nullable', 'in:brief,custom,existing'], 'template_id' => ['required_if:questionnaire,existing', 'nullable', 'ulid'],
            'definition' => ['required_if:questionnaire,custom', 'nullable', 'string', 'max:6000']]);
        $choice = $input['questionnaire'] ?? null;
        $definition = $choice === 'custom' ? $schema->fields($input['definition']) : null;
        $key = hash('sha256', $lead.'|'.strtolower($input['request_key']));
        $legacyAttemptStatus = match ($input['outcome']) {
            'no_answer' => 'not_picked',
            'callback_requested' => 'follow_up',
            'wrong_number' => 'rejected',
            default => 'picked',
        };
        $url = DB::transaction(function () use ($request, $lead, $forms, $schema, $input, $choice, $definition, $key, $legacyAttemptStatus): ?string {
            $actor = $request->user()->id;
            $created = $this->leads->note($lead, $actor, 'lead.call', $input['notes'] ?? null, [
                'outcome' => $input['outcome'],
                'attempt_status' => $legacyAttemptStatus,
                'questionnaire_mode' => $choice,
                'template' => $input['template_id'] ?? null,
                'definition_hash' => $definition === null ? null : hash('sha256', json_encode($definition, JSON_THROW_ON_ERROR)),
            ], $input['request_key']);
            if ($created && in_array($input['outcome'], ['connected', 'callback_requested'], true)) {
                $this->leads->advanceTo((int) $this->leads->find($lead)->id, 'contacted', $actor);
            }
            if ($choice === null || $forms->shares($this->leads->find($lead))->where('call_reference', $key)->exists()) {
                return null;
            }
            $form = $choice === 'existing'
                ? $forms->owned()->where('form.public_id', $input['template_id'])->where('form.kind', 'questionnaire')->where('form.questionnaire_for_leads', true)->firstOrFail()
                : $forms->publish(['kind' => 'questionnaire', 'title' => $choice === 'brief' ? 'Project requirements brief' : 'Call questionnaire',
                    'fields' => $definition ?? $schema->fields(LeadFormSchema::BRIEF)]);

            return $forms->share($lead, $form, $actor, $key);
        }, 3);
        if ($url !== null) {
            return $request->expectsJson() || $request->is('api/*') ? response()->json(['saved' => true, 'url' => $url])
                : redirect()->route('workspace.leads.show', $lead)->with('questionnaire_url', $url);
        }

        return $this->saved($request, $lead, 'Call outcome recorded.');
    }

    /** A visit booked from the call drawer is refused on the drawer's own fields, so the call can be saved again without it. */
    private function requireBookableVisit(object $lead, string $startsAtUtc): void
    {
        $blocker = $this->work->visitBookingBlocker($lead);
        if ($blocker !== null) {
            throw ValidationException::withMessages(['schedule_site_visit' => $blocker]);
        }
        $this->work->requireVisitDay($startsAtUtc, 'visit_starts_at');
    }

    /** Turning BOQ on from the call drawer is refused on the drawer's own field, so the call can be saved again without it. */
    private function sendBoqRequestFromCall(string $lead, int $actor, ?string $notes): void
    {
        $requests = app(BoqRequests::class);
        $blocker = $requests->stateOf($this->leads->find($lead, lock: true))->blocker;
        if ($blocker !== null) {
            throw ValidationException::withMessages(['boq_confirmed' => $blocker]);
        }
        $requests->send($lead, $actor, ['confirmed_via' => 'call', 'remark' => $notes], 'call');
    }

    private function callDisposition(Request $request, string $lead, LeadForms $forms, LeadFormSchema $schema): JsonResponse|RedirectResponse
    {
        $input = $request->validate([
            'connection' => ['required', 'in:Connected,Not connected'],
            'disposition' => ['required', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'request_key' => ['required', 'uuid'],
            'prepare_questionnaire' => ['nullable', 'boolean'],
            'record_internal_feedback' => ['nullable', 'boolean'],
            'custom_form_title' => ['nullable', 'string', 'max:150'],
            'definition' => ['nullable', 'string', 'max:10000'],
            'internal_answers' => ['nullable', 'array', 'max:30'],
            'internal_answers.*' => ['nullable', 'string', 'max:2000'],
            'follow_up_preset' => ['nullable', 'in:1h,2h,tomorrow,2d,3d,week,next,custom,none'],
            'follow_up_custom' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'schedule_site_visit' => ['nullable', 'boolean'],
            'no_site_visit' => ['nullable', 'boolean'],
            'boq_confirmed' => ['nullable', 'boolean'],
            'visit_starts_at' => ['nullable', 'required_if:schedule_site_visit,1', 'date_format:Y-m-d\TH:i'],
            'visit_title' => ['nullable', 'string', 'max:150'],
            'visit_assignee' => ['nullable', 'ulid'],
            'visit_location' => ['nullable', 'required_if:schedule_site_visit,1', 'string', 'max:255'],
            'visit_location_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'visit_location_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'visit_notes' => ['nullable', 'string', 'max:4000'],
            'from_page' => ['nullable', Rule::in(['detail', 'conversations', ...array_keys(self::CALL_LISTS)])],
        ]);

        $connection = $input['connection'];
        $disposition = $input['disposition'];
        $kind = self::V61_OUTCOMES[$connection][$disposition] ?? null;
        if ($kind === null) {
            throw ValidationException::withMessages(['disposition' => 'Select a valid call outcome.']);
        }
        if (in_array($kind, ['high', 'medium'], true) && trim((string) ($input['notes'] ?? '')) === '') {
            throw ValidationException::withMessages(['notes' => 'Add an outcome note for this call.']);
        }

        $prepareQuestionnaire = $request->boolean('prepare_questionnaire') && in_array($kind, ['high', 'medium'], true);
        $recordInternal = $request->boolean('record_internal_feedback') && $kind === 'negative';
        $definitionFields = ($prepareQuestionnaire || $recordInternal) && filled($input['definition'] ?? null)
            ? $schema->fields((string) $input['definition'])
            : null;

        $internalFeedback = null;
        if ($recordInternal) {
            $fbFields = $definitionFields ?? $schema->fields(LeadFormSchema::V61_REJECTION_FEEDBACK);
            $rawAnswers = $input['internal_answers'] ?? [];
            $pairs = [];
            foreach ($fbFields as $idx => $fbField) {
                $val = trim((string) ($rawAnswers[$fbField['key']] ?? $rawAnswers[$idx] ?? ''));
                if ($fbField['required'] && $val === '') {
                    throw ValidationException::withMessages(['internal_answers' => 'Complete required feedback: '.$fbField['label']]);
                }
                $pairs[] = ['label' => $fbField['label'], 'value' => $val];
            }
            $internalFeedback = [
                'title' => mb_substr(trim((string) ($input['custom_form_title'] ?? '')) ?: 'Rejection feedback (internal)', 0, 100),
                'answers' => $pairs,
            ];
        }

        $followUpUtc = $kind === 'negative'
            ? null
            : FollowUpTime::resolve($input['follow_up_preset'] ?? 'none', $input['follow_up_custom'] ?? null, $this->settings->officeHours());
        if ($request->boolean('no_site_visit') && ($request->boolean('schedule_site_visit') || $connection !== 'Connected' || $kind === 'negative')) {
            throw ValidationException::withMessages(['no_site_visit' => 'Choose one visit decision on a connected, positive call.']);
        }
        if ($request->boolean('schedule_site_visit') && ($connection !== 'Connected' || $kind === 'negative')) {
            throw ValidationException::withMessages(['schedule_site_visit' => 'Site visit can only be scheduled on a connected, positive call.']);
        }
        if ($request->boolean('boq_confirmed')) {
            if ($connection !== 'Connected' || $kind === 'negative') {
                throw ValidationException::withMessages(['boq_confirmed' => 'A BOQ confirmation can only be recorded on a connected, positive call.']);
            }
            if ($request->boolean('schedule_site_visit')) {
                throw ValidationException::withMessages(['boq_confirmed' => 'Choose either a site visit or the BOQ confirmation. BOQ can be turned on once the visit is approved.']);
            }
            if (trim((string) ($input['notes'] ?? '')) === '') {
                throw ValidationException::withMessages(['notes' => 'Write what the client said about the BOQ.']);
            }
        }
        $legacyOutcome = match (true) {
            $disposition === 'Invalid' => 'wrong_number',
            $connection === 'Not connected' => 'no_answer',
            $disposition === 'Call Back Later' => 'callback_requested',
            default => 'connected',
        };
        $attemptStatus = match (true) {
            $kind === 'negative' => 'rejected',
            $connection === 'Not connected' => 'not_picked',
            $disposition === 'Call Back Later' => 'follow_up',
            default => 'picked',
        };

        $key = hash('sha256', $lead.'|'.strtolower($input['request_key']));
        $url = DB::transaction(function () use ($request, $lead, $forms, $schema, $input, $connection, $disposition, $kind, $legacyOutcome, $attemptStatus, $prepareQuestionnaire, $definitionFields, $internalFeedback, $followUpUtc, $key): ?string {
            $actor = $request->user()->id;
            $created = $this->leads->note($lead, $actor, 'lead.call', $input['notes'] ?? null, array_filter([
                'outcome' => $legacyOutcome,
                'attempt_status' => $attemptStatus,
                'connection' => $connection,
                'disposition' => $disposition,
                'disposition_kind' => $kind,
                'follow_up_preset' => $input['follow_up_preset'] ?? 'none',
                'follow_up_custom' => $input['follow_up_custom'] ?? null,
                'no_site_visit' => $request->boolean('no_site_visit') ? true : null,
                'boq_confirmed' => $request->boolean('boq_confirmed') ? true : null,
                'internal_feedback' => $internalFeedback,
                'questionnaire_hash' => hash('sha256', json_encode([$prepareQuestionnaire, $definitionFields, $input['custom_form_title'] ?? null, $input['visit_location'] ?? null, $input['visit_notes'] ?? null], JSON_THROW_ON_ERROR)),
            ], fn ($v) => $v !== null), $input['request_key']);

            if (! $created) {
                return null;
            }

            $record = $this->leads->find($lead, lock: true);
            $isConverted = DB::table('lead_conversions')->where('tenant_id', $record->tenant_id)->where('lead_id', $record->id)->exists();

            if ($record->archived_at !== null && $kind !== 'negative') {
                throw ValidationException::withMessages(['disposition' => 'Restore this archived lead before logging a new call.']);
            }

            // Use the normal pipeline transition before creating work in this same transaction.
            if (! $isConverted && $kind !== 'negative'
                && $this->leads->statuses()->where('id', $record->status_id)->value('stage') === 'closed') {
                if ($connection === 'Connected') {
                    $active = $this->leads->statuses()->where('stage', 'active')->orderBy('position')->orderBy('id')->first();
                    if (! $active) {
                        throw ValidationException::withMessages(['disposition' => 'Set up an active lead status before reopening this lead.']);
                    }
                    $record = $this->leads->quickStatus($lead, $active->public_id, $actor);
                } elseif ($followUpUtc !== null) {
                    throw ValidationException::withMessages(['disposition' => 'Reopen this lost lead before scheduling work, or log the missed call without a follow-up.']);
                }
            }

            if ($request->boolean('no_site_visit')) {
                $this->work->skipSiteVisit($lead, $actor);
            }

            if ($kind === 'negative' && ! $isConverted) {
                // "Lost" is the stage of a rejected lead. Without it, any other closed stage except "Won".
                $closedStatus = $this->leads->statuses()->where('stage', 'closed')
                    ->orderByRaw("CASE WHEN code = 'lost' THEN 0 WHEN code LIKE 'won%' THEN 2 ELSE 1 END")->orderBy('position')->first();
                $updates = ['callback_at' => null, 'revision' => $record->revision + 1, 'updated_at' => now()];
                if ($closedStatus !== null) {
                    $updates['status_id'] = $closedStatus->id;
                }
                DB::table('leads')->where('tenant_id', $record->tenant_id)->where('id', $record->id)->update($updates);
                $this->leads->cancelOpenWork($record, $request->user()->id);
                if ($closedStatus !== null && (int) $record->status_id !== (int) $closedStatus->id) {
                    app(ConversionOutbox::class)->recordStageTransition(
                        (int) $record->id,
                        (string) $closedStatus->name,
                        (string) $closedStatus->stage,
                        (string) $closedStatus->public_id,
                    );
                    $nextDispatch = app(LeadDistributor::class)->onLeadStageClosed((int) $record->tenant_id, $record);
                    if ($nextDispatch !== null) {
                        $tenantIdForNotify = (int) $record->tenant_id;
                        DB::afterCommit(static function () use ($tenantIdForNotify, $nextDispatch): void {
                            app(LeadDistributor::class)->notifyAssignedMember($tenantIdForNotify, $nextDispatch['lead'], $nextDispatch['resolution']);
                        });
                    }
                }
            } elseif ($kind !== 'negative') {
                // The call just logged answers the lead's follow-ups. A new follow-up replaces them and
                // "No follow-up" closes them, so the lead is left with exactly what was chosen. A missed
                // call sent without that choice keeps what is planned: the lead still has to be reached.
                $noFollowUp = ($input['follow_up_preset'] ?? null) === 'none';
                if ($connection === 'Connected' || $followUpUtc !== null || $noFollowUp) {
                    $this->work->completeFollowUpsByCall($record, $actor, all: $followUpUtc !== null || $noFollowUp);
                }
                $updates = ['updated_at' => now()];
                if ($followUpUtc !== null) {
                    $updates['callback_at'] = $followUpUtc->toDateTimeString();
                } elseif ($noFollowUp) {
                    $updates['callback_at'] = null;
                }
                if (count($updates) > 1) {
                    $updates['revision'] = $record->revision + 1;
                    DB::table('leads')->where('tenant_id', $record->tenant_id)->where('id', $record->id)->update($updates);
                }
                if ($connection === 'Connected') {
                    $this->leads->advanceTo((int) $record->id, 'contacted', $actor);
                }
                $memberPublicId = $this->work->members()->where('user.id', $actor)->first()?->public_id;
                if ($followUpUtc !== null && is_string($memberPublicId)) {
                    $this->work->schedule($lead, [
                        'kind' => 'follow_up',
                        'task_type' => 'lead_follow_up',
                        'title' => 'Call follow-up · '.$disposition,
                        'starts_at' => $followUpUtc->toDateTimeString(),
                        'assignee' => $memberPublicId,
                        'notes' => $input['notes'] ?? null,
                        'request_key' => $this->deterministicUuid($key.':followup'),
                    ], $actor);
                }
                if ($request->boolean('schedule_site_visit') && filled($input['visit_starts_at'] ?? null)) {
                    $visitUtc = CarbonImmutable::parse((string) $input['visit_starts_at'], self::VISIT_TIMEZONE)->utc();
                    $this->requireBookableVisit($record, $visitUtc->toDateTimeString());
                    $this->work->schedule($lead, [
                        'kind' => 'site_visit',
                        'task_type' => 'site_visit',
                        'title' => filled($input['visit_title'] ?? null) ? trim((string) $input['visit_title']) : null,
                        'starts_at' => $visitUtc->toDateTimeString(),
                        'assignee' => null,
                        'location' => trim((string) ($input['visit_location'] ?? '')),
                        'location_lat' => $input['visit_location_lat'] ?? null,
                        'location_lng' => $input['visit_location_lng'] ?? null,
                        'notes' => $input['visit_notes'] ?? null,
                        'request_key' => $this->deterministicUuid($key.':sitevisit'),
                    ], $actor);
                }
                if ($request->boolean('boq_confirmed')) {
                    $this->sendBoqRequestFromCall($lead, $actor, $input['notes'] ?? null);
                }
            }

            if (! $prepareQuestionnaire || $forms->shares($record)->where('call_reference', $key)->exists()) {
                return null;
            }
            $title = mb_substr(trim((string) ($input['custom_form_title'] ?? '')) ?: ($kind === 'high' ? 'Interior design requirements' : 'Follow-up qualification'), 0, 100);
            $fieldsToPublish = $definitionFields ?? $schema->fields($kind === 'high' ? LeadFormSchema::V61_HIGH_INTEREST : LeadFormSchema::V61_MEDIUM_INTEREST);
            $form = $forms->publish([
                'kind' => 'questionnaire',
                'title' => $title,
                'fields' => $fieldsToPublish,
            ]);

            return $forms->share($lead, $form, $actor, $key);
        }, 3);

        if ($url !== null) {
            return $request->expectsJson() || $request->is('api/*')
                ? response()->json(['saved' => true, 'url' => $url])
                : redirect()->route('workspace.leads.show', ['lead' => $lead, 'tab' => 'requirements'])
                    ->with('questionnaire_url', $url)
                    ->with('status', 'Call outcome saved. Client questionnaire link is ready below.');
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['saved' => true]);
        }
        $fromPage = $input['from_page'] ?? 'detail';
        $notice = $kind === 'negative' ? 'Call logged and lead closed.' : 'Call outcome saved.';
        if (isset(self::CALL_LISTS[$fromPage])) {
            return redirect()->to($this->listBefore(...self::CALL_LISTS[$fromPage]))->with('status', $notice);
        }
        $resolved = $this->leads->find($lead);
        $slugRef = $resolved->url_reference ?? $resolved->public_id;
        if ($fromPage === 'conversations') {
            return redirect()->route('workspace.leads.conversations', $slugRef)->with('status', $notice);
        }

        return redirect()->route('workspace.leads.show', $slugRef)->with('status', $notice);
    }

    /** The list a call or a remark was saved from, with the tab and the filters chosen there; without such a page, or with a form open on it, the first one named. */
    private function listBefore(string ...$routes): string
    {
        $before = url()->previous();
        $page = rtrim(Str::before($before, '?'), '/');
        foreach ($routes as $route) {
            if ($page === rtrim(route($route), '/') && ! str_contains($before, 'create=')) {
                return $before;
            }
        }

        return route($routes[0]);
    }

    private function deterministicUuid(string $seed): string
    {
        $hex = substr(hash('sha256', $seed), 0, 32);

        return sprintf(
            '%s-%s-4%s-8%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 13, 3),
            substr($hex, 17, 3),
            substr($hex, 20, 12)
        );
    }

    public function schedule(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $this->authorizeLeadAccess($request, $this->leads->find($lead));
        $input = $request->validate([
            'kind' => ['required', 'in:follow_up,site_visit'], 'starts_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'assignee' => ['nullable', 'required_if:kind,follow_up', 'ulid'], 'location' => ['required_if:kind,site_visit', 'prohibited_if:kind,follow_up', 'nullable', 'string', 'max:255'],
            'location_lat' => ['nullable', 'prohibited_if:kind,follow_up', 'numeric', 'between:-90,90'],
            'location_lng' => ['nullable', 'prohibited_if:kind,follow_up', 'numeric', 'between:-180,180'],
            'on_behalf_of' => ['nullable', 'prohibited_if:kind,follow_up', 'ulid'],
            'notes' => ['nullable', 'string', 'max:4000'], 'request_key' => ['required', 'uuid'], 'tenant_id' => ['prohibited'],
            'title' => ['nullable', 'string', 'max:150'],
            'task_type' => ['nullable', Rule::in($request->input('kind') === 'site_visit' ? ['site_visit'] : ['lead_follow_up', 'client_follow_up', 'quotation', 'other', 'call', 'whatsapp'])],
            'priority' => ['nullable', Rule::in(array_keys(LeadWork::PRIORITIES))],
        ]);
        if ($input['kind'] === 'site_visit') {
            // Site visits scheduled from CRM & Leads always enter Site Visits as Unassigned;
            // only Site Visitor Lead / Owner assigns a Site Visitor from the Site Visits table.
            $input['assignee'] = null;
            unset($input['on_behalf_of']);
        } elseif ($input['kind'] === 'follow_up' && ! Gate::allows(Permission::ViewAllLeads->value) && ! $this->canManageVisitAssignments()) {
            $leadRecord = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
            $allowed = array_values(array_filter([$this->currentMember($request)?->public_id, $this->leadOwnerPublicId($leadRecord)]));
            abort_unless(in_array($input['assignee'], $allowed, true), 403, 'You can only assign follow-up tasks to yourself or the lead owner.');
        }
        $tz = $request->input('tz') === 'Asia/Kolkata' ? 'Asia/Kolkata' : 'UTC';
        $startsAt = CarbonImmutable::parse($input['starts_at'], $tz)->utc();
        if ((($input['kind'] === 'follow_up' && ! $request->is('api/*')) || $request->routeIs('workspace.follow-ups.store', 'workspace.work.friendly.store', 'workspace.work.store'))
            && $startsAt->lt(WorkScheduleClock::current()->today)) {
            throw ValidationException::withMessages([
                $request->filled('work_date') ? 'work_date' : 'starts_at' => 'Choose today or a future date.',
            ]);
        }
        $input['starts_at'] = $startsAt->toDateTimeString();
        $task = $this->work->schedule($lead, $input, $request->user()->id);

        if (! $request->expectsJson() && $request->routeIs('workspace.follow-ups.store')) {
            if ($request->input('return_to') === 'leads') {
                return $this->backToLeadList($request, 'Follow-up scheduled.');
            }
            if ($request->input('work_form') === 'lead-follow-up') {
                $record = $this->leads->find($lead);

                return redirect()->route('workspace.leads.show', $record->url_reference ?? $record->public_id)
                    ->withFragment('lead-follow-ups')->with('status', 'Follow-up scheduled.');
            }

            return redirect()->route('workspace.follow-ups.index', ['due' => 'open'])->with('status', 'Follow-up scheduled.');
        }

        return $request->expectsJson() || $request->is('api/*') ? response()->json(['data' => ['id' => $task->public_id]], 201)
            : ($request->routeIs('workspace.work.friendly.store') ? redirect()->route('workspace.work.friendly', ['due' => 'all'])
                : ($request->routeIs('workspace.work.store') ? redirect()->route('workspace.work.index', ['due' => 'all']) : redirect()->route('workspace.leads.show', $this->leads->find($lead)->url_reference ?? $lead)))
                ->with('status', 'Lead work scheduled.');
    }

    public function skipSiteVisit(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $this->authorizeLeadAccess($request, $this->leads->find($lead));
        $this->work->skipSiteVisit($lead, $request->user()->id);

        return $this->saved($request, $lead, 'No visit required recorded.');
    }

    public function scheduleFromWork(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        if ($request->input('work_form') === 'new' && ! $request->has('starts_at')) {
            $dateTime = $request->validate([
                'work_date' => ['required', 'date_format:Y-m-d'],
                'work_time' => ['nullable', 'date_format:H:i'],
            ]);
            $request->merge(['starts_at' => $dateTime['work_date'].'T'.($dateTime['work_time'] ?? '09:00')]);
        }

        $data = $request->validate([
            'lead' => ['required', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            // These pages only set reminders. A site visit has its own module and is never made from here.
            'task_type' => ['nullable', Rule::in(array_keys(LeadWork::FOLLOW_UP_TYPES))],
            'kind' => ['nullable', 'in:follow_up'],
        ], ['task_type.in' => LeadWork::NOT_A_SITE_VISIT, 'kind.in' => LeadWork::NOT_A_SITE_VISIT]);
        $request->merge(['kind' => 'follow_up']);

        return $this->schedule($request, $data['lead']);
    }

    public function finish(Request $request, string $lead, string $task): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $leadRow = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadOrTaskAccess($request, $leadRow, $task);
        $input = $request->validate(['state' => ['required', 'in:complete,cancelled']]);
        $this->work->finish($lead, $task, $input['state'], $request->user()->id);

        return $this->saved($request, $lead, 'Task updated.');
    }

    public function snooze(Request $request, string $lead, string $task): RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $leadRow = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadOrTaskAccess($request, $leadRow, $task);
        $resume = $request->boolean('resume');
        $this->work->snooze($lead, $task, $resume, $request->user()->id);

        return redirect()->route('workspace.follow-ups.index', ['due' => $resume ? 'open' : 'snoozed'])
            ->with('status', $resume ? 'Follow-up is open again.' : 'Follow-up snoozed for 2 hours.');
    }

    public function reschedule(Request $request, string $lead, string $task): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $leadRow = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadOrTaskAccess($request, $leadRow, $task);
        $input = $request->validate([
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'assignee' => ['required', 'ulid'],
            'location' => ['nullable', 'string', 'max:255'],
            'location_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'location_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'tenant_id' => ['prohibited'],
        ]);
        if (! $this->canManageVisitAssignments()) {
            $existing = FriendlyUrl::where($this->work->listing(includeArchived: true)->where('task.lead_id', $leadRow->id), $task, 'task')->firstOrFail();
            if ($existing->kind === 'site_visit' && $input['assignee'] !== $existing->assignee_public_id) {
                abort(403, 'Only workspace admins can reassign site visitors.');
            }
            if ($existing->kind === 'follow_up' && ! Gate::allows(Permission::ViewAllLeads->value) && $input['assignee'] !== $existing->assignee_public_id) {
                $allowed = array_values(array_filter([$this->currentMember($request)?->public_id, $this->leadOwnerPublicId($leadRow)]));
                abort_unless(in_array($input['assignee'], $allowed, true), 403, 'You can only assign follow-up tasks to yourself or the lead owner.');
            }
        }
        $tz = $request->input('tz') === 'Asia/Kolkata' ? 'Asia/Kolkata' : 'UTC';
        $input['starts_at'] = CarbonImmutable::parse($input['starts_at'], $tz)->utc()->toDateTimeString();
        $this->work->reschedule($lead, $task, $input, $request->user()->id);

        return $this->saved($request, $lead, 'Task rescheduled.');
    }

    public function storeVisit(Request $request): JsonResponse|RedirectResponse
    {
        $fromLeads = in_array($request->input('return_to'), ['lead', 'leads'], true);
        if ($fromLeads) {
            Gate::authorize(Permission::EditLeads->value);
        } else {
            abort_unless($this->canManageVisitAssignments(), 403, 'Only Owner/Admin or Site Visitor Lead can schedule and assign site visits.');
        }
        $input = $request->validate([
            'lead' => ['required', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'location' => ['required', 'string', 'max:255'],
            'location_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'location_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'assignee' => ['nullable', 'ulid'],
            'on_behalf_of' => ['nullable', 'ulid'],
            'requested_assignee' => ['nullable', 'ulid'],
            'reassign_reason' => ['nullable', 'string', 'max:255'],
            'title' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'request_key' => ['required', 'uuid'],
            'return_to' => ['nullable', 'in:visits,lead,leads'],
            'tenant_id' => ['prohibited'],
        ]);

        $leadRecord = FriendlyUrl::isRawUlid($input['lead'])
            ? $this->leads->find($input['lead'])
            : $this->leads->findByUrlReference($input['lead']);
        if ($fromLeads) {
            $this->authorizeLeadAccess($request, $leadRecord);
        }

        // CRM/Leads never assigns visitors directly; Site Visits table assigns strictly to Site Visitor role.
        $assigneePublicId = (! $fromLeads && ! empty($input['assignee']))
            ? (string) $input['assignee']
            : null;
        $onBehalfOf = (! $fromLeads && ! empty($input['on_behalf_of'])) ? (string) $input['on_behalf_of'] : null;
        $visitNumber = $this->work->tasks()
            ->where('task.lead_id', $leadRecord->id)
            ->where('task.kind', 'site_visit')
            ->count() + 1;

        $customTitle = trim((string) ($input['title'] ?? ''));
        $title = $customTitle !== ''
            ? mb_substr($customTitle, 0, 150)
            : mb_substr('Site visit #'.$visitNumber.' · '.$leadRecord->name, 0, 150);

        $startsUtc = CarbonImmutable::parse($input['starts_at'], self::VISIT_TIMEZONE)->utc()->toDateTimeString();

        $schedulePayload = [
            'kind' => 'site_visit',
            'task_type' => 'site_visit',
            'title' => $title,
            'starts_at' => $startsUtc,
            'location' => trim($input['location']),
            'assignee' => $assigneePublicId,
            'notes' => $input['notes'] ?? null,
            'request_key' => $input['request_key'],
        ];
        if (isset($input['location_lat']) && is_numeric($input['location_lat'])) {
            $schedulePayload['location_lat'] = (float) $input['location_lat'];
        }
        if (isset($input['location_lng']) && is_numeric($input['location_lng'])) {
            $schedulePayload['location_lng'] = (float) $input['location_lng'];
        }
        if ($onBehalfOf !== null) {
            $schedulePayload['on_behalf_of'] = $onBehalfOf;
        }

        $task = $this->work->schedule($leadRecord->public_id, $schedulePayload, $request->user()->id);

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['data' => ['id' => $task->public_id, 'visit_number' => $visitNumber]], 201);
        }

        $returnTo = $input['return_to'] ?? 'visits';
        $leadRef = $leadRecord->url_reference ?? $leadRecord->public_id;
        $flashMsg = 'Site visit #'.$visitNumber.' scheduled for '.$leadRecord->name.'.';

        return match ($returnTo) {
            'lead' => redirect()->route('workspace.leads.show', $leadRef)->with('status', 'Site visit #'.$visitNumber.' scheduled.'),
            'leads' => $this->backToLeadList($request, $flashMsg),
            default => redirect()->route('workspace.site-visits.index')->with('status', $flashMsg),
        };
    }

    public function editVisit(Request $request, string $lead, string $task, SiteVisitStatuses $visitStatuses): JsonResponse|RedirectResponse
    {
        abort_unless($this->canManageVisitAssignments(), 403, 'Only Owner/Admin or Site Visitor Lead can change visit schedules and assignments.');
        $leadRow = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadOrTaskAccess($request, $leadRow, $task);
        $isQuickAssign = $request->boolean('quick_assign');

        if ($isQuickAssign) {
            $quick = $request->validate([
                'assignee' => ['required', 'ulid'],
                'return_to' => ['nullable', 'in:visits,visit,lead,leads'],
                'tenant_id' => ['prohibited'],
            ]);
            $existing = FriendlyUrl::where(
                $this->work->listing(includeArchived: true)->where('task.kind', 'site_visit')->where('task.lead_id', $leadRow->id),
                $task,
                'task'
            )->firstOrFail();
            $currentState = ! empty($existing->visit_status_public_id) ? $existing->visit_status_public_id : (string) $existing->state;
            $resolvedStatus = $visitStatuses->resolve($currentState) ?? ['state' => (string) $existing->state, 'visit_status_id' => $existing->visit_status_id];
            $fields = $resolvedStatus + [
                'starts_at' => (string) $existing->starts_at,
                'location' => trim((string) ($existing->location ?? '')) !== '' ? (string) $existing->location : 'Address pending',
                'assignee' => $quick['assignee'],
            ];
            $returnTo = $quick['return_to'] ?? 'visit';
            $this->work->editSiteVisit($lead, $task, $fields, $request->user()->id);
            $notice = 'Site visitor assigned.';
        } else {
            $fields = $request->validate([
                'starts_at' => ['required', 'date_format:Y-m-d\TH:i'],
                'location' => ['required', 'string', 'max:255'],
                'location_lat' => ['nullable', 'numeric', 'between:-90,90'],
                'location_lng' => ['nullable', 'numeric', 'between:-180,180'],
                'assignee' => ['nullable', 'ulid'],
                'on_behalf_of' => ['nullable', 'ulid'],
                'title' => ['nullable', 'string', 'max:150'],
                'notes' => ['nullable', 'string', 'max:4000'],
                'reschedule_reason' => ['nullable', 'string', 'max:255'],
                // A fixed state (open, complete, cancelled) or one of the studio's own site visit statuses.
                'state' => ['required', 'string', 'max:26'],
                'return_to' => ['nullable', 'in:visits,visit,lead,leads'],
                'tenant_id' => ['prohibited'],
            ]);
            $resolvedStatus = $visitStatuses->resolve($fields['state']);
            if ($resolvedStatus === null) {
                throw ValidationException::withMessages(['state' => 'Choose a valid visit status.']);
            }
            $fields = $resolvedStatus + $fields;
            $returnTo = $fields['return_to'] ?? 'visits';
            unset($fields['return_to']);
            $fields['starts_at'] = CarbonImmutable::parse($fields['starts_at'], self::VISIT_TIMEZONE)->utc()->toDateTimeString();
            $this->work->editSiteVisit($lead, $task, $fields, $request->user()->id);
            $notice = match ($fields['state']) {
                'complete' => 'Site visit marked completed.',
                'cancelled' => 'Site visit cancelled.',
                default => 'Site visit schedule updated.',
            };
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['saved' => true]);
        }

        $isModal = $request->boolean('modal') || $request->header('X-Visit-Modal') === '1';
        if ($returnTo === 'visit' || $isModal) {
            $params = [$leadRow->url_reference ?? $leadRow->public_id, $task];
            if ($isModal) {
                $params['modal'] = 1;
            }

            return redirect()->route('workspace.site-visits.show', $params)->with('status', $notice);
        }
        if ($returnTo === 'lead') {
            return redirect()->route('workspace.leads.show', $leadRow->url_reference ?? $leadRow->public_id)->with('status', $notice);
        }
        if ($returnTo === 'leads') {
            return redirect()->route('workspace.leads.index')->with('status', $notice);
        }

        return redirect()->route('workspace.site-visits.index')->with('status', $notice);
    }

    public function visitFolder(Request $request, string $lead, string $task, SiteVisitAttachments $attachments, ?string $folder = null): JsonResponse|RedirectResponse
    {
        abort_unless(app(SiteVisitWorkflow::class)->canAccessSiteVisits($request->attributes->get('membership')), 403);
        $record = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadOrTaskAccess($request, $record, $task);
        $this->authorizeVisitWork($request, $record, $task);
        $name = $request->isMethod('delete') ? null : $request->validate([
            'name' => ['required', 'string', 'max:80', 'regex:/^[\pL\pM\pN _()&-]+$/u'],
        ])['name'];
        $id = $attachments->folder($record->public_id, $task, $folder, $name, $request->user()->id);

        $isModal = $request->boolean('modal') || $request->header('X-Visit-Modal') === '1';

        return $request->expectsJson() ? response()->json(['folder' => $id])
            : redirect()->route('workspace.site-visits.show', [$lead, $task, 'section' => 'files', 'visit_folder' => $id] + ($isModal ? ['modal' => 1] : []))
                ->with('status', $id ? 'Visit folder saved.' : 'Folder and its files removed.');
    }

    public function storeVisitAttachment(Request $request, string $lead, string $task, SiteVisitAttachments $attachments): JsonResponse|RedirectResponse
    {
        abort_unless(app(SiteVisitWorkflow::class)->canAccessSiteVisits($request->attributes->get('membership')), 403);
        $leadRow = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadOrTaskAccess($request, $leadRow, $task);
        $this->authorizeVisitWork($request, $leadRow, $task);
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:10'],
            'files.*' => ['required', 'file', 'max:10240'],
            'folder' => ['nullable', 'ulid'],
        ]);
        $saved = [];
        foreach ($request->file('files') as $file) {
            VisitMedia::inspect($file);
        }
        foreach ((array) $request->file('files', []) as $file) {
            if ($file !== null) {
                $record = $attachments->upload($leadRow->public_id, $task, $file, $request->user()->id, $request->input('folder'));
                $saved[] = [
                    'id' => $record->public_id,
                    'kind' => $record->kind,
                    'name' => $record->original_name,
                    'mime_type' => $record->mime_type,
                    'size_bytes' => (int) $record->size_bytes,
                ];
            }
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['attachments' => $saved], 201);
        }

        $isModal = $request->boolean('modal') || $request->header('X-Visit-Modal') === '1';

        return redirect()->route('workspace.site-visits.show', [$lead, $task, 'section' => 'files', 'visit_folder' => $request->input('folder')] + ($isModal ? ['modal' => 1] : []))
            ->with('status', count($saved).' file(s) uploaded.');
    }

    public function showVisitAttachment(Request $request, string $lead, string $task, string $attachment, SiteVisitAttachments $attachments): BinaryFileResponse
    {
        $leadRow = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        if (app(SiteVisitWorkflow::class)->canAccessSiteVisits($request->attributes->get('membership'))) {
            $this->authorizeLeadOrTaskAccess($request, $leadRow, $task);
        } else {
            if (! (Gate::allows('viewAny', BoqCategory::class) && app(BoqWorkspace::class)->coversLead($leadRow))) {
                // Besides the BOQ team on a lead handed over to them, whoever handles the lead reads its
                // visit report, photos and files included.
                Gate::authorize(Permission::EditLeads->value);
                $this->authorizeLeadAccess($request, $leadRow);
            }
            // Outside the Site Visit module a visit's files are part of its report, which is read only once approved.
            $visit = FriendlyUrl::where($this->work->detailedListing(includeArchived: true)->where('task.lead_id', $leadRow->id), $task, 'task')->first();
            abort_unless(LeadVisitReport::isApproved($visit), 404);
        }
        $located = $attachments->locate($leadRow->public_id, $task, $attachment);
        $record = $located['attachment'];
        $inline = $request->boolean('inline') && in_array($record->mime_type, ['image/webp', 'video/webm', 'video/mp4', 'video/quicktime'], true);
        $disposition = $inline ? 'inline' : 'attachment';

        $asciiFallback = preg_replace('/[^\x20-\x7E]/', '_', (string) $record->original_name) ?: 'attachment';

        return response()->file($located['path'], [
            'Content-Type' => $record->mime_type,
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $disposition,
                str_replace(['/', '\\'], '_', (string) $record->original_name),
                str_replace(['/', '\\'], '_', $asciiFallback),
            ),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroyVisitAttachment(Request $request, string $lead, string $task, string $attachment, SiteVisitAttachments $attachments): JsonResponse|RedirectResponse
    {
        abort_unless(app(SiteVisitWorkflow::class)->canAccessSiteVisits($request->attributes->get('membership')), 403);
        $leadRow = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadOrTaskAccess($request, $leadRow, $task);
        $this->authorizeVisitWork($request, $leadRow, $task);
        $attachments->delete($leadRow->public_id, $task, $attachment, $request->user()->id);

        $isModal = $request->boolean('modal') || $request->header('X-Visit-Modal') === '1';

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['deleted' => true])
            : redirect()->route('workspace.site-visits.show', [$lead, $task, 'section' => 'files', 'visit_folder' => Str::isUlid($request->input('folder')) ? $request->input('folder') : null] + ($isModal ? ['modal' => 1] : []))
                ->with('status', 'Attachment removed.');
    }

    public function visits(Request $request, SiteVisitAttachments $attachments): View|RedirectResponse
    {
        $workflow = app(SiteVisitWorkflow::class);
        $membership = $request->attributes->get('membership');
        abort_unless($workflow->canAccessSiteVisits($membership), 403);
        $filters = $request->validate([
            'state' => ['nullable', 'in:open,mine,unassigned,requests,today,upcoming,overdue,rescheduled,complete,cancelled'],
            'status' => ['nullable', 'ulid'],
            'visitor' => ['nullable', 'ulid'],
            'search' => ['nullable', 'string', 'max:80'], 'page' => ['nullable', 'integer', 'between:1,10000'],
            'lead' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'open_visit' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
        ]);
        $openVisit = $filters['open_visit'] ?? null;
        unset($filters['open_visit']);
        $listRoute = $request->route()?->getName() ?? 'workspace.site-visits.index';
        if ($listRoute === 'workspace.site-visits.reviews') {
            abort_unless($workflow->canReview($membership), 403);
        }
        if ($openVisit !== null) {
            $opened = FriendlyUrl::where($this->work->detailedListing()->where('task.kind', 'site_visit'), $openVisit, 'task')->firstOrFail();
            $this->authorizeLeadOrTaskAccess($request, $this->leads->find($opened->lead_public_id), $openVisit);
            $openVisit = $opened->public_id;

            return redirect()->route('workspace.site-visits.show', [$opened->lead_public_id, $opened->public_id, 'section' => $request->filled('visit_folder') ? 'files' : 'report', 'visit_folder' => $request->query('visit_folder')]);
        }
        if (isset($filters['lead'])) {
            abort_unless($this->canManageVisitAssignments(), 403);
            $selected = FriendlyUrl::where($this->leads->list([]), $filters['lead'], 'lead')->where('status.stage', '<>', 'closed')->firstOrFail();
            $filters['lead'] = $selected->public_id;
        }
        $selfMember = $this->currentMember($request);
        $selfMemberId = $selfMember !== null ? (int) $selfMember->id : 0;
        $canAssignVisit = $this->canManageVisitAssignments();
        $canViewAllVisits = $canAssignVisit || Gate::allows(Permission::ViewAllLeads->value);
        $canReviewVisits = $workflow->canReview($membership);

        $now = CarbonImmutable::now('UTC');
        $overdueCutoff = $now->subMinutes(SiteVisitWorkflow::OVERDUE_GRACE_MINUTES);
        $tomorrow = $now->setTimezone(self::VISIT_TIMEZONE)->startOfDay()->addDay()->utc();
        $kpiCounts = $this->work->tasks()
            ->join('leads as lead', function ($join) {
                $join->on('lead.id', '=', 'task.lead_id')->on('lead.tenant_id', '=', 'task.tenant_id');
            })
            ->whereNull('lead.archived_at')
            ->where('task.kind', 'site_visit')
            ->when(! $canViewAllVisits, fn ($q) => $q->where(fn ($visible) => $visible->where('task.assignee_id', $selfMemberId)->when($canReviewVisits, fn ($review) => $review->orWhereNotNull('task.visit_submitted_at'))))
            ->selectRaw("
                COALESCE(SUM(CASE WHEN task.state = 'open' AND task.visit_started_at IS NULL AND task.starts_at >= ? AND task.starts_at < ? THEN 1 ELSE 0 END), 0) AS today_count,
                COALESCE(SUM(CASE WHEN task.state = 'open' AND task.visit_started_at IS NULL AND task.starts_at >= ? THEN 1 ELSE 0 END), 0) AS upcoming_count,
                COALESCE(SUM(CASE WHEN task.state = 'open' AND task.visit_started_at IS NULL AND task.starts_at < ? THEN 1 ELSE 0 END), 0) AS overdue_count,
                COALESCE(SUM(CASE WHEN task.state = 'open' AND task.visit_started_at IS NULL AND task.assignee_id IS NULL THEN 1 ELSE 0 END), 0) AS unassigned_count,
                COALESCE(SUM(CASE WHEN task.state = 'complete' THEN 1 ELSE 0 END), 0) AS completed_count,
                COALESCE(SUM(CASE WHEN task.state = 'open' AND task.visit_started_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS active_count,
                COALESCE(SUM(CASE WHEN task.visit_submitted_at IS NOT NULL AND task.visit_review_state = 'pending' THEN 1 ELSE 0 END), 0) AS review_count,
                COALESCE(SUM(CASE WHEN task.reschedule_count > 0 THEN 1 ELSE 0 END), 0) AS rescheduled_count,
                COALESCE(SUM(CASE WHEN task.assignee_id = ? AND task.state = 'open' THEN 1 ELSE 0 END), 0) AS my_visits_count,
                COALESCE(SUM(CASE WHEN task.state = 'open' AND task.reassign_request_state = 'pending' THEN 1 ELSE 0 END), 0) AS pending_requests_count
            ", [$overdueCutoff, $tomorrow, $tomorrow, $overdueCutoff, $selfMemberId])
            ->firstOrFail();
        $table = $this->work->detailedListing()->where('task.kind', 'site_visit')
            ->when(! $canViewAllVisits, fn ($q) => $q->where(fn ($visible) => $visible->where('task.assignee_id', $selfMemberId)->when($canReviewVisits, fn ($review) => $review->orWhereNotNull('task.visit_submitted_at'))))
            ->addSelect([
                'task.lead_id',
                'task.assignee_id',
                'lead.phone as lead_phone',
                'lead.intake->whatsapp as lead_whatsapp',
                'lead.assignee_id as lead_assignee_id',
                'lead.email as lead_email',
                'lead.url_reference as lead_reference',
            ]);
        match ($listRoute) {
            'workspace.site-visits.active' => $table->where('task.state', 'open')->whereNotNull('task.visit_started_at')->whereNull('task.visit_submitted_at'),
            'workspace.site-visits.completed' => $table->where('task.state', 'complete'),
            'workspace.site-visits.reviews' => $table->whereNotNull('task.visit_submitted_at')->where('task.visit_review_state', 'pending'),
            default => $table->where('task.state', 'open')->whereNull('task.visit_started_at')->whereNull('task.visit_submitted_at'),
        };
        $todayStart = $now->setTimezone(self::VISIT_TIMEZONE)->startOfDay()->utc();
        $pageCounts = (clone $table)->select([])->selectRaw("
            COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN task.visit_started_at >= ? THEN 1 ELSE 0 END), 0) AS started_today,
            COALESCE(SUM(CASE WHEN COALESCE(task.visit_submitted_at, task.finished_at) >= ? THEN 1 ELSE 0 END), 0) AS completed_today,
            COALESCE(SUM(CASE WHEN task.assignee_id = ? THEN 1 ELSE 0 END), 0) AS mine,
            COALESCE(SUM(CASE WHEN task.reschedule_count > 0 THEN 1 ELSE 0 END), 0) AS rescheduled,
            COALESCE(SUM(CASE WHEN task.reassign_request_state = 'pending' THEN 1 ELSE 0 END), 0) AS reassign_requests,
            COALESCE(SUM(CASE WHEN task.visit_review_state = 'pending' THEN 1 ELSE 0 END), 0) AS pending_review,
            COALESCE(SUM(CASE WHEN task.visit_review_state IN ('approved', 'needs_follow_up') THEN 1 ELSE 0 END), 0) AS reviewed,
            COALESCE(SUM(CASE WHEN task.visit_submitted_at >= ? THEN 1 ELSE 0 END), 0) AS submitted_today,
            COALESCE(SUM(CASE WHEN task.visit_submitted_at < ? THEN 1 ELSE 0 END), 0) AS waiting_over_day,
            COUNT(DISTINCT task.assignee_id) AS visitors
        ", [$todayStart, $todayStart, $selfMemberId, $todayStart, $now->subDay()])->firstOrFail();
        $summaryCards = match ($listRoute) {
            'workspace.site-visits.active' => [
                ['label' => 'Active visits', 'value' => (int) $pageCounts->total, 'note' => 'Going on right now', 'icon' => 'clock'],
                ['label' => 'Started today', 'value' => (int) $pageCounts->started_today, 'note' => 'Visitor reached the site', 'icon' => 'calendar'],
                ['label' => 'My active visits', 'value' => (int) $pageCounts->mine, 'note' => 'Assigned to you', 'icon' => 'user'],
                ['label' => 'Rescheduled visits', 'value' => (int) $pageCounts->rescheduled, 'note' => 'Date was moved at least once', 'icon' => 'refresh'],
            ],
            'workspace.site-visits.completed' => [
                ['label' => 'Completed visits', 'value' => (int) $pageCounts->total, 'note' => 'All finished visits', 'icon' => 'check'],
                ['label' => 'Completed today', 'value' => (int) $pageCounts->completed_today, 'note' => 'Finished since midnight', 'icon' => 'calendar'],
                ['label' => 'Pending review', 'value' => (int) $pageCounts->pending_review, 'note' => 'Report sent, not checked yet', 'icon' => 'clock'],
                ['label' => 'Reviewed visits', 'value' => (int) $pageCounts->reviewed, 'note' => 'Report checked', 'icon' => 'clipboard'],
            ],
            'workspace.site-visits.reviews' => [
                ['label' => 'Pending reviews', 'value' => (int) $pageCounts->total, 'note' => 'Reports waiting for a check', 'icon' => 'clock'],
                ['label' => 'Submitted today', 'value' => (int) $pageCounts->submitted_today, 'note' => 'Reports sent since midnight', 'icon' => 'calendar'],
                ['label' => 'Waiting over 24 hours', 'value' => (int) $pageCounts->waiting_over_day, 'note' => 'Check these first', 'icon' => 'warning', 'tone' => $pageCounts->waiting_over_day > 0 ? 'danger' : null],
                ['label' => 'Site visitors', 'value' => (int) $pageCounts->visitors, 'note' => 'Whose reports are waiting', 'icon' => 'user'],
            ],
            default => [
                ['label' => 'Not started', 'value' => (int) $pageCounts->total, 'note' => 'All planned visits', 'icon' => 'clock', 'href' => route('workspace.site-visits.index')],
                ['label' => 'Today’s visits', 'value' => (int) $kpiCounts->today_count, 'note' => 'Planned for today', 'icon' => 'pin', 'href' => route('workspace.site-visits.index', ['state' => 'today'])],
                ['label' => 'Upcoming', 'value' => (int) $kpiCounts->upcoming_count, 'note' => 'From tomorrow on', 'icon' => 'calendar', 'href' => route('workspace.site-visits.index', ['state' => 'upcoming'])],
                ['label' => 'Overdue', 'value' => (int) $kpiCounts->overdue_count, 'note' => 'Date passed, not started', 'icon' => 'warning', 'tone' => $kpiCounts->overdue_count > 0 ? 'danger' : null, 'href' => route('workspace.site-visits.index', ['state' => 'overdue'])],
            ],
        };
        match ($filters['state'] ?? null) {
            'mine' => $table->where('task.assignee_id', $selfMemberId),
            'unassigned' => $table->where('task.state', 'open')->whereNull('task.visit_started_at')->whereNull('task.assignee_id'),
            'requests' => $table->where('task.state', 'open')->where('task.reassign_request_state', 'pending'),
            'today' => $table->where('task.state', 'open')->whereNull('task.visit_started_at')->where('task.starts_at', '>=', $overdueCutoff)->where('task.starts_at', '<', $tomorrow),
            'upcoming' => $table->where('task.state', 'open')->whereNull('task.visit_started_at')->where('task.starts_at', '>=', $tomorrow),
            'overdue' => $table->where('task.state', 'open')->whereNull('task.visit_started_at')->where('task.starts_at', '<', $overdueCutoff),
            'rescheduled' => $table->where('task.reschedule_count', '>', 0),
            'open', 'complete', 'cancelled' => $table->where('task.state', $filters['state']),
            default => null,
        };
        if (! empty($filters['status'])) {
            $table->where('visit_status.public_id', $filters['status']);
        }
        // Only within the visits listed above, so it opens nobody else's visits.
        $visitor = empty($filters['visitor']) ? null : DB::table('memberships as member')->join('users as account', 'account.id', '=', 'member.user_id')
            ->where('member.tenant_id', $membership->tenant_id)->where('member.public_id', $filters['visitor'])->first(['member.id', 'account.name']);
        if (! empty($filters['visitor'])) {
            $table->where('task.assignee_id', (int) ($visitor->id ?? 0));
        }
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $table->where(fn ($query) => $query->where('lead.name', 'like', $term)->orWhere('lead.phone', 'like', $term)->orWhere('task.location', 'like', $term)->orWhere('task.title', 'like', $term));
        }
        $visits = $table->orderBy('task.starts_at')->orderBy('task.id')->paginate(PerPage::resolve(25, $request))->withQueryString();
        $visitAttachments = $attachments->forTasks($visits->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all());

        $leadIdsOnPage = $visits->getCollection()->pluck('lead_id')->filter()->unique()->values()->all();
        $leadVisitTotals = $leadIdsOnPage === []
            ? collect()
            : $this->work->tasks()
                ->where('task.kind', 'site_visit')
                ->whereIn('task.lead_id', $leadIdsOnPage)
                ->when(! $canViewAllVisits, fn ($q) => $q->where(fn ($visible) => $visible->where('task.assignee_id', $selfMemberId)->when($canReviewVisits, fn ($review) => $review->orWhereNotNull('task.visit_submitted_at'))))
                ->groupBy('task.lead_id')
                ->selectRaw('task.lead_id, COUNT(*) AS total')
                ->pluck('total', 'lead_id');

        $assignees = $this->work->siteVisitors()->when($request->attributes->get('membership')?->role === 'site_visitor', fn ($q) => $q->where('user.id', $request->user()->id))->orderBy('user.name')->limit(200)->get();

        $visitLeads = ! $canAssignVisit ? collect() : ListPage::first($this->leads->list(['view' => 'active'])
            ->when(! $canViewAllVisits, fn ($q) => $q->where('lead.assignee_id', $selfMemberId))
            ->leftJoin('memberships as vl_member', function ($join) {
                $join->on('vl_member.id', '=', 'lead.assignee_id')->on('vl_member.tenant_id', '=', 'lead.tenant_id');
            })
            ->leftJoin('users as vl_user', 'vl_user.id', '=', 'vl_member.user_id')
            ->select([
                'lead.public_id',
                'lead.url_reference',
                'lead.name',
                'lead.phone',
                'lead.intake',
                'vl_member.public_id as owner_public_id',
                'vl_user.name as owner_name',
            ]), 'lead.id', 150);

        return view('workspace.leads.visits', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'visits' => $visits,
            'leadAccess' => LeadAccess::of($membership),
            'chatLeads' => app(ChatAccess::class)->among($membership, $visits->pluck('lead_assignee_id', 'lead_id')->all()),
            'callLeads' => app(TeamClients::class)->among($membership, $visits->pluck('lead_id')->unique()->values()->all()),
            'visitAttachments' => $visitAttachments,
            'visitFolders' => $attachments->folders($visits->getCollection()->pluck('id')->all()),
            'leadVisitTotals' => $leadVisitTotals,
            'assignees' => $assignees,
            'canAssignVisit' => $canAssignVisit,
            'currentMemberPublicId' => $selfMember !== null ? $selfMember->public_id : null,
            'openVisit' => $openVisit,
            'visitTimezone' => self::VISIT_TIMEZONE,
            'now' => $now,
            'tomorrow' => $tomorrow,
            'todayCount' => (int) $kpiCounts->today_count,
            'upcomingCount' => (int) $kpiCounts->upcoming_count,
            'overdueCount' => (int) $kpiCounts->overdue_count,
            'unassignedCount' => (int) $kpiCounts->unassigned_count,
            'completedCount' => (int) $kpiCounts->completed_count,
            'rescheduledCount' => (int) $pageCounts->rescheduled,
            'myVisitsCount' => (int) $pageCounts->mine,
            'pendingRequestsCount' => (int) $pageCounts->reassign_requests,
            'visitLeads' => $visitLeads,
            'filters' => $filters,
            'visitorName' => $canViewAllVisits ? $visitor?->name : null,
            'listRoute' => $listRoute,
            'summaryCards' => $summaryCards,
            'listTitle' => match ($listRoute) {
                'workspace.site-visits.active' => 'Active Site Visits',
                'workspace.site-visits.completed' => 'Completed Site Visits',
                'workspace.site-visits.reviews' => 'Active Site Reviews',
                default => 'Site Visits',
            },
            'activeCount' => (int) $kpiCounts->active_count,
            'reviewCount' => (int) $kpiCounts->review_count,
            'canReviewVisits' => $canReviewVisits,
            // Whoever assigns or reviews visits sees where each visitor on a visit is right now.
            'liveVisits' => $listRoute === 'workspace.site-visits.active' && app(VisitTrail::class)->watchesAll($membership)
                ? app(VisitTrail::class)->live() : null,
        ]);
    }

    public function visitDetails(Request $request, string $lead, SiteVisitAttachments $attachments, ?string $task = null): View
    {
        $workflow = app(SiteVisitWorkflow::class);
        $membership = $request->attributes->get('membership');
        abort_unless($workflow->canAccessSiteVisits($membership), 403);
        $section = $request->validate([
            'section' => ['nullable', 'in:details,files,report,review,crm,questionnaires,remarks,measurements'],
            'crm_responses_page' => ['nullable', 'integer', 'between:1,10000'],
            'crm_questionnaires_page' => ['nullable', 'integer', 'between:1,10000'],
            'crm_notes_page' => ['nullable', 'integer', 'between:1,10000'],
            'site_visit_templates_page' => ['nullable', 'integer', 'between:1,10000'],
        ])['section'] ?? 'details';
        $leadRow = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $member = $this->currentMember($request);
        $memberId = (int) ($member->id ?? 0);
        $canAssign = $workflow->canAssign($membership);
        $canReview = $workflow->canReview($membership);
        $canSeeAll = $canAssign || Gate::allows(Permission::ViewAllLeads->value);
        $query = $this->work->detailedListing(includeArchived: true)->addSelect('task.assignee_id')->where('task.kind', 'site_visit')->where('task.lead_id', $leadRow->id)
            ->when(! $canSeeAll, fn ($q) => $q->where(fn ($visible) => $visible->where('task.assignee_id', $memberId)
                ->when($canReview, fn ($review) => $review->orWhereNotNull('task.visit_submitted_at'))));
        $selected = $task !== null ? FriendlyUrl::where(clone $query, $task, 'task')->firstOrFail()
            : (clone $query)->orderByDesc('task.starts_at')->orderByDesc('task.id')->first();
        abort_unless($selected !== null || $canSeeAll, 403);
        abort_if($section === 'review' && (! $canReview || $selected?->visit_submitted_at === null), 403);
        $canWork = $selected !== null && $workflow->canHandleVisit($membership, $selected);
        $visitId = $selected !== null ? (int) $selected->id : null;
        $visitReport = json_decode($selected->visit_report ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $navigation = $this->work->detailedListing(includeArchived: true)->where('task.kind', 'site_visit')
            ->when(! ($canAssign || Gate::allows(Permission::ViewAllLeads->value)), fn ($q) => $q->where(fn ($visible) => $visible
                ->where('task.assignee_id', $memberId)
                ->when($canReview, fn ($review) => $review->orWhereNotNull('task.visit_submitted_at'))))
            ->select(['lead.id', 'lead.public_id', 'lead.url_reference'])->distinct();

        $isModal = $request->boolean('modal') || $request->header('X-Visit-Modal') === '1';
        $viewData = [
            'isModal' => $isModal,
            'previousLead' => (clone $navigation)->where('lead.id', '<', $leadRow->id)->orderByDesc('lead.id')->first(),
            'nextLead' => (clone $navigation)->where('lead.id', '>', $leadRow->id)->orderBy('lead.id')->first(),
            'leadPosition' => (clone $navigation)->where('lead.id', '<=', $leadRow->id)->count('lead.id'),
            'leadTotal' => (clone $navigation)->count('lead.id'),
            'panel' => Panel::Workspace, 'account' => $request->user(), 'lead' => $leadRow, 'task' => $selected,
            'whatsapp' => WhatsAppModule::ofLead($leadRow->phone, json_decode((string) $leadRow->intake, true)['whatsapp'] ?? null),
            'canChat' => app(ChatAccess::class)->among($membership, [(int) $leadRow->id => $leadRow->assignee_id]) !== [],
            'canLogCall' => ! LeadAccess::of($membership)->opens($leadRow->assignee_id) && app(TeamClients::class)->among($membership, [(int) $leadRow->id]) !== [],
            'section' => $section, 'canWorkVisit' => $canWork,
            'editableVisitNotes' => $canWork && $selected->state === 'open' && $selected->visit_submitted_at === null,
            'visitorQuestionnaires' => array_reverse($visitReport['visitor_questionnaires'] ?? []),
            'visitorRemarks' => array_reverse($visitReport['visitor_remarks'] ?? []),
            'visitMeasurements' => array_reverse($visitReport['visit_measurements'] ?? []),
            'measurementFormulas' => SiteVisitMeasurements::FORMULAS,
            'measurementUnits' => SiteVisitMeasurements::UNITS,
            'crmContext' => $selected !== null ? app(SiteVisitClientNotes::class)->crmContext((int) $leadRow->id) : null,
            'siteVisitTemplates' => $canWork && $selected->state === 'open' && $selected->visit_submitted_at === null
                ? app(LeadForms::class)->owned()->where('form.kind', 'questionnaire')->where('form.questionnaire_for_site_visits', true)
                    ->orderBy('version.title')->paginate(10, ['form.public_id', 'version.title', 'version.fields', 'version.revision'], 'site_visit_templates_page')->withQueryString()
                : null,
            'canAssignVisit' => $canAssign, 'canReviewVisit' => $canReview,
            'currentMemberPublicId' => $member->public_id ?? null,
            'leadVisits' => (clone $query)->select(['task.id', 'task.public_id', 'task.title', 'task.state', 'task.starts_at', 'task.visit_started_at', 'task.visit_review_state', 'task.reschedule_count', 'task.assignee_id', 'assignee.name as assignee'])
                ->orderByDesc('task.starts_at')->orderByDesc('task.id')->paginate(20, pageName: 'visits_page')->withQueryString(),
            'taskFiles' => $visitId !== null ? $attachments->forTasks([$visitId])->get($visitId, collect()) : collect(),
            'taskFolders' => $visitId !== null ? $attachments->folders([$visitId])->get($visitId, collect()) : collect(),
            'visitTimezone' => self::VISIT_TIMEZONE,
            'assignees' => $canAssign ? $this->work->siteVisitors()->orderBy('user.name')->limit(200)->get() : collect(),
            'customVisitStatuses' => app(SiteVisitStatuses::class)->all(),
        ];
        // The assigned visitor asks for a substitute here until the visit is started; whoever assigns visits reassigns directly.
        $viewData['canRequestReassign'] = ! $canAssign && $selected !== null && $selected->state === 'open' && $selected->visit_started_at === null
            && $memberId !== 0 && (int) $selected->assignee_id === $memberId;
        $viewData['reassignOptions'] = $viewData['canRequestReassign']
            ? $this->work->siteVisitors()->orderBy('user.name')->limit(200)->get() : collect();

        return view($isModal ? 'workspace.site-visits.client-workspace' : 'workspace.site-visits.client-details', $viewData);
    }

    public function visitDrawer(Request $request, string $lead, string $task): View
    {
        abort_unless($this->canManageVisitAssignments(), 403, 'Only Owner/Admin or Site Visitor Lead can change schedules and assignments.');
        $from = $request->validate(['from' => ['nullable', 'in:visits,lead,leads']])['from'] ?? 'visits';
        $leadRow = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadOrTaskAccess($request, $leadRow, $task);
        $taskRow = FriendlyUrl::where(
            $this->work->detailedListing(includeArchived: true)->where('task.kind', 'site_visit')->where('task.lead_id', $leadRow->id)->addSelect(['lead.phone as lead_phone', 'lead.email as lead_email', 'lead.url_reference as lead_reference']),
            $task,
            'task'
        )->firstOrFail();
        $assignees = $this->work->siteVisitors()->when($request->attributes->get('membership')?->role === 'site_visitor', fn ($q) => $q->where('user.id', $request->user()->id))->orderBy('user.name')->limit(200)->get();
        $selfMember = $this->currentMember($request);

        return view('workspace.leads.visit-editor-fragment', [
            'task' => $taskRow,
            'assignees' => $assignees,
            'canAssignVisit' => $this->canManageVisitAssignments(),
            'currentMemberPublicId' => $selfMember !== null ? $selfMember->public_id : null,
            'returnTo' => $from,
            'visitTimezone' => self::VISIT_TIMEZONE,
        ]);
    }

    public function requestVisitReassign(Request $request, string $lead, string $task): JsonResponse|RedirectResponse
    {
        abort_unless(app(SiteVisitWorkflow::class)->canAccessSiteVisits($request->attributes->get('membership')), 403);
        $input = $request->validate([
            'requested_assignee' => ['nullable', 'ulid'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'return_to' => ['nullable', 'in:visits,visit,lead,leads'],
            'tenant_id' => ['prohibited'],
        ]);
        $selfMember = $this->currentMember($request);
        abort_if($selfMember === null, 403);
        $leadRow = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        $this->authorizeLeadOrTaskAccess($request, $leadRow, $task);

        $this->work->requestReassignment(
            $leadRow->public_id,
            $task,
            (int) $selfMember->id,
            ! empty($input['requested_assignee']) ? (string) $input['requested_assignee'] : null,
            $input['reason'],
            $request->user()->id
        );

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['requested' => true]);
        }
        $returnTo = $input['return_to'] ?? 'visits';
        $leadRef = $leadRow->url_reference ?? $leadRow->public_id;
        $isModal = $request->boolean('modal') || $request->header('X-Visit-Modal') === '1';

        return match (true) {
            $returnTo === 'visit' || $isModal => redirect()->route('workspace.site-visits.show', [$leadRef, $task] + ($isModal ? ['modal' => 1] : []))->with('status', 'Reassignment request sent to admin.'),
            $returnTo === 'lead' => redirect()->route('workspace.leads.show', $leadRef)->with('status', 'Reassignment request sent to admin.'),
            $returnTo === 'leads' => redirect()->route('workspace.leads.index')->with('status', 'Reassignment request sent to admin.'),
            default => redirect()->route('workspace.site-visits.index')->with('status', 'Reassignment request sent to admin.'),
        };
    }

    public function reviewVisitReassign(Request $request, string $lead, string $task): JsonResponse|RedirectResponse
    {
        abort_unless($this->canManageVisitAssignments(), 403, 'Only Owner/Admin or Site Visitor Lead can approve or decline site visit reassignment requests.');
        $input = $request->validate([
            'decision' => ['required', 'in:approve,decline'],
            'assignee' => ['nullable', 'ulid'],
            'return_to' => ['nullable', 'in:visits,visit,lead,leads'],
            'tenant_id' => ['prohibited'],
        ]);
        $leadRow = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);

        $this->work->reviewReassignment(
            $leadRow->public_id,
            $task,
            $input['decision'],
            ! empty($input['assignee']) ? (string) $input['assignee'] : null,
            $request->user()->id
        );

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['reviewed' => true, 'decision' => $input['decision']]);
        }
        $notice = $input['decision'] === 'approve'
            ? 'Substitute visitor assigned on behalf of previous visitor.'
            : 'Reassignment request declined.';
        $returnTo = $input['return_to'] ?? 'visits';
        $leadRef = $leadRow->url_reference ?? $leadRow->public_id;
        $isModal = $request->boolean('modal') || $request->header('X-Visit-Modal') === '1';

        return match (true) {
            $returnTo === 'visit' || $isModal => redirect()->route('workspace.site-visits.show', [$leadRef, $task] + ($isModal ? ['modal' => 1] : []))->with('status', $notice),
            $returnTo === 'lead' => redirect()->route('workspace.leads.show', $leadRef)->with('status', $notice),
            $returnTo === 'leads' => redirect()->route('workspace.leads.index')->with('status', $notice),
            default => redirect()->route('workspace.site-visits.index')->with('status', $notice),
        };
    }

    private function canManageVisitAssignments(): bool
    {
        return app(SiteVisitWorkflow::class)->canAssign(request()->attributes->get('membership'));
    }

    private function authorizeVisitWork(Request $request, object $lead, string $task): void
    {
        $visitRow = FriendlyUrl::where($this->work->tasks()->where('task.lead_id', $lead->id)->where('task.kind', 'site_visit'), $task, 'task')->firstOrFail(['task.id', 'task.assignee_id']);
        abort_unless(app(SiteVisitWorkflow::class)->canHandleVisit($request->attributes->get('membership'), $visitRow), 403);
    }

    private function authorizeLeadAccess(Request $request, object $lead): void
    {
        if (Gate::allows(Permission::ViewAllLeads->value)) {
            return;
        }
        $self = $this->currentMember($request);
        $memberId = $self !== null ? (int) $self->id : 0;
        abort_unless($memberId > 0 && (int) ($lead->assignee_id ?? 0) === $memberId, 403, 'You can only access leads assigned to you.');
    }

    private function authorizeLeadOrTaskAccess(Request $request, object $lead, ?string $taskRef = null): void
    {
        if ($this->canManageVisitAssignments()) {
            return;
        }
        $workflow = app(SiteVisitWorkflow::class);
        $membership = $request->attributes->get('membership');
        if ($taskRef !== null && $workflow->canReview($membership)
            && FriendlyUrl::where($this->work->tasks()->where('task.lead_id', $lead->id)->where('task.kind', 'site_visit'), $taskRef, 'task')
                ->whereNotNull('task.visit_submitted_at')->exists()) {
            return;
        }
        if (Gate::allows(Permission::ViewAllLeads->value)) {
            return;
        }
        $self = $this->currentMember($request);
        $memberId = $self !== null ? (int) $self->id : 0;
        if ($memberId > 0 && $taskRef !== null) {
            $taskRow = FriendlyUrl::where(
                $this->work->tasks()->where('task.lead_id', $lead->id),
                $taskRef,
                'task'
            )->first(['task.kind', 'task.assignee_id']);
            if ($taskRow !== null && $taskRow->kind === 'site_visit') {
                if ($workflow->canAccessSiteVisits($membership) && (int) ($taskRow->assignee_id ?? 0) === $memberId) {
                    return;
                }
                abort(403, 'Only assigned Site Visitors or Site Visitor Leads can access site visits.');
            }
            if ($taskRow !== null && (int) ($taskRow->assignee_id ?? 0) === $memberId) {
                return;
            }
        }
        if (Gate::allows(Permission::EditLeads->value)
            && $memberId > 0 && (int) ($lead->assignee_id ?? 0) === $memberId) {
            return;
        }
        abort(403, 'You can only access leads or visits assigned to you.');
    }

    private function currentMember(Request $request): ?object
    {
        $attr = $request->attributes->get('membership');
        if ($attr !== null && ! empty($attr->membership_public_id)) {
            return $this->work->members()->where('member.public_id', $attr->membership_public_id)->first();
        }

        return $this->work->members()->where('user.id', $request->user()->id)->first();
    }

    private function leadOwnerPublicId(object $leadRecord): ?string
    {
        if (empty($leadRecord->assignee_id)) {
            return null;
        }
        $pubId = $this->work->members()->where('member.id', $leadRecord->assignee_id)->value('member.public_id');

        return is_string($pubId) && $pubId !== '' ? $pubId : null;
    }

    /** Back to the lead table as the person left it: the same view, filters and page. */
    private function backToLeadList(Request $request, string $notice): RedirectResponse
    {
        $list = route('workspace.leads.index');
        $from = (string) $request->headers->get('referer');

        return redirect()->to(str_starts_with($from, $list.'?') ? $from : $list)->with('status', $notice);
    }

    private function saved(Request $request, string $lead, string $notice): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['saved' => true]);
        }
        if ($request->input('return_to') === 'leads') {
            return $this->backToLeadList($request, $notice);
        }
        if ($request->boolean('from_follow_ups')) {
            return redirect()->route('workspace.follow-ups.index')->with('status', $notice);
        }
        if ($request->boolean('from_todays_work')) {
            return redirect()->route('workspace.work.friendly', ['due' => 'all'])->with('status', $notice);
        }
        if ($request->boolean('from_work')) {
            return redirect()->route('workspace.work.index', ['due' => 'all'])->with('status', $notice);
        }
        $resolved = $this->leads->find($lead);

        return redirect()->route('workspace.leads.show', $resolved->url_reference ?? $resolved->public_id)->with('status', $notice);
    }
}
