<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Crm\ReadyQuestionnaires;
use App\Domain\Crm\WidgetDesigns;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Support\DisplayTime;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class LeadFormController extends Controller
{
    public function __construct(private LeadForms $forms, private LeadFormSchema $schema, private TenantContext $context) {}

    public function index(Request $request): View
    {
        Gate::authorize(Permission::ManageCompany->value);
        $input = $request->validate([
            'kind' => ['nullable', 'in:lead,questionnaire'],
            'status' => ['nullable', 'in:active,archived'],
            'search' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'between:1,10000'],
            'usage' => ['nullable', 'in:lead,site_visit'],
        ]);
        $kind = $input['kind'] ?? 'lead';
        $status = $input['status'] ?? 'active';
        $search = trim((string) ($input['search'] ?? ''));

        $forms = $this->forms->ownedByStatus($status === 'archived')
            ->where('form.kind', $kind)
            ->when(($input['usage'] ?? '') !== '' && $kind === 'questionnaire', fn ($query) => $query->where($input['usage'] === 'lead' ? 'form.questionnaire_for_leads' : 'form.questionnaire_for_site_visits', true))
            ->when($search !== '', fn ($q) => $q->where('version.title', 'like', '%'.addcslashes($search, '\\%_').'%'))
            ->when($kind === 'questionnaire', ReadyQuestionnaires::first(...))
            ->latest('form.id')
            ->paginate(PerPage::resolve(20, $request))
            ->withQueryString();

        $tenantId = $this->context->id();
        $activeCount = DB::table('lead_forms')->where('tenant_id', $tenantId)->where('kind', $kind)->whereNull('archived_at')
            ->when(($input['usage'] ?? '') !== '' && $kind === 'questionnaire', fn ($query) => $query->where($input['usage'] === 'lead' ? 'questionnaire_for_leads' : 'questionnaire_for_site_visits', true))->count();
        $answers = DB::table('lead_form_responses as r')
            ->join('lead_form_versions as rv', fn ($j) => $j->on('rv.id', '=', 'r.version_id')->on('rv.tenant_id', '=', 'r.tenant_id'))
            ->join('lead_forms as f', fn ($j) => $j->on('f.id', '=', 'rv.form_id')->on('f.tenant_id', '=', 'r.tenant_id'))
            ->where('r.tenant_id', $tenantId)
            ->where('f.kind', $kind)
            ->when(($input['usage'] ?? '') !== '' && $kind === 'questionnaire', fn ($query) => $query->where($input['usage'] === 'lead' ? 'f.questionnaire_for_leads' : 'f.questionnaire_for_site_visits', true))
            ->selectRaw('COUNT(*) AS total, COALESCE(SUM(CASE WHEN r.created_at >= ? THEN 1 ELSE 0 END), 0) AS this_month', [DisplayTime::now()->startOfMonth()->utc()])
            ->first();

        // Ready-made questionnaires nobody has sent yet have no form of their own; they are listed for reading only.
        $unusedReady = $kind === 'questionnaire' && $status === 'active' && $forms->currentPage() === 1 && ($input['usage'] ?? '') !== 'site_visit'
            ? array_filter($this->forms->unusedReadyMade(), fn (array $ready): bool => $search === '' || mb_stripos($ready['title'], $search) !== false) : [];

        return view('workspace.leads.forms', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'forms' => $forms,
            'unusedReady' => $unusedReady,
            'kind' => $kind,
            'status' => $status,
            'search' => $search,
            'activeCount' => $activeCount,
            'formLeadsCount' => (int) $answers->total,
            'formLeadsThisMonth' => (int) $answers->this_month,
            'canPublish' => $this->canPublish($request),
            'usage' => $input['usage'] ?? '',
        ]);
    }

    public function questionnaires(Request $request): View
    {
        $request->merge(['kind' => 'questionnaire']);

        return $this->index($request);
    }

    public function archivedLeads(Request $request): View
    {
        $request->merge(['kind' => 'lead', 'status' => 'archived']);

        return $this->index($request);
    }

    public function archivedQuestionnaires(Request $request): View
    {
        $request->merge(['kind' => 'questionnaire', 'status' => 'archived']);

        return $this->index($request);
    }

    public function edit(Request $request, string $form): View
    {
        Gate::authorize(Permission::ManageCompany->value);
        $record = FriendlyUrl::where($this->forms->owned(), $form, 'form')->firstOrFail();

        return view('workspace.leads.form-edit', ['panel' => Panel::Workspace, 'account' => $request->user(), 'form' => $record,
            'definition' => $this->definition($record), 'canPublish' => $this->canPublish($request)]);
    }

    public function editDrawer(Request $request, string $form): View
    {
        Gate::authorize(Permission::EditLeads->value);
        abort_unless($this->canPublish($request), 403);
        $record = FriendlyUrl::where($this->forms->owned(), $form, 'form')->firstOrFail();

        return view('workspace.leads.form-edit-drawer', [
            'form' => $record,
            'definition' => $this->definition($record),
            'canPublish' => true,
        ]);
    }

    private function definition(object $form): string
    {
        return LeadFormSchema::definition(
            json_decode((string) $form->fields, true, flags: JSON_THROW_ON_ERROR),
            json_decode((string) ($form->appearance ?? '[]'), true, flags: JSON_THROW_ON_ERROR) ?? [],
        );
    }

    public function publish(Request $request, ?string $form = null): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        abort_unless($this->canPublish($request), 403);
        $data = $request->validate([
            'kind' => ['required', 'in:lead,questionnaire'], 'title' => ['required', 'string', 'max:100'],
            'definition' => ['required_without:template', 'nullable', 'string', 'max:6000'],
            'template' => ['nullable', 'in:brief'], 'origins' => ['nullable', 'string', 'max:3000'],
            'theme' => ['required', 'in:orange,light'], 'pixel_id' => ['nullable', 'regex:/\A[0-9]{6,24}\z/'],
            'slug' => ['nullable', 'string', 'max:48', 'regex:/\A[a-z0-9-]*\z/'],
            'service' => ['nullable', 'string', 'max:60'],
            'button' => ['nullable', 'string', 'max:60'],
            'intro' => ['nullable', 'string', 'max:240'],
            'success' => ['nullable', 'string', 'max:240'],
            'layout' => ['nullable', Rule::in(WidgetDesigns::acceptedInputKeys())],
            'design' => ['nullable', Rule::in(WidgetDesigns::acceptedInputKeys())],
            'trigger_mode' => ['nullable', 'in:button,floating,timer'],
            'trigger_label' => ['nullable', 'string', 'max:60'],
            'font' => ['nullable', 'in:outfit,system'],
            'accent' => ['nullable', 'in:orange,navy,emerald,indigo'],
            'form_type' => ['nullable', 'in:single,wizard'],
            'contact_step' => ['nullable', 'string', 'max:60'],
            'from_directory' => ['nullable', 'boolean'],
            'revision' => ['required', 'integer', 'between:0,65535'], 'tenant_id' => ['prohibited'],
            'questionnaire_for_leads' => ['nullable', 'boolean'], 'questionnaire_for_site_visits' => ['nullable', 'boolean'],
            'questionnaire_usage' => ['nullable', 'in:lead,site_visit,both'],
        ]);

        if ($data['kind'] === 'questionnaire' && isset($data['questionnaire_usage'])) {
            $data['questionnaire_for_leads'] = in_array($data['questionnaire_usage'], ['lead', 'both'], true);
            $data['questionnaire_for_site_visits'] = in_array($data['questionnaire_usage'], ['site_visit', 'both'], true);
        }

        $definition = $data['definition'] ?? LeadFormSchema::BRIEF;
        $fields = $this->schema->fields($definition);
        $existingRecord = $form === null ? null : FriendlyUrl::where($this->forms->owned(), $form, 'form')->first();
        $existing = $existingRecord?->appearance ? json_decode((string) $existingRecord->appearance, true, flags: JSON_THROW_ON_ERROR) : [];
        $appearance = null;
        $designMeta = null;
        if (array_intersect(array_keys($data), ['slug', 'service', 'button', 'intro', 'success', 'layout', 'design', 'trigger_mode', 'trigger_label', 'font', 'accent']) !== []) {
            $pickedDesign = $data['design'] ?? (isset($data['layout']) && array_key_exists($data['layout'], WidgetDesigns::all()) ? $data['layout'] : ($existing['design'] ?? null));
            $designMeta = is_string($pickedDesign) && array_key_exists($pickedDesign, WidgetDesigns::all()) ? WidgetDesigns::all()[$pickedDesign] : null;
            $appearance = array_replace($existing, array_filter([
                'slug' => isset($data['slug']) && $data['slug'] !== '' ? $data['slug'] : ($existing['slug'] ?? Str::slug($data['title'])),
                'service' => $data['service'] ?? null,
                'button' => $data['button'] ?? null,
                'intro' => $data['intro'] ?? null,
                'success' => $data['success'] ?? null,
                'design' => $pickedDesign !== null ? WidgetDesigns::resolve($pickedDesign) : null,
                'layout' => $designMeta['layout'] ?? ($data['layout'] ?? null),
                'font' => $data['font'] ?? null,
                'accent' => $data['accent'] ?? ($designMeta['accent'] ?? null),
                'trigger_mode' => $data['trigger_mode'] ?? null,
                'trigger_label' => $data['trigger_label'] ?? null,
            ], fn ($v) => $v !== null));
        }

        if ($data['kind'] === 'lead') {
            // The keys of the fields follow their order, so the steps are read again with every version.
            $steps = $this->schema->steps($definition);
            $type = $data['form_type'] ?? $existing['type'] ?? null;
            if ($type !== null || $steps !== []) {
                $type ??= 'wizard';
                $appearance = array_replace($appearance ?? $existing, [
                    'type' => $type,
                    'steps' => $type === 'wizard' && $steps === [] ? LeadFormSchema::automaticSteps($fields) : $steps,
                ], isset($data['contact_step']) ? ['contact_step' => $data['contact_step']] : []);
            }
        }

        $effectiveTheme = (isset($data['design']) && $designMeta !== null) ? $designMeta['theme'] : $data['theme'];
        $effectiveOrigins = $data['kind'] !== 'lead'
            ? []
            : (array_key_exists('origins', $data)
                ? $this->schema->origins($data['origins'])
                : ($existingRecord !== null ? json_decode((string) $existingRecord->origins, true, flags: JSON_THROW_ON_ERROR) : []));
        $effectivePixelId = $data['kind'] !== 'lead'
            ? null
            : (array_key_exists('pixel_id', $data) ? $data['pixel_id'] : $existingRecord?->pixel_id);

        $payload = [
            'kind' => $data['kind'], 'title' => $data['title'], 'fields' => $fields,
            'theme' => $effectiveTheme, 'origins' => $effectiveOrigins,
            'pixel_id' => $effectivePixelId,
        ];
        if ($appearance !== null) {
            $payload['appearance'] = $appearance;
        }
        foreach (['questionnaire_for_leads', 'questionnaire_for_site_visits'] as $usageField) {
            if (array_key_exists($usageField, $data)) {
                $payload[$usageField] = (bool) $data[$usageField];
            }
        }
        $record = $this->forms->publish($payload, $form, (int) $data['revision']);
        if ($request->expectsJson()) {
            return response()->json(['data' => ['id' => $record->public_id, 'revision' => $record->revision]]);
        }
        if ($request->boolean('from_directory')) {
            return ($data['kind'] === 'questionnaire'
                ? redirect()->route('workspace.questionnaires.index')
                : redirect()->route('workspace.lead-forms.index'))
                ->with('status', 'Form saved and published.');
        }

        $friendlyId = FriendlyUrl::id($record->public_id, $record->title);

        return redirect()->route($record->kind === 'questionnaire' ? 'workspace.questionnaires.edit' : 'workspace.lead-forms.edit', $friendlyId)->with('status', 'Form version published.');
    }

    public function duplicate(Request $request, string $form): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        abort_unless($this->canPublish($request), 403);
        $source = FriendlyUrl::where($this->forms->owned(), $form, 'form')->firstOrFail();
        $copyTitle = mb_substr($source->title, 0, 92).' (Copy)';
        $record = $this->forms->publish([
            'kind' => $source->kind,
            'questionnaire_for_leads' => (bool) $source->questionnaire_for_leads,
            'questionnaire_for_site_visits' => (bool) $source->questionnaire_for_site_visits,
            'title' => $copyTitle,
            'fields' => json_decode($source->fields, true, flags: JSON_THROW_ON_ERROR),
            'theme' => $source->theme,
            'origins' => json_decode($source->origins, true, flags: JSON_THROW_ON_ERROR),
            'pixel_id' => $source->pixel_id,
            'appearance' => $source->appearance === null ? [] : json_decode($source->appearance, true, flags: JSON_THROW_ON_ERROR),
        ], null, 0);

        if ($request->expectsJson()) {
            return response()->json(['data' => ['id' => $record->public_id, 'revision' => $record->revision]], 201);
        }

        $friendlyId = FriendlyUrl::id($record->public_id, $record->title);

        return redirect()->route($record->kind === 'questionnaire' ? 'workspace.questionnaires.edit' : 'workspace.lead-forms.edit', $friendlyId)->with('status', 'Form duplicated.');
    }

    public function archive(Request $request, string $form): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        abort_unless($this->canPublish($request), 403);
        $kind = $this->forms->setArchived($form, true);

        // Back to the list the form was archived from: a call questionnaire is not on the website-forms list.
        return $request->expectsJson()
            ? response()->json(['archived' => true])
            : ($kind === 'questionnaire' ? redirect()->route('workspace.questionnaires.archived') : redirect()->route('workspace.lead-forms.index', ['status' => 'archived']))
                ->with('status', 'Form archived.');
    }

    public function restore(Request $request, string $form): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        abort_unless($this->canPublish($request), 403);
        $kind = $this->forms->setArchived($form, false);

        return $request->expectsJson()
            ? response()->json(['restored' => true])
            : redirect()->route($kind === 'questionnaire' ? 'workspace.questionnaires.index' : 'workspace.lead-forms.index')->with('status', 'Form restored.');
    }

    public function bulk(Request $request): RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        abort_unless($this->canPublish($request), 403);
        $data = $request->validate([
            'kind' => ['nullable', 'in:lead,questionnaire'],
            'action' => ['required', 'in:archive,restore'],
            'forms' => ['required', 'array', 'min:1', 'max:50'],
            'forms.*' => ['required', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
        ]);
        foreach ($data['forms'] as $publicId) {
            $this->forms->setArchived($publicId, $data['action'] === 'archive');
        }

        return redirect()
            ->route('workspace.lead-forms.index', array_filter([
                'kind' => $data['kind'] ?? null,
                'status' => $data['action'] === 'archive' ? 'archived' : 'active',
            ]))
            ->with('status', count($data['forms']).' form(s) updated.');
    }

    public function share(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $leadRow = app(LeadDirectory::class)->find($lead);
        $this->authorizeLeadAccess($request, $leadRow);
        $input = $request->validate(['form' => ['required', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/']]);
        $form = $this->forms->readyMade($input['form'])
            ?? FriendlyUrl::where($this->forms->owned(), $input['form'], 'form')->where('form.kind', 'questionnaire')->where('form.questionnaire_for_leads', true)->firstOrFail();
        $url = $this->forms->share($lead, $form, $request->user()->id);

        return $request->expectsJson() ? response()->json(['url' => $url], 201)
            : redirect()->route('workspace.leads.requirements', $leadRow->url_reference ?? $leadRow->public_id)->with('questionnaire_url', $url);
    }

    public function revoke(Request $request, LeadDirectory $leads, string $lead, string $share): RedirectResponse
    {
        Gate::authorize(Permission::EditLeads->value);
        $leadRow = $leads->find($lead);
        $this->authorizeLeadAccess($request, $leadRow);
        $this->forms->revoke($lead, $share, $request->user()->id);

        // Whoever revoked it from the list on the Requirements tab stays there.
        $page = str_ends_with((string) parse_url((string) $request->headers->get('referer'), PHP_URL_PATH), '/requirements') ? 'requirements' : 'show';

        return redirect()->route('workspace.leads.'.$page, FriendlyUrl::isRawUlid($lead) ? $lead : ($leadRow->url_reference ?? $leadRow->public_id))->with('status', 'Questionnaire link revoked.');
    }

    private function authorizeLeadAccess(Request $request, object $lead): void
    {
        if (Gate::allows(Permission::ViewAllLeads->value)) {
            return;
        }
        $active = $request->attributes->get('membership');
        $memberId = isset($active->membership_id)
            ? (int) $active->membership_id
            : (isset($active->id) ? (int) $active->id : 0);
        abort_unless($memberId > 0 && (int) ($lead->assignee_id ?? 0) === $memberId, 403, 'You can only access leads assigned to you.');
    }

    private function canPublish(Request $request): bool
    {
        // The same people who may open the forms pages (company.manage). A Manager cannot open them, so a direct
        // request must not let one publish, copy, archive or restore a form either.
        $membership = $request->attributes->get('membership');
        if ($membership !== null && isset($membership->role)) {
            return Permission::ManageCompany->allowedForMembership($membership);
        }

        return Gate::allows(Permission::ManageCompany->value);
    }
}
