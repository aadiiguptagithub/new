<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\Models\BoqSubcategory;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Http\Controllers\Controller;
use App\Support\ApiPagination;
use App\Support\FriendlyUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TaxonomyController extends Controller
{
    public function index(Request $request, BoqCatalogueService $service): View|JsonResponse
    {
        Gate::authorize(Permission::ViewBoq->value);
        $filters = $request->validate([
            'category' => ['nullable', 'ulid'],
            'status' => ['nullable', Rule::in(['active', 'archived'])],
            'search' => ['nullable', 'string', 'max:80'],
        ]);

        $json = $request->routeIs('workspace.api.*') || $request->expectsJson();
        $categories = $service->listCategories($filters, $json ? 'page' : 'categories_page');
        $subcategories = $service->listSubcategories($filters, $json ? 'page' : 'subcategories_page');

        if ($json) {
            return response()->json([
                'categories' => $categories->items(),
                'subcategories' => $subcategories->items(),
                'pagination' => ['categories' => ApiPagination::from($categories), 'subcategories' => ApiPagination::from($subcategories)],
            ]);
        }

        $allCategories = BoqCategory::query()->orderBy('name')->get(['id', 'public_id', 'name', 'status']);
        $totalCategories = $allCategories->count();
        $activeCategories = $allCategories->where('status', 'active')->count();
        $totalSubcategories = BoqSubcategory::query()->count();
        $classifiedItemsCount = BoqCatalogueItem::query()->count();

        return view('workspace.boq.taxonomy', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'categories' => $categories,
            'subcategories' => $subcategories,
            'allCategories' => $allCategories,
            'totalCategories' => $totalCategories,
            'activeCategories' => $activeCategories,
            'totalSubcategories' => $totalSubcategories,
            'classifiedItemsCount' => $classifiedItemsCount,
            'filters' => $filters,
            'canEdit' => Gate::allows('create', BoqCategory::class),
        ]);
    }

    public function storeCategory(Request $request, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'trade' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:320'],
        ]);

        $category = $service->createCategory($data);

        if ($request->routeIs('workspace.api.*') || $request->expectsJson()) {
            return response()->json(['category' => $category], 201);
        }

        return redirect()->route('workspace.taxonomy.index')->with('status', 'Category created.');
    }

    public function updateCategory(Request $request, string $category, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $record = $this->findCategory($category);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'trade' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:320'],
            'status' => ['nullable', Rule::in(['active', 'archived'])],
            'revision' => ['required', 'integer', 'min:1'],
        ]);

        $updated = $service->updateCategory($record, $data, (int) $data['revision']);

        if ($request->routeIs('workspace.api.*') || $request->expectsJson()) {
            return response()->json(['category' => $updated]);
        }

        return redirect()->route('workspace.taxonomy.index')->with('status', 'Category updated.');
    }

    public function destroyCategory(Request $request, string $category, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $record = $this->findCategory($category);
        $data = $request->validate([
            'reassign_category' => ['nullable', 'ulid'],
        ]);

        $service->deleteCategory($record, $data['reassign_category'] ?? null);

        if ($request->routeIs('workspace.api.*') || $request->expectsJson()) {
            return response()->json(['deleted' => true]);
        }

        return redirect()->route('workspace.taxonomy.index')->with('status', 'Category deleted.');
    }

    public function storeSubcategory(Request $request, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $data = $request->validate([
            'category' => ['required', 'ulid'],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:320'],
        ]);

        $subcategory = $service->createSubcategory($data);

        if ($request->routeIs('workspace.api.*') || $request->expectsJson()) {
            return response()->json(['subcategory' => $subcategory], 201);
        }

        return redirect()->route('workspace.taxonomy.index')->with('status', 'Subcategory created.');
    }

    public function updateSubcategory(Request $request, string $subcategory, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $record = $this->findSubcategory($subcategory);
        $data = $request->validate([
            'category' => ['required', 'ulid'],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:320'],
            'status' => ['nullable', Rule::in(['active', 'archived'])],
            'revision' => ['required', 'integer', 'min:1'],
        ]);

        $updated = $service->updateSubcategory($record, $data, (int) $data['revision']);

        if ($request->routeIs('workspace.api.*') || $request->expectsJson()) {
            return response()->json(['subcategory' => $updated]);
        }

        return redirect()->route('workspace.taxonomy.index')->with('status', 'Subcategory updated.');
    }

    public function destroySubcategory(Request $request, string $subcategory, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $record = $this->findSubcategory($subcategory);

        $service->deleteSubcategory($record);

        if ($request->routeIs('workspace.api.*') || $request->expectsJson()) {
            return response()->json(['deleted' => true]);
        }

        return redirect()->route('workspace.taxonomy.index')->with('status', 'Subcategory deleted.');
    }

    public function seedDefaults(Request $request, BoqCatalogueService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::EditBoq->value);
        $counts = $service->seedStandardTaxonomy();

        if ($request->routeIs('workspace.api.*') || $request->expectsJson()) {
            return response()->json($counts);
        }

        return redirect()->route('workspace.taxonomy.index')
            ->with('status', 'Standard interior categories and subcategories loaded.');
    }

    private function findCategory(string $token): BoqCategory
    {
        $clean = trim($token);
        if (FriendlyUrl::isRawUlid(strtoupper($clean))) {
            return BoqCategory::query()->where('public_id', strtoupper($clean))->firstOrFail();
        }
        $short = FriendlyUrl::extractShortId($clean);
        abort_unless($short !== null, 404);

        return BoqCategory::query()->whereRaw('LOWER(RIGHT(public_id, 12)) = ?', [$short])->firstOrFail();
    }

    private function findSubcategory(string $token): BoqSubcategory
    {
        $clean = trim($token);
        if (FriendlyUrl::isRawUlid(strtoupper($clean))) {
            return BoqSubcategory::query()->where('public_id', strtoupper($clean))->firstOrFail();
        }
        $short = FriendlyUrl::extractShortId($clean);
        abort_unless($short !== null, 404);

        return BoqSubcategory::query()->whereRaw('LOWER(RIGHT(public_id, 12)) = ?', [$short])->firstOrFail();
    }
}
