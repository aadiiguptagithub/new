<?php

namespace App\Domain\Boq;

use App\Domain\Ai\AiRateMark;
use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\Models\BoqCatalogueItemVersion;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\Models\BoqSubcategory;
use App\Domain\Boq\Models\BoqUnit;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\PlanPrice;
use App\Models\User;
use App\Support\PerPage;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BoqCatalogueService
{
    public const DEFAULT_UNITS = [
        ['code' => 'sqft', 'name' => 'Square feet', 'measurement_type' => 'area'],
        ['code' => 'sqm', 'name' => 'Square metres', 'measurement_type' => 'area'],
        ['code' => 'rft', 'name' => 'Running feet', 'measurement_type' => 'length'],
        ['code' => 'nos', 'name' => 'Numbers', 'measurement_type' => 'count'],
        ['code' => 'set', 'name' => 'Set', 'measurement_type' => 'count'],
    ];

    public const V61_STANDARD_UNITS = [
        ['code' => 'sq.ft', 'name' => 'Square feet', 'measurement_type' => 'area'],
        ['code' => 'sq.m', 'name' => 'Square metres', 'measurement_type' => 'area'],
        ['code' => 'r.ft', 'name' => 'Running feet', 'measurement_type' => 'length'],
        ['code' => 'r.m', 'name' => 'Running metres', 'measurement_type' => 'length'],
        ['code' => 'cu.ft', 'name' => 'Cubic feet', 'measurement_type' => 'volume'],
        ['code' => 'cu.m', 'name' => 'Cubic metres', 'measurement_type' => 'volume'],
        ['code' => 'nos', 'name' => 'Numbers', 'measurement_type' => 'count'],
        ['code' => 'set', 'name' => 'Set', 'measurement_type' => 'count'],
        ['code' => 'point', 'name' => 'Point', 'measurement_type' => 'count'],
        ['code' => 'pair', 'name' => 'Pair', 'measurement_type' => 'count'],
        ['code' => 'sheet', 'name' => 'Sheet', 'measurement_type' => 'count'],
        ['code' => 'box', 'name' => 'Box', 'measurement_type' => 'count'],
        ['code' => 'pack', 'name' => 'Pack', 'measurement_type' => 'count'],
        ['code' => 'roll', 'name' => 'Roll', 'measurement_type' => 'count'],
        ['code' => 'kg', 'name' => 'Kilogram', 'measurement_type' => 'manual'],
        ['code' => 'tonne', 'name' => 'Tonne', 'measurement_type' => 'manual'],
        ['code' => 'litre', 'name' => 'Litre', 'measurement_type' => 'manual'],
        ['code' => 'hour', 'name' => 'Hour', 'measurement_type' => 'manual'],
        ['code' => 'day', 'name' => 'Day', 'measurement_type' => 'manual'],
        ['code' => 'visit', 'name' => 'Site visit', 'measurement_type' => 'count'],
        ['code' => 'lot', 'name' => 'Lot', 'measurement_type' => 'manual'],
        ['code' => 'package', 'name' => 'Package', 'measurement_type' => 'manual'],
        ['code' => 'ls', 'name' => 'Lump sum (LS)', 'measurement_type' => 'manual'],
    ];

    /** Units a BOQ item can use before the studio has added them. */
    public const ITEM_FORM_UNITS = ['sqft', 'sqm', 'rft', 'r.m', 'cu.ft', 'nos', 'lot'];

    /** What an import says about a rate sheet with nothing in it. */
    public const EMPTY_CSV = 'The CSV file is empty or missing a header row.';

    /**
     * @var list<array{name: string, trade: string, description: string, subcategories: list<array{name: string, description: string}>}>
     */
    public const STANDARD_INTERIOR_TAXONOMY = [
        [
            'name' => 'Modular Cabinets & Countertops',
            'trade' => 'Modular Woodwork',
            'description' => 'Carcass modules, shutters, hardware, tall units, and stone countertops for any space.',
            'subcategories' => [
                ['name' => 'Base & Overhead Cabinets', 'description' => 'BWP marine ply carcass, tandem drawers, and shutter finishes.'],
                ['name' => 'Tall Units & Pull-Out Storage', 'description' => 'Full-height appliance units, pull-out organizers, and utility cabinets.'],
                ['name' => 'Stone Countertops & Backsplash', 'description' => 'Quartz, granite, and Nano-white slab supply and dado installation.'],
            ],
        ],
        [
            'name' => 'Wardrobes & Custom Storage',
            'trade' => 'Carpentry & Joinery',
            'description' => 'Hinged/sliding wardrobes, overhead lofts, dressers, consoles, and study joinery.',
            'subcategories' => [
                ['name' => 'Hinged & Sliding Wardrobes', 'description' => 'Full-height wardrobes in laminate, acrylic, PU, or veneer finish.'],
                ['name' => 'Overhead Lofts & Dressers', 'description' => 'Overhead loft shutters, vanity dressers, and internal organizers.'],
                ['name' => 'Study Desks, Consoles & Racks', 'description' => 'Custom workstations, bookshelves, crockery units, and shoe consoles.'],
            ],
        ],
        [
            'name' => 'Wall Panelling & Feature Joinery',
            'trade' => 'Carpentry & Finishes',
            'description' => 'Media units, decorative wall panelling, partitions, and pooja units.',
            'subcategories' => [
                ['name' => 'TV Consoles & Media Panels', 'description' => 'Floating consoles, fluted charcoal/wood louvers, and back panels.'],
                ['name' => 'Wall Panelling, Mandir & Partitions', 'description' => 'Veneer panelling, CNC/rafter partitions, and custom mandir units.'],
            ],
        ],
        [
            'name' => 'False Ceiling & Drywall',
            'trade' => 'Ceiling & POP',
            'description' => 'Gypsum board false ceilings, cove pelmets, wooden rafters, and partitions.',
            'subcategories' => [
                ['name' => 'Gypsum & Cove False Ceiling', 'description' => 'GI perimeter/ceiling framework with 12.5mm gypsum board and coves.'],
                ['name' => 'Wooden, PVC & Rafter Ceiling', 'description' => 'Veneer rafters, PVC wooden-finish panels, and moisture-resistant ceilings.'],
            ],
        ],
        [
            'name' => 'Painting, Polish & Wall Finishes',
            'trade' => 'Painting & Polishing',
            'description' => 'POP punning, luxury interior emulsions, wall textures, wallpaper, and wood polish.',
            'subcategories' => [
                ['name' => 'Interior Emulsion & Primer', 'description' => 'Acrylic putty, primer, and washable luxury interior wall paint.'],
                ['name' => 'Texture Paint, Wallpaper & PU Polish', 'description' => 'Accent wall textures, designer wallpapers, melamine, and PU polish.'],
            ],
        ],
        [
            'name' => 'Flooring, Tiling & Civil Works',
            'trade' => 'Civil & Masonry',
            'description' => 'Demolition, masonry, waterproofing, vitrified tiling, dado, and wood floors.',
            'subcategories' => [
                ['name' => 'Wooden, SPC & Vinyl Flooring', 'description' => 'Engineered wood, AC4 laminate, and waterproof SPC click flooring.'],
                ['name' => 'Vitrified Tiles, Stone & Wall Dado', 'description' => 'Floor tiling, full-height wall dado, waterproofing, and civil alterations.'],
            ],
        ],
        [
            'name' => 'Electrical, Lighting & HVAC',
            'trade' => 'Electrical & MEP',
            'description' => 'Concealed wiring, modular switchboards, architectural lights, and AC piping.',
            'subcategories' => [
                ['name' => 'Wiring, Switchboards & DB', 'description' => 'FRLS copper wiring, point shifting, and modular switches/sockets.'],
                ['name' => 'Architectural & Profile Lighting', 'description' => 'COB spotlights, LED aluminium profiles, decorative lights, and fans.'],
            ],
        ],
        [
            'name' => 'Glass, Metal & Soft Furnishings',
            'trade' => 'Fabrication & Decor',
            'description' => 'Toughened glass partitions, mirrors, MS fabrication, curtains, blinds, and upholstery.',
            'subcategories' => [
                ['name' => 'Toughened Glass Partitions & Mirrors', 'description' => '10mm toughened glass partitions, backlit mirrors, and metal trims.'],
                ['name' => 'Curtains, Blinds & Upholstery', 'description' => 'Curtain tracks, sheer/main drapes, roller blinds, and cushioned wall panels.'],
            ],
        ],
    ];

    /**
     * A unit every studio knows, whichever way its code is written: "sqm", "sq.m" or "Sq. M".
     *
     * @return array{code: string, name: string, measurement_type: string}|null
     */
    public static function standardUnit(string $code): ?array
    {
        $key = MeasurementEngine::unitKey($code);
        foreach ([...self::DEFAULT_UNITS, ...self::V61_STANDARD_UNITS] as $unit) {
            if (MeasurementEngine::unitKey($unit['code']) === $key) {
                return $unit;
            }
        }

        return null;
    }

    public function listCategories(array $filter, string $pageName = 'page'): LengthAwarePaginator
    {
        return BoqCategory::query()
            ->withCount(['subcategories', 'items'])
            ->when(isset($filter['status']) && $filter['status'] !== '', fn ($q) => $q->where('status', $filter['status']))
            ->when(isset($filter['search']) && $filter['search'] !== '', function ($q) use ($filter) {
                $term = $this->prefixLike($filter['search']);
                $q->where(fn ($sub) => $sub->where('name', 'like', $term)->orWhere('trade', 'like', $term));
            })
            ->orderBy('status')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(PerPage::resolve(25), ['*'], $pageName)
            ->withQueryString();
    }

    public function listSubcategories(array $filter, string $pageName = 'page'): LengthAwarePaginator
    {
        return BoqSubcategory::query()
            ->with('category')
            ->withCount('items')
            ->when(isset($filter['status']) && $filter['status'] !== '', fn ($q) => $q->where('status', $filter['status']))
            ->when(isset($filter['category']) && $filter['category'] !== '', function ($q) use ($filter) {
                $q->whereHas('category', fn ($cat) => $cat->where('public_id', $filter['category']));
            })
            ->when(isset($filter['search']) && $filter['search'] !== '', function ($q) use ($filter) {
                $q->where('name', 'like', $this->prefixLike($filter['search']));
            })
            ->orderBy('status')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(PerPage::resolve(25), ['*'], $pageName)
            ->withQueryString();
    }

    public function listUnits(array $filter, string $pageName = 'page'): LengthAwarePaginator
    {
        return BoqUnit::query()
            ->when(isset($filter['status']) && $filter['status'] !== '', fn ($q) => $q->where('status', $filter['status']))
            ->when(isset($filter['search']) && $filter['search'] !== '', function ($q) use ($filter) {
                $term = $this->prefixLike($filter['search']);
                $q->where(fn ($sub) => $sub->where('code', 'like', $term)->orWhere('name', 'like', $term));
            })
            ->orderBy('status')
            ->orderBy('code')
            ->orderBy('id')
            ->paginate(PerPage::resolve(25), ['*'], $pageName)
            ->withQueryString();
    }

    public function listItems(array $filter, bool $includeVersions = true): LengthAwarePaginator
    {
        return BoqCatalogueItem::query()
            ->with($includeVersions ? ['category', 'subcategory', 'unit', 'currentVersion', 'versions'] : ['category', 'subcategory', 'unit', 'currentVersion'])
            ->when(isset($filter['status']) && $filter['status'] !== '', fn ($q) => $q->where('status', $filter['status']))
            ->when(isset($filter['category']) && $filter['category'] !== '', fn ($q) => $q->whereHas('category', fn ($c) => $c->where('public_id', $filter['category'])))
            ->when(isset($filter['subcategory']) && $filter['subcategory'] !== '', fn ($q) => $q->whereHas('subcategory', fn ($s) => $s->where('public_id', $filter['subcategory'])))
            ->when(isset($filter['unit']) && $filter['unit'] !== '', fn ($q) => $q->whereHas('unit', fn ($u) => $u->where('public_id', $filter['unit'])))
            ->when(isset($filter['search']) && $filter['search'] !== '', function ($q) use ($filter) {
                $term = $this->prefixLike($filter['search']);
                $q->where(fn ($sub) => $sub->where('code', 'like', $term)->orWhere('name', 'like', $term));
            })
            ->orderBy('status')
            ->orderBy('code')
            ->orderBy('id')
            ->paginate(PerPage::resolve(25))
            ->withQueryString();
    }

    public function createCategory(array $data): BoqCategory
    {
        return DB::transaction(function () use ($data) {
            app(BoqAccess::class)->lock();
            $name = trim($data['name']);
            if (BoqCategory::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
                throw ValidationException::withMessages(['name' => 'A category with this name already exists.']);
            }

            $category = new BoqCategory;
            $category->forceFill([
                'name' => $name,
                'trade' => $this->nullableTrim($data['trade'] ?? null),
                'description' => $this->nullableTrim($data['description'] ?? null),
                'status' => 'active',
                'revision' => 1,
            ])->save();

            return $category->fresh();
        });
    }

    public function updateCategory(BoqCategory $category, array $data, int $revision): BoqCategory
    {
        return DB::transaction(function () use ($category, $data, $revision) {
            app(BoqAccess::class)->lock();
            $locked = BoqCategory::query()->where('id', $category->id)->lockForUpdate()->firstOrFail();
            if ((int) $locked->revision !== $revision) {
                throw new PlanConflict('This category changed. Refresh before saving.');
            }
            $name = trim($data['name']);
            if (BoqCategory::query()->where('id', '!=', $locked->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
                throw ValidationException::withMessages(['name' => 'Another category already uses this name.']);
            }
            if ($locked->name !== $name) {
                // Custom BOQ lines store the category name; without this they stay under the old name
                // while catalogue lines move to the new one, splitting one trade into two groups.
                DB::update(
                    "UPDATE boq_template_lines SET details = JSON_SET(details, '$.classification.trade', ?)
                     WHERE tenant_id = ? AND details IS NOT NULL AND JSON_VALID(details)
                       AND JSON_UNQUOTE(JSON_EXTRACT(details, '$.classification.category_id')) = ?",
                    [$name, $locked->tenant_id, $locked->public_id]
                );
            }
            $locked->forceFill([
                'name' => $name,
                'trade' => $this->nullableTrim($data['trade'] ?? null),
                'description' => $this->nullableTrim($data['description'] ?? null),
                'status' => $data['status'] ?? $locked->status,
                'revision' => $revision + 1,
            ])->save();

            return $locked->fresh();
        });
    }

    public function createSubcategory(array $data): BoqSubcategory
    {
        return DB::transaction(function () use ($data) {
            app(BoqAccess::class)->lock();
            $category = BoqCategory::query()->where('public_id', $data['category'])->firstOrFail();
            $name = trim($data['name']);
            if (BoqSubcategory::query()->where('category_id', $category->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
                throw ValidationException::withMessages(['name' => 'A subcategory with this name already exists under this category.']);
            }

            $subcategory = new BoqSubcategory;
            $subcategory->forceFill([
                'category_id' => $category->id,
                'name' => $name,
                'description' => $this->nullableTrim($data['description'] ?? null),
                'status' => 'active',
                'revision' => 1,
            ])->save();

            return $subcategory->fresh('category');
        });
    }

    public function updateSubcategory(BoqSubcategory $subcategory, array $data, int $revision): BoqSubcategory
    {
        return DB::transaction(function () use ($subcategory, $data, $revision) {
            app(BoqAccess::class)->lock();
            $locked = BoqSubcategory::query()->where('id', $subcategory->id)->lockForUpdate()->firstOrFail();
            if ((int) $locked->revision !== $revision) {
                throw new PlanConflict('This subcategory changed. Refresh before saving.');
            }
            $category = BoqCategory::query()->where('public_id', $data['category'])->firstOrFail();
            $name = trim($data['name']);
            if (BoqSubcategory::query()
                ->where('id', '!=', $locked->id)
                ->where('category_id', $category->id)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->exists()) {
                throw ValidationException::withMessages(['name' => 'Another subcategory already uses this name in the selected category.']);
            }
            $previousCategoryId = (int) $locked->category_id;
            $locked->forceFill([
                'category_id' => $category->id,
                'name' => $name,
                'description' => $this->nullableTrim($data['description'] ?? null),
                'status' => $data['status'] ?? $locked->status,
                'revision' => $revision + 1,
            ])->save();

            // U-10: Keep catalogue items' category_id in sync when a subcategory moves to another category
            if ($previousCategoryId !== (int) $category->id) {
                $this->everyItem()
                    ->where('subcategory_id', $locked->id)
                    ->update([
                        'category_id' => $category->id,
                        'updated_at' => now(),
                    ]);
            }

            return $locked->fresh('category');
        });
    }

    public function deleteCategory(BoqCategory $category, ?string $reassignCategoryPublicId = null): void
    {
        DB::transaction(function () use ($category, $reassignCategoryPublicId): void {
            app(BoqAccess::class)->lock();
            $locked = BoqCategory::query()->where('id', $category->id)->lockForUpdate()->firstOrFail();
            $itemsCount = BoqCatalogueItem::query()->where('category_id', $locked->id)->count();
            $target = null;

            if ($itemsCount > 0) {
                $targetId = $this->nullableTrim($reassignCategoryPublicId);
                if ($targetId === null) {
                    throw ValidationException::withMessages([
                        'category' => 'This category contains '.$itemsCount.' catalogue '.($itemsCount === 1 ? 'item' : 'items').'. Choose another category to move them to before deleting.',
                    ]);
                }
                $target = BoqCategory::query()
                    ->where('public_id', $targetId)
                    ->where('id', '!=', $locked->id)
                    ->where('status', 'active')
                    ->first();
                if ($target === null) {
                    throw ValidationException::withMessages([
                        'reassign_category' => 'Select a valid active destination category for existing catalogue items.',
                    ]);
                }
            }
            // Items typed for one BOQ are not in the catalogue, but their records still belong to a category.
            if ($this->everyItem()->where('category_id', $locked->id)->exists()) {
                $target ??= BoqCategory::query()->where('id', '!=', $locked->id)->orderBy('status')->orderBy('id')->first()
                    ?? throw ValidationException::withMessages(['category' => 'BOQ items use this category and it is the only one. Add another category before deleting it.']);
                $this->everyItem()
                    ->where('category_id', $locked->id)
                    ->update([
                        'category_id' => $target->id,
                        'subcategory_id' => null,
                        'updated_at' => now(),
                    ]);
            }

            BoqSubcategory::query()->where('category_id', $locked->id)->delete();
            $locked->delete();
        });
    }

    public function deleteSubcategory(BoqSubcategory $subcategory): void
    {
        DB::transaction(function () use ($subcategory): void {
            app(BoqAccess::class)->lock();
            $locked = BoqSubcategory::query()->where('id', $subcategory->id)->lockForUpdate()->firstOrFail();
            $this->everyItem()
                ->where('subcategory_id', $locked->id)
                ->update([
                    'subcategory_id' => null,
                    'updated_at' => now(),
                ]);
            $locked->delete();
        });
    }

    /**
     * @return array{categories: int, subcategories: int}
     */
    public function seedStandardTaxonomy(): array
    {
        return DB::transaction(function (): array {
            app(BoqAccess::class)->lock();
            $categoriesCreated = 0;
            $subcategoriesCreated = 0;

            foreach (self::STANDARD_INTERIOR_TAXONOMY as $group) {
                $category = BoqCategory::query()
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower($group['name'])])
                    ->first();
                if ($category === null) {
                    $category = new BoqCategory;
                    $category->forceFill([
                        'name' => $group['name'],
                        'trade' => $group['trade'],
                        'description' => $group['description'],
                        'status' => 'active',
                        'revision' => 1,
                    ])->save();
                    $categoriesCreated++;
                }

                foreach ($group['subcategories'] as $sub) {
                    $exists = BoqSubcategory::query()
                        ->where('category_id', $category->id)
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower($sub['name'])])
                        ->exists();
                    if (! $exists) {
                        $subcategory = new BoqSubcategory;
                        $subcategory->forceFill([
                            'category_id' => $category->id,
                            'name' => $sub['name'],
                            'description' => $sub['description'],
                            'status' => 'active',
                            'revision' => 1,
                        ])->save();
                        $subcategoriesCreated++;
                    }
                }
            }

            return ['categories' => $categoriesCreated, 'subcategories' => $subcategoriesCreated];
        });
    }

    public function createUnit(array $data): BoqUnit
    {
        return DB::transaction(function () use ($data) {
            app(BoqAccess::class)->lock();
            $code = mb_strtolower(trim($data['code']));
            if (BoqUnit::query()->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => 'A unit with this code already exists.']);
            }

            $unit = new BoqUnit;
            $unit->forceFill([
                'code' => $code,
                'name' => trim($data['name']),
                'measurement_type' => $data['measurement_type'],
                'status' => 'active',
                'revision' => 1,
            ])->save();

            return $unit->fresh();
        });
    }

    public function updateUnit(BoqUnit $unit, array $data, int $revision): BoqUnit
    {
        return DB::transaction(function () use ($unit, $data, $revision) {
            app(BoqAccess::class)->lock();
            $locked = BoqUnit::query()->where('id', $unit->id)->lockForUpdate()->firstOrFail();
            if ((int) $locked->revision !== $revision) {
                throw new PlanConflict('This unit changed. Refresh before saving.');
            }
            $code = mb_strtolower(trim($data['code']));
            if (BoqUnit::query()->where('id', '!=', $locked->id)->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => 'Another unit already uses this code.']);
            }
            // Saved items calculate with this unit's type, so it cannot change under them.
            if ($locked->measurement_type !== $data['measurement_type']
                && (BoqCatalogueItem::query()->where('unit_id', $locked->id)->exists()
                    || BoqCatalogueItemVersion::query()->where('unit_id', $locked->id)->exists())) {
                throw ValidationException::withMessages(['measurement_type' => 'This unit is already used by catalogue items, so its measurement type cannot be changed. Create a new unit instead.']);
            }
            $locked->forceFill([
                'code' => $code,
                'name' => trim($data['name']),
                'measurement_type' => $data['measurement_type'],
                'status' => $data['status'] ?? $locked->status,
                'revision' => $revision + 1,
            ])->save();

            return $locked->fresh();
        });
    }

    public function seedDefaultUnits(): int
    {
        return DB::transaction(function () {
            app(BoqAccess::class)->lock();
            $created = 0;
            foreach (self::DEFAULT_UNITS as $unit) {
                if (! BoqUnit::query()->where('code', $unit['code'])->exists()) {
                    $row = new BoqUnit;
                    $row->forceFill($unit + ['status' => 'active', 'revision' => 1])->save();
                    $created++;
                }
            }

            return $created;
        });
    }

    /** Catalogue items and the ones typed for a single BOQ. */
    private function everyItem(): Builder
    {
        return BoqCatalogueItem::withoutGlobalScope(BoqCatalogueItem::LISTED);
    }

    /** The rate a BOQ line needs when its item is not in the Rate Catalogue and is not meant to be. */
    public function createOneOff(User $actor, array $data): BoqCatalogueItem
    {
        return $this->createItem($actor, ['code' => 'BOQ-'.Str::ulid()] + $data, BoqCatalogueItem::ONE_OFF);
    }

    public function createItem(User $actor, array $data, string $status = 'active'): BoqCatalogueItem
    {
        return DB::transaction(function () use ($actor, $data, $status) {
            app(BoqAccess::class)->lock();
            $code = mb_strtoupper(trim($data['code']));
            if (BoqCatalogueItem::query()->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => 'A catalogue item with this code already exists.']);
            }

            [$category, $subcategory, $unit] = $this->resolveClassification($data, requireActive: true);

            $item = new BoqCatalogueItem;
            $item->forceFill([
                'code' => $code,
                'name' => trim($data['name']),
                'specification' => $this->nullableTrim($data['specification'] ?? null),
                'category_id' => $category->id,
                'subcategory_id' => $subcategory?->id,
                'unit_id' => $unit->id,
                'status' => $status,
                'revision' => 1,
            ])->save();

            $version = $this->createItemVersion($actor, $item, 1, $data, $unit->id);
            $item->forceFill(['current_version_id' => $version->id])->save();

            return $item->fresh(['category', 'subcategory', 'unit', 'currentVersion', 'versions']);
        });
    }

    public function updateItem(User $actor, BoqCatalogueItem $item, array $data, int $revision): BoqCatalogueItem
    {
        return DB::transaction(function () use ($actor, $item, $data, $revision) {
            app(BoqAccess::class)->lock();
            $locked = BoqCatalogueItem::query()->where('id', $item->id)->lockForUpdate()->firstOrFail();
            if ((int) $locked->revision !== $revision) {
                throw new PlanConflict('This catalogue item changed. Refresh before saving.');
            }
            $code = mb_strtoupper(trim($data['code']));
            if (BoqCatalogueItem::query()->where('id', '!=', $locked->id)->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => 'Another catalogue item already uses this code.']);
            }

            $data['specification'] = $this->checkedSpecification($locked->currentVersion, $data);
            [$category, $subcategory, $unit] = $this->resolveClassification($data, requireActive: false);
            $nextVersionNumber = ((int) BoqCatalogueItemVersion::query()
                ->where('catalogue_item_id', $locked->id)
                ->max('version')) + 1;

            $version = $this->createItemVersion($actor, $locked, $nextVersionNumber, $data, $unit->id);
            $locked->forceFill([
                'code' => $code,
                'name' => trim($data['name']),
                'specification' => $this->nullableTrim($data['specification'] ?? null),
                'category_id' => $category->id,
                'subcategory_id' => $subcategory?->id,
                'unit_id' => $unit->id,
                'current_version_id' => $version->id,
                'status' => $data['status'] ?? $locked->status,
                'revision' => $revision + 1,
            ])->save();

            return $locked->fresh(['category', 'subcategory', 'unit', 'currentVersion', 'versions']);
        });
    }

    /**
     * @return array{BoqCategory, ?BoqSubcategory, BoqUnit}
     */
    private function resolveClassification(array $data, bool $requireActive): array
    {
        $category = BoqCategory::query()->where('public_id', $data['category'])->firstOrFail();
        if ($requireActive && $category->status !== 'active') {
            throw ValidationException::withMessages(['category' => 'Select an active category.']);
        }

        $subcategory = null;
        if (! empty($data['subcategory'])) {
            $subcategory = BoqSubcategory::query()->where('public_id', $data['subcategory'])->firstOrFail();
            if ((int) $subcategory->category_id !== (int) $category->id) {
                throw ValidationException::withMessages(['subcategory' => 'The selected subcategory does not belong to the chosen category.']);
            }
            if ($requireActive && $subcategory->status !== 'active') {
                throw ValidationException::withMessages(['subcategory' => 'Select an active subcategory.']);
            }
        }

        $unit = BoqUnit::query()->where('public_id', $data['unit'])->firstOrFail();
        if ($requireActive && $unit->status !== 'active') {
            throw ValidationException::withMessages(['unit' => 'Select an active measurement unit.']);
        }

        return [$category, $subcategory, $unit];
    }

    /**
     * Whoever saves another rate has checked it, so the note that the rate is an AI estimate goes.
     *
     * @param  array<string, mixed>  $data
     */
    private function checkedSpecification(?BoqCatalogueItemVersion $before, array $data): ?string
    {
        $specification = $this->nullableTrim($data['specification'] ?? null);
        $sameRate = $before === null
            || ((int) $before->material_rate_minor === PlanPrice::minor((string) ($data['material_rate'] ?? '0'))
                && (int) $before->labour_rate_minor === PlanPrice::minor((string) ($data['labour_rate'] ?? '0')));

        return $sameRate ? $specification : AiRateMark::strip($specification);
    }

    private function createItemVersion(User $actor, BoqCatalogueItem $item, int $versionNumber, array $data, int $unitId): BoqCatalogueItemVersion
    {
        $wasteBps = (int) round(((float) ($data['default_waste_pct'] ?? 0)) * 100);
        if ($wasteBps < 0 || $wasteBps > 5000) {
            throw ValidationException::withMessages(['default_waste_pct' => 'Waste percentage must be between 0 and 50%.']);
        }

        $version = new BoqCatalogueItemVersion;
        $version->forceFill([
            'catalogue_item_id' => $item->id,
            'version' => $versionNumber,
            'name' => trim($data['name']),
            'specification' => $this->nullableTrim($data['specification'] ?? null),
            'unit_id' => $unitId,
            'material_rate_minor' => PlanPrice::minor((string) ($data['material_rate'] ?? '0')),
            'labour_rate_minor' => PlanPrice::minor((string) ($data['labour_rate'] ?? '0')),
            'default_waste_bps' => $wasteBps,
            'created_by' => $actor->id,
        ])->save();

        return $version->fresh();
    }

    /**
     * @return array{created: int, updated: int}
     */
    public function importCsv(User $actor, UploadedFile $file): array
    {
        $realPath = $file->getRealPath();
        $handle = $realPath !== false ? @fopen($realPath, 'rb') : false;
        if ($handle === false) {
            throw ValidationException::withMessages(['csv_file' => 'The uploaded CSV file could not be opened.']);
        }

        $rawRows = [];
        try {
            $header = fgetcsv($handle, 0, ',', '"', '');
            if (! is_array($header) || $header === [null]) {
                throw ValidationException::withMessages(['csv_file' => self::EMPTY_CSV]);
            }
            $header[0] = preg_replace('/\A\xEF\xBB\xBF/', '', (string) $header[0]) ?? '';
            $columnMap = $this->mapCsvHeader($header);
            $lineNum = 1;
            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                $lineNum++;
                if ($row === [null] || array_filter($row, fn ($v) => trim((string) $v) !== '') === []) {
                    continue;
                }
                if (count($rawRows) >= 500) {
                    throw ValidationException::withMessages(['csv_file' => 'Import up to 500 items per CSV upload.']);
                }
                $rawRows[] = [$lineNum, $this->extractCsvRow($row, $columnMap)];
            }
        } finally {
            fclose($handle);
        }

        if ($rawRows === []) {
            throw ValidationException::withMessages(['csv_file' => 'No rate rows were found below the CSV header.']);
        }

        return DB::transaction(function () use ($actor, $rawRows): array {
            app(BoqAccess::class)->lock();
            $created = 0;
            $updated = 0;
            $autoSeq = BoqCatalogueItem::query()->count() + 1;

            foreach ($rawRows as [$lineNum, $parsed]) {
                $name = mb_substr($this->cleanCsvText($parsed['name']), 0, 140);
                if ($name === '') {
                    throw ValidationException::withMessages(['csv_file' => "Row {$lineNum}: Item name is required."]);
                }

                $categoryName = mb_substr($this->cleanCsvText($parsed['category']), 0, 100);
                if ($categoryName === '') {
                    throw ValidationException::withMessages(['csv_file' => "Row {$lineNum}: Category is required."]);
                }

                $codeRaw = mb_strtoupper(preg_replace('/[^A-Za-z0-9._-]/', '-', trim($parsed['code'])) ?? '');
                $codeRaw = trim((string) preg_replace('/-+/', '-', $codeRaw), '-');
                if ($codeRaw === '') {
                    // Importing the same sheet twice must update the items, not duplicate every one of them.
                    $sameCategory = BoqCategory::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($categoryName)])->first();
                    $sameItem = $sameCategory === null ? null : BoqCatalogueItem::query()->where('category_id', $sameCategory->id)
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->orderBy('id')->first();
                    $codeRaw = $sameItem !== null ? (string) $sameItem->code : '';
                }
                if ($codeRaw === '') {
                    $prefix = mb_strtoupper(preg_replace('/[^A-Za-z]/', '', $categoryName) ?? '');
                    $prefix = mb_substr($prefix !== '' ? $prefix : 'CAT', 0, 3);
                    do {
                        $candidate = sprintf('%s-%03d', $prefix, $autoSeq++);
                    } while (BoqCatalogueItem::query()->where('code', $candidate)->exists());
                    $codeRaw = $candidate;
                } else {
                    $codeRaw = mb_substr($codeRaw, 0, 40);
                }

                $materialRate = $this->normalizeCsvRate($parsed['material_rate'], $lineNum, 'Material rate');
                $labourRate = $this->normalizeCsvRate($parsed['labour_rate'], $lineNum, 'Labour rate');
                $wastePct = $this->normalizeCsvWaste($parsed['wastage_percent'], $lineNum);
                $specification = $this->nullableTrim(mb_substr($this->cleanCsvText($parsed['specification']), 0, 1000));

                $existing = BoqCatalogueItem::query()->where('code', $codeRaw)->lockForUpdate()->first();
                $current = $existing === null ? null : BoqCatalogueItemVersion::query()->where('id', $existing->current_version_id)->first();
                // A blank cell, or a column the file does not have, leaves an existing item's value as it
                // is. A new item has no rate to keep, so both of its rates must be typed, 0 included.
                $versionData = [
                    'name' => $name,
                    'specification' => $specification ?? $current?->specification,
                    'material_rate' => $materialRate ?? $this->storedCsvRate($current?->material_rate_minor, $lineNum, 'Material rate'),
                    'labour_rate' => $labourRate ?? $this->storedCsvRate($current?->labour_rate_minor, $lineNum, 'Labour rate'),
                    'default_waste_pct' => $wastePct ?? ($current === null ? 0.0 : $current->default_waste_bps / 100.0),
                ];
                $versionData['specification'] = $this->checkedSpecification($current, $versionData);
                $specification = $versionData['specification'];

                $category = $this->findOrCreateCsvCategory($categoryName);
                $subcategoryName = mb_substr($this->cleanCsvText($parsed['subcategory']), 0, 100);
                $subcategory = match (true) {
                    $subcategoryName !== '' => $this->findOrCreateCsvSubcategory($category, $subcategoryName),
                    // The subcategory stays only while the item stays in the category it belongs to.
                    $existing !== null && (int) $existing->category_id === (int) $category->id => BoqSubcategory::query()->find($existing->subcategory_id),
                    default => null,
                };
                $unitCode = trim($parsed['unit']);
                $unit = $unitCode === '' && $existing !== null
                    ? BoqUnit::query()->findOrFail($existing->unit_id)
                    : $this->findOrCreateCsvUnit($unitCode !== '' ? $unitCode : 'sqft', $lineNum);

                if ($existing === null) {
                    $item = new BoqCatalogueItem;
                    $item->forceFill([
                        'code' => $codeRaw,
                        'name' => $name,
                        'specification' => $specification,
                        'category_id' => $category->id,
                        'subcategory_id' => $subcategory?->id,
                        'unit_id' => $unit->id,
                        'status' => 'active',
                        'revision' => 1,
                    ])->save();
                    $ver = $this->createItemVersion($actor, $item, 1, $versionData, $unit->id);
                    $item->forceFill(['current_version_id' => $ver->id])->save();
                    $created++;
                } elseif ($this->csvRowIsUnchanged($existing, $versionData, (int) $unit->id, (int) $category->id, $subcategory?->id)) {
                    continue;
                } else {
                    $nextVersion = ((int) BoqCatalogueItemVersion::query()
                        ->where('catalogue_item_id', $existing->id)
                        ->max('version')) + 1;
                    $ver = $this->createItemVersion($actor, $existing, $nextVersion, $versionData, $unit->id);
                    $existing->forceFill([
                        'name' => $name,
                        'specification' => $specification,
                        'category_id' => $category->id,
                        'subcategory_id' => $subcategory?->id,
                        'unit_id' => $unit->id,
                        'current_version_id' => $ver->id,
                        'status' => 'active',
                        'revision' => (int) $existing->revision + 1,
                    ])->save();
                    $updated++;
                }
            }

            return ['created' => $created, 'updated' => $updated];
        }, 3);
    }

    /**
     * @param  array<int, string|null>  $header
     * @return array<string, int>
     */
    private function mapCsvHeader(array $header): array
    {
        $aliases = [
            'code' => ['code', 'item_code', 'itemcode', 'sku'],
            'name' => ['name', 'item', 'item_name', 'itemname', 'description', 'work_description'],
            'category' => ['category', 'work_category', 'trade'],
            'subcategory' => ['subcategory', 'sub_category', 'work_subcategory'],
            'unit' => ['unit', 'uom', 'unit_code'],
            'material_rate' => ['material_rate', 'material', 'material_inr', 'material_cost'],
            'labour_rate' => ['labour_rate', 'labour', 'labor_rate', 'labor', 'labour_inr'],
            'wastage_percent' => ['wastage_percent', 'waste_percent', 'wastage', 'default_waste_pct', 'waste'],
            'specification' => ['specification', 'specifications', 'spec', 'details'],
        ];

        $normalized = [];
        foreach ($header as $idx => $col) {
            $clean = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '_', trim((string) $col)));
            $clean = trim($clean, '_');
            if ($clean !== '') {
                $normalized[$clean] = $idx;
            }
        }

        $map = [];
        foreach ($aliases as $canonical => $candidates) {
            foreach ($candidates as $candidate) {
                if (array_key_exists($candidate, $normalized)) {
                    $map[$canonical] = $normalized[$candidate];
                    break;
                }
            }
        }

        if (! isset($map['name']) || ! isset($map['category'])) {
            throw ValidationException::withMessages([
                'csv_file' => 'CSV header must include at least "name" and "category" columns (download the sample CSV for exact headers).',
            ]);
        }

        return $map;
    }

    /**
     * @param  array<int, string|null>  $row
     * @param  array<string, int>  $map
     * @return array<string, string>
     */
    private function extractCsvRow(array $row, array $map): array
    {
        $result = [];
        foreach (['code', 'name', 'category', 'subcategory', 'unit', 'material_rate', 'labour_rate', 'wastage_percent', 'specification'] as $key) {
            $idx = $map[$key] ?? null;
            $result[$key] = $idx !== null && isset($row[$idx]) ? trim((string) $row[$idx]) : '';
        }

        return $result;
    }

    private function cleanCsvText(string $value): string
    {
        $trimmed = trim($value);

        return ltrim($trimmed, "=+@-\t\r\n");
    }

    /** The rate typed in a CSV cell, or null when the cell is blank. Only a typed 0 means zero. */
    private function normalizeCsvRate(string $raw, int $lineNum, string $label): ?string
    {
        $cleaned = str_replace(['₹', ',', ' ', 'INR', 'Rs.', 'Rs'], '', trim($raw));
        if ($cleaned === '') {
            return null;
        }
        // Plain decimals only, handled as text so 1.005 becomes 1.01 and nothing is lost to float rounding.
        if (str_starts_with($cleaned, '.')) {
            $cleaned = '0'.$cleaned;
        }
        $cleaned = rtrim($cleaned, '.');
        if (preg_match('/\A\d{1,12}(?:\.\d{1,8})?\z/', $cleaned) !== 1 || bccomp($cleaned, '9999999.99', 8) > 0) {
            throw ValidationException::withMessages(['csv_file' => "Row {$lineNum}: {$label} must be a valid non-negative amount up to 99,99,999.99."]);
        }

        return bcadd($cleaned, '0.005', 2);
    }

    /**
     * @param  array{name: string, specification: ?string, material_rate: string, labour_rate: string, default_waste_pct: float}  $row
     */
    private function csvRowIsUnchanged(BoqCatalogueItem $item, array $row, int $unitId, int $categoryId, ?int $subcategoryId): bool
    {
        if ($item->status !== 'active' || (int) $item->category_id !== $categoryId || (int) $item->unit_id !== $unitId
            || ($item->subcategory_id === null ? null : (int) $item->subcategory_id) !== $subcategoryId) {
            return false;
        }
        $current = BoqCatalogueItemVersion::query()->where('id', $item->current_version_id)->first();

        return $current !== null
            && (string) $current->name === trim($row['name'])
            && (string) ($current->specification ?? '') === (string) ($row['specification'] ?? '')
            && (int) $current->unit_id === $unitId
            && (int) $current->material_rate_minor === PlanPrice::minor($row['material_rate'])
            && (int) $current->labour_rate_minor === PlanPrice::minor($row['labour_rate'])
            && (int) $current->default_waste_bps === (int) round($row['default_waste_pct'] * 100);
    }

    /** The rate an item already has, for a CSV row that leaves the rate blank. A new item has none, so its row is refused. */
    private function storedCsvRate(?int $minor, int $lineNum, string $label): string
    {
        if ($minor === null) {
            throw ValidationException::withMessages(['csv_file' => "Row {$lineNum}: {$label} is missing. A new item needs both rates; enter 0 if there is none."]);
        }

        return sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
    }

    /** The wastage typed in a CSV cell, or null when the cell is blank. */
    private function normalizeCsvWaste(string $raw, int $lineNum): ?float
    {
        $cleaned = rtrim(trim($raw), '% ');
        if ($cleaned === '') {
            return null;
        }
        if (! is_numeric($cleaned) || (float) $cleaned < 0 || (float) $cleaned > 50) {
            throw ValidationException::withMessages(['csv_file' => "Row {$lineNum}: Wastage percent must be between 0 and 50."]);
        }

        return round((float) $cleaned, 2);
    }

    private function findOrCreateCsvCategory(string $name): BoqCategory
    {
        $existing = BoqCategory::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($existing !== null) {
            if ($existing->status !== 'active') {
                $existing->forceFill(['status' => 'active', 'revision' => (int) $existing->revision + 1])->save();
            }

            return $existing;
        }

        $category = new BoqCategory;
        $category->forceFill([
            'name' => $name,
            'trade' => $name,
            'status' => 'active',
            'revision' => 1,
        ])->save();

        return $category;
    }

    private function findOrCreateCsvSubcategory(BoqCategory $category, string $name): BoqSubcategory
    {
        $existing = BoqSubcategory::query()
            ->where('category_id', $category->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first();
        if ($existing !== null) {
            if ($existing->status !== 'active') {
                $existing->forceFill(['status' => 'active', 'revision' => (int) $existing->revision + 1])->save();
            }

            return $existing;
        }

        $sub = new BoqSubcategory;
        $sub->forceFill([
            'category_id' => $category->id,
            'name' => $name,
            'status' => 'active',
            'revision' => 1,
        ])->save();

        return $sub;
    }

    private function findOrCreateCsvUnit(string $rawCode, int $lineNum): BoqUnit
    {
        $code = mb_substr(mb_strtolower((string) preg_replace('/[^a-zA-Z0-9._-]/', '', $rawCode)), 0, 20);
        $normalizedAlias = mb_substr(str_replace('.', '', $code), 0, 20);
        if ($code === '') {
            throw ValidationException::withMessages(['csv_file' => "Row {$lineNum}: Unit code is invalid."]);
        }

        $existing = BoqUnit::query()->where('code', $code)->orWhere('code', $normalizedAlias)->first();
        if ($existing !== null) {
            if ($existing->status !== 'active') {
                $existing->forceFill(['status' => 'active', 'revision' => (int) $existing->revision + 1])->save();
            }

            return $existing;
        }

        foreach (array_merge(self::DEFAULT_UNITS, self::V61_STANDARD_UNITS) as $preset) {
            if ($preset['code'] === $code || str_replace('.', '', $preset['code']) === $normalizedAlias) {
                $unit = new BoqUnit;
                $unit->forceFill([
                    'code' => mb_substr($code, 0, 20),
                    'name' => $preset['name'],
                    'measurement_type' => $preset['measurement_type'],
                    'status' => 'active',
                    'revision' => 1,
                ])->save();

                return $unit;
            }
        }

        $unit = new BoqUnit;
        $unit->forceFill([
            'code' => mb_substr($code, 0, 20),
            'name' => strtoupper(mb_substr($code, 0, 20)),
            'measurement_type' => 'manual',
            'status' => 'active',
            'revision' => 1,
        ])->save();

        return $unit;
    }

    private function prefixLike(string $term): string
    {
        return strtr(trim($term), ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']).'%';
    }

    private function nullableTrim(?string $value): ?string
    {
        $trimmed = $value === null ? '' : trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
