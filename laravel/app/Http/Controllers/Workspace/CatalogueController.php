<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\Models\BoqSubcategory;
use App\Domain\Boq\Models\BoqUnit;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Http\Controllers\Controller;
use App\Support\ApiPagination;
use App\Support\FriendlyUrl;
use App\Support\GroupedNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CatalogueController extends Controller
{
    public function index(Request $request, BoqCatalogueService $service, BoqWorkspace $workspace, BoqTemplateService $templates): View|JsonResponse
    {
        Gate::authorize(Permission::ViewBoq->value);
        $filters = $request->validate([
            'category' => ['nullable', 'ulid'],
            'subcategory' => ['nullable', 'ulid'],
            'unit' => ['nullable', 'ulid'],
            'status' => ['nullable', Rule::in(['active', 'archived'])],
            'search' => ['nullable', 'string', 'max:80'],
        ]);

        $json = $request->routeIs('workspace.api.*') || $request->expectsJson();
        $items = $service->listItems($filters, includeVersions: $json);
        $units = $service->listUnits($filters, $json ? 'page' : 'units_page');
        if ($json) {
            return response()->json([
                'items' => $items->items(),
                'units' => $units->items(),
                'pagination' => ['items' => ApiPagination::from($items), 'units' => ApiPagination::from($units)],
            ]);
        }

        $selection = $request->validate(['scope' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'], 'room' => ['nullable', 'ulid'], 'create' => ['nullable', 'in:1']]);
        $scope = null;
        if (Gate::allows('viewAny', BoqCategory::class)) {
            $activeProject = $request->attributes->get('active_project');
            $scope = isset($selection['scope'])
                ? $workspace->scope($selection['scope'])
                : ($activeProject !== null ? $workspace->activeScope($activeProject->lead_id) : null);
        }
        $rooms = $scope ? $templates->groups($scope->id)->where('type', 'room')->orderBy('position')->limit(100)->get(['public_id', 'name']) : collect();
        $room = isset($selection['room']) ? $rooms->firstWhere('public_id', $selection['room']) : null;
        abort_if(isset($selection['room']) && $room === null, 404);
        $context = array_filter(['scope' => $scope?->public_id, 'room' => $room?->public_id]);

        $categories = BoqCategory::query()->orderBy('name')->get();
        $subcategories = BoqSubcategory::query()->with('category')->orderBy('name')->get();
        $allUnits = BoqUnit::query()->orderBy('code')->get();

        return view('workspace.boq.catalogue', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'items' => $items->appends($context)->withQueryString(),
            'units' => $units->appends($context)->withQueryString(),
            'scope' => $scope,
            'rooms' => $rooms,
            'room' => $room,
            'catalogueContext' => $context,
            'openCreate' => isset($selection['create']),
            'categories' => $categories,
            'subcategories' => $subcategories,
            'allUnits' => $allUnits,
            'filters' => $filters,
            'measurementTypes' => BoqUnit::MEASUREMENT_TYPES,
            'canEdit' => Gate::allows('create', BoqCategory::class),
        ]);
    }

    public function detail(string $item): View
    {
        Gate::authorize(Permission::ViewBoq->value);
        $record = FriendlyUrl::where(BoqCatalogueItem::query()->with(['category', 'subcategory', 'unit', 'currentVersion', 'versions']), $item)
            ->firstOrFail();
        $canEdit = Gate::allows('create', BoqCategory::class);

        return view('workspace.boq.catalogue-detail', [
            'item' => $record, 'v' => $record->currentVersion, 'canEdit' => $canEdit,
            'categories' => $canEdit ? BoqCategory::query()->orderBy('name')->get() : collect(),
            'subcategories' => $canEdit ? BoqSubcategory::query()->with('category')->orderBy('name')->get() : collect(),
            'allUnits' => $canEdit ? BoqUnit::query()->orderBy('code')->get() : collect(),
        ]);
    }

    public function seedUnits(Request $request, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $count = $service->seedDefaultUnits();

        if ($request->routeIs('workspace.api.*') || $request->expectsJson()) {
            return response()->json(['created' => $count], 201);
        }

        return redirect()->route('workspace.catalogue.index')->with('status', $count > 0 ? "{$count} standard units added." : 'Standard units already exist.');
    }

    public function storeUnit(Request $request, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/\A[a-zA-Z0-9._-]{1,20}\z/'],
            'name' => ['required', 'string', 'max:60'],
            'measurement_type' => ['required', Rule::in(BoqUnit::MEASUREMENT_TYPES)],
        ]);

        $unit = $service->createUnit($data);

        if ($request->routeIs('workspace.api.*') || $request->expectsJson()) {
            return response()->json(['unit' => $unit], 201);
        }

        return redirect()->route('workspace.catalogue.index')->with('status', 'Unit created.');
    }

    public function updateUnit(Request $request, string $unit, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $record = BoqUnit::query()->where('public_id', $unit)->firstOrFail();
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/\A[a-zA-Z0-9._-]{1,20}\z/'],
            'name' => ['required', 'string', 'max:60'],
            'measurement_type' => ['required', Rule::in(BoqUnit::MEASUREMENT_TYPES)],
            'status' => ['nullable', Rule::in(['active', 'archived'])],
            'revision' => ['required', 'integer', 'min:1'],
        ]);

        $updated = $service->updateUnit($record, $data, (int) $data['revision']);

        if ($request->routeIs('workspace.api.*') || $request->expectsJson()) {
            return response()->json(['unit' => $updated]);
        }

        return redirect()->route('workspace.catalogue.index')->with('status', 'Unit updated.');
    }

    public function storeItem(Request $request, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $request->merge(GroupedNumber::in($request->only(['material_rate', 'labour_rate']), ['material_rate', 'labour_rate']));
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/\A[a-zA-Z0-9._-]{1,40}\z/'],
            'name' => ['required', 'string', 'max:140'],
            'specification' => ['nullable', 'string', 'max:1000'],
            'category' => ['required', 'ulid'],
            'subcategory' => ['nullable', 'ulid'],
            'unit' => ['required', 'ulid'],
            'material_rate' => ['required', 'string', 'regex:'.PlanPrice::PATTERN],
            'labour_rate' => ['required', 'string', 'regex:'.PlanPrice::PATTERN],
            'default_waste_pct' => ['nullable', 'numeric', 'between:0,50'],
        ]);

        $item = $service->createItem($request->user(), $data);

        if ($request->routeIs('workspace.api.*') || $request->expectsJson()) {
            return response()->json(['item' => $item], 201);
        }

        return redirect()->route('workspace.catalogue.index')->with('status', 'Rate catalogue item created (v1).');
    }

    public function updateItem(Request $request, string $item, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $record = FriendlyUrl::where(BoqCatalogueItem::query(), $item)->firstOrFail();
        $request->merge(GroupedNumber::in($request->only(['material_rate', 'labour_rate']), ['material_rate', 'labour_rate']));
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/\A[a-zA-Z0-9._-]{1,40}\z/'],
            'name' => ['required', 'string', 'max:140'],
            'specification' => ['nullable', 'string', 'max:1000'],
            'category' => ['required', 'ulid'],
            'subcategory' => ['nullable', 'ulid'],
            'unit' => ['required', 'ulid'],
            'material_rate' => ['required', 'string', 'regex:'.PlanPrice::PATTERN],
            'labour_rate' => ['required', 'string', 'regex:'.PlanPrice::PATTERN],
            'default_waste_pct' => ['nullable', 'numeric', 'between:0,50'],
            'status' => ['nullable', Rule::in(['active', 'archived'])],
            'revision' => ['required', 'integer', 'min:1'],
        ]);

        $updated = $service->updateItem($request->user(), $record, $data, (int) $data['revision']);

        if ($request->routeIs('workspace.api.*') || $request->expectsJson()) {
            return response()->json(['item' => $updated]);
        }

        return redirect()->route('workspace.catalogue.index')->with('status', 'Rate catalogue item updated (new immutable rate version saved).');
    }

    public function sampleCsv(): StreamedResponse
    {
        Gate::authorize(Permission::ViewBoq->value);

        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['code', 'name', 'category', 'subcategory', 'unit', 'material_rate', 'labour_rate', 'wastage_percent', 'specification'], ',', '"', '');
            fputcsv($out, ['MOD-101', 'Modular Base Cabinet (18mm BWP Ply + Laminate)', 'Modular Cabinets & Countertops', 'Base & Overhead Cabinets', 'sqft', '1280.00', '270.00', '5', '18mm BWP marine plywood carcass, 1mm laminate shutters, and soft-close hinges.'], ',', '"', '');
            fputcsv($out, ['WRD-101', 'Full-Height Hinged Wardrobe (Laminate Finish)', 'Wardrobes & Custom Storage', 'Hinged & Sliding Wardrobes', 'sqft', '1150.00', '240.00', '5', '18mm HDHMR/plywood wardrobe with drawers, shelves, hanging rod, and laminate finish.'], ',', '"', '');
            fputcsv($out, ['CLG-101', 'Gypsum False Ceiling with Cove Pelmet', 'False Ceiling & Drywall', 'Gypsum & Cove False Ceiling', 'sqft', '82.00', '48.00', '5', 'Saint-Gobain GI framework with 12.5mm gypsum board, jointing tape, and cove.'], ',', '"', '');
            fclose($out);
        }, 'atelier-rate-catalogue-sample.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function importCsv(Request $request, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        // A file with nothing in it has no type to check: the type rule would answer it with a file-type message.
        $upload = $request->file('csv_file');
        if ($upload instanceof UploadedFile && $upload->isValid() && $upload->getSize() === 0) {
            throw ValidationException::withMessages(['csv_file' => BoqCatalogueService::EMPTY_CSV]);
        }
        $validated = $request->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ]);

        $summary = $service->importCsv($request->user(), $validated['csv_file']);

        if ($request->expectsJson()) {
            return response()->json($summary, 201);
        }

        $parts = [];
        if ($summary['created'] > 0) {
            $parts[] = "{$summary['created']} new ".($summary['created'] === 1 ? 'item' : 'items').' created';
        }
        if ($summary['updated'] > 0) {
            $parts[] = "{$summary['updated']} existing ".($summary['updated'] === 1 ? 'item' : 'items').' updated';
        }

        // A sheet imported a second time changes nothing: say so instead of ending the sentence on a colon.
        return redirect()->route('workspace.catalogue.index')
            ->with('status', $parts === []
                ? 'CSV import complete: nothing changed, every row already matches the rate catalogue.'
                : 'CSV import complete: '.implode(', ', $parts).'.');
    }
}
