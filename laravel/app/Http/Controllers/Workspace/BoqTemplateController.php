<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqLineEditor;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspace\BoqTemplateRequest;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BoqTemplateController extends Controller
{
    public function __construct(private BoqTemplateService $templates, private TenantContext $context) {}

    public function index(Request $request): View|JsonResponse
    {
        Gate::authorize('viewAny', BoqCategory::class);
        $filter = $request->validate(['kind' => ['nullable', 'in:template,scope'], 'type' => ['nullable', 'in:project,room,work'], 'status' => ['nullable', 'in:active,archived'],
            'search' => ['nullable', 'string', 'max:80'], 'page' => ['nullable', 'integer', 'between:1,10000']]);
        $query = $this->templates->documents();
        if (! $request->expectsJson() && ! $request->routeIs('workspace.api.*')) {
            $filter += ['kind' => 'template', 'status' => 'active'];
        }
        foreach (['kind', 'type', 'status'] as $field) {
            if (! empty($filter[$field])) {
                $query->where($field, $filter[$field]);
            }
        }
        if (! empty($filter['search'])) {
            $query->where('name', 'like', strtr($filter['search'], ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']).'%');
        }
        $tenantId = $this->context->id();
        $documents = $query
            ->select(['boq_templates.*'])
            ->selectSub(
                DB::table('boq_template_groups')
                    ->whereColumn('boq_template_groups.template_id', 'boq_templates.id')
                    ->where('boq_template_groups.tenant_id', $tenantId)
                    ->where('boq_template_groups.type', 'room')
                    ->selectRaw('COUNT(*)'),
                'rooms_count'
            )
            ->selectSub(DB::table('boq_template_groups')->whereColumn('boq_template_groups.template_id', 'boq_templates.id')->where('boq_template_groups.tenant_id', $tenantId)->where('boq_template_groups.type', 'work')->selectRaw('COUNT(*)'), 'groups_count')
            ->selectSub(
                DB::table('boq_template_lines')
                    ->whereColumn('boq_template_lines.template_id', 'boq_templates.id')
                    ->where('boq_template_lines.tenant_id', $tenantId)
                    ->whereNull('boq_template_lines.archived_at')
                    ->selectRaw('COUNT(*)'),
                'items_count'
            )
            ->orderByDesc('id')
            ->paginate(PerPage::resolve(25, $request))
            ->withQueryString();
        if ($request->expectsJson() || $request->routeIs('workspace.api.*')) {
            $documents->through(fn ($row) => $this->publicDocument($row));

            return response()->json(['documents' => $documents]);
        }

        return view('workspace.boq.templates', $this->viewData($request) + ['documents' => $documents, 'filters' => $filter,
            'counts' => $this->templates->documents()->where('kind', 'template')->where('status', 'active')->selectRaw('type, COUNT(*) as total')->groupBy('type')->pluck('total', 'type'),
            'sources' => $this->templates->documents()->where('kind', 'scope')->where('status', 'active')->orderBy('name')->limit(100)->get(),
        ]);
    }

    public function show(Request $request, string $template): View|JsonResponse
    {
        Gate::authorize('viewAny', BoqCategory::class);
        $document = $this->templates->document($template);
        $groups = $this->templates->orderedGroups($document->id);
        $lines = $this->templates->lines($document->id)->join('boq_catalogue_item_versions as v', function ($join) {
            $join->on('v.id', '=', 'boq_template_lines.catalogue_version_id')->on('v.tenant_id', '=', 'boq_template_lines.tenant_id');
        })->join('boq_units as unit', function ($join) {
            $join->on('unit.id', '=', 'v.unit_id')->on('unit.tenant_id', '=', 'v.tenant_id');
        })->orderBy('boq_template_lines.position')->orderBy('boq_template_lines.id')->get([
            'boq_template_lines.public_id', 'boq_template_lines.group_id', 'boq_template_lines.quantity', 'boq_template_lines.position', 'boq_template_lines.details',
            'v.public_id as catalogue_version', 'v.name', 'v.version', 'v.material_rate_minor', 'v.labour_rate_minor', 'unit.code as unit_code',
        ]);
        if ($request->expectsJson() || $request->routeIs('workspace.api.*')) {
            $byId = $groups->keyBy('id');
            $publicGroups = [];
            foreach ($groups as $group) {
                $publicGroups[] = ['public_id' => $group->public_id, 'name' => $group->name, 'type' => $group->type,
                    'parent' => $byId->get($group->parent_id)?->public_id, 'position' => $group->position, 'depth' => $group->depth];
            }
            $publicLines = [];
            foreach ($lines as $line) {
                $details = json_decode($line->details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $publicLines[] = ['public_id' => $line->public_id, 'group' => $byId->get($line->group_id)?->public_id,
                    'name' => $line->name, 'quantity' => $line->quantity, 'position' => $line->position, 'catalogue_version' => $line->catalogue_version,
                    'version' => $line->version, 'material_rate_minor' => $details['material_rate_minor'] ?? $line->material_rate_minor,
                    'labour_rate_minor' => $details['labour_rate_minor'] ?? $line->labour_rate_minor, 'markup_percent' => $details['markup_percent'] ?? '0'];
            }

            return response()->json(['document' => $this->publicDocument($document),
                'groups' => $publicGroups, 'lines' => $publicLines,
            ]);
        }

        $selected = $request->validate(['room' => ['nullable', 'ulid']])['room'] ?? null;
        $rooms = $groups->whereNull('parent_id');
        $room = $selected === null ? $rooms->first() : $rooms->firstWhere('public_id', $selected);
        abort_if($selected !== null && $room === null, 404);
        $roomGroups = $room === null ? collect() : $this->templates->orderedGroups($document->id, $room->id);
        $roomLines = $lines->whereIn('group_id', $roomGroups->pluck('id'));

        return view('workspace.boq.template', $this->viewData($request) + compact('document', 'groups', 'lines', 'rooms', 'room', 'roomGroups', 'roomLines') + [
            'workTemplates' => $this->templates->documents()->where('kind', 'template')->where('type', 'work')->where('status', 'active')->where('publication_status', 'published')->where('id', '!=', $document->id)->orderBy('name')->limit(100)->get(),
            'targets' => $this->templates->documents()->where('kind', 'scope')->where('status', 'active')->orderBy('name')->limit(100)->get(),
            'versions' => DB::table('boq_catalogue_item_versions as v')->join('boq_catalogue_items as i', function ($join) {
                $join->on('i.current_version_id', '=', 'v.id')->on('i.tenant_id', '=', 'v.tenant_id');
            })->where('v.tenant_id', $this->context->id())->where('i.status', 'active')->orderBy('v.name')->limit(100)->get(['v.public_id', 'v.name', 'v.version']),
        ]);
    }

    public function store(BoqTemplateRequest $request, ?string $template = null, string $operation = 'create'): JsonResponse|RedirectResponse
    {
        if ($template !== null && $request->filled('editor_room')) {
            $source = $this->templates->document($template);
            $this->templates->groups($source->id)->whereNull('parent_id')->where('public_id', $request->validated('editor_room'))->firstOrFail();
        }
        $isApi = $request->expectsJson() || $request->routeIs('workspace.api.*');
        // Copying items and pricing them is one step: if pricing fails, nothing is left half added.
        $result = DB::transaction(function () use ($request, $operation, $template, $isApi): array {
            $result = $this->templates->mutateFor($request->user(), $operation, $request->validated(), $template);
            if (! $isApi) {
                try {
                    $this->priceNewLines($request, $operation, $result);
                } catch (\DomainException|\InvalidArgumentException $error) {
                    throw ValidationException::withMessages(['boq' => 'Nothing was added because the items could not be priced. '.$error->getMessage()]);
                }
            }

            return $result;
        });
        if ($isApi) {
            return response()->json($result, $operation === 'create' || $operation === 'clone' ? 201 : 200);
        }

        if ($operation === 'update' && $request->validated('status') === 'archived') {
            return redirect()->route('workspace.boq-templates.index')->with('status', 'Template removed from the library. Existing copies are preserved.');
        }

        if ($operation === 'line' && $request->boolean('catalogue')) {
            $scope = $this->templates->document($result['document']);
            $room = $this->templates->groups($scope->id)->where('type', 'room')->where('public_id', $request->validated('group'))->value('public_id');
            if ($scope->kind === 'scope' && $room !== null) {
                $catalogueRoute = $request->boolean('from_rate_catalogue') ? 'workspace.catalogue.index' : 'workspace.catalogue.legacy.index';

                return redirect()->route($catalogueRoute, ['scope' => $template, 'room' => $room])->with('status', 'Item added and calculated in room.');
            }
        }
        if ($request->boolean('builder') && in_array($operation, ['group', 'line', 'move', 'remove-group', 'clone-group', 'apply'], true)
            && $this->templates->document($result['document'])->kind === 'scope') {
            if ($operation === 'line' && $request->boolean('measure')) {
                return redirect()->route('workspace.calculations.show', [$result['document'], $result['line']])->with('status', 'Item added. Save its measurement and costing.');
            }
            $statusMessage = match ($operation) {
                'group' => 'Room added to BOQ.',
                'move' => 'Room renamed.',
                'remove-group' => 'Room deleted from BOQ.',
                'clone-group' => 'Room duplicated in BOQ.',
                'apply' => 'BOQ template applied and items calculated.',
                default => 'BOQ updated.',
            };

            return redirect()->route('workspace.boq.show', FriendlyUrl::of('boq_templates', $result['document']))->with('status', $statusMessage);
        }

        $selection = $result['document'] === $template && ! in_array($operation, ['remove-group', 'move'], true) ? $request->validated('editor_room') : null;

        return redirect()->route('workspace.boq-templates.show', ['template' => $result['document'], 'room' => $selection])->with('status', 'Scope saved. Copies keep their selected catalogue rate versions.');
    }

    /**
     * Price what the request just added to a lead BOQ: the catalogue item, or every item of a
     * duplicated room or applied template.
     *
     * @param  array<string, mixed>  $result
     */
    private function priceNewLines(BoqTemplateRequest $request, string $operation, array $result): void
    {
        $scope = $this->templates->document($result['document']);
        if ($scope->kind !== 'scope') {
            return;
        }
        $lines = [];
        if ($operation === 'line' && $request->boolean('catalogue') && isset($result['line'])) {
            $lines = [$result['line']];
        } elseif ($request->boolean('builder') && in_array($operation, ['apply', 'clone-group'], true)) {
            $lines = $this->templates->lines($scope->id)->where('included', true)->whereNull('current_calculation_id')->pluck('public_id')->all();
        }
        foreach ($lines as $linePublicId) {
            app(BoqLineEditor::class)->saveInline($request->user(), $this->templates->document($result['document']), [
                'line' => $linePublicId,
                'request_key' => (string) Str::uuid(),
            ]);
        }
    }

    private function viewData(Request $request): array
    {
        return ['panel' => Panel::Workspace, 'account' => $request->user(), 'canEdit' => Gate::allows('create', BoqCategory::class)];
    }

    private function publicDocument(object $document): array
    {
        return ['public_id' => $document->public_id, 'name' => $document->name, 'kind' => $document->kind,
            'type' => $document->type, 'status' => $document->status, 'revision' => $document->revision,
            'description' => $document->description, 'property_type' => $document->property_type, 'publication_status' => $document->publication_status];
    }
}
