<?php

namespace App\Domain\Boq;

use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\Models\BoqSubcategory;
use App\Domain\Boq\Models\BoqUnit;
use App\Domain\Crm\WorkspaceSettings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as Rows;

/** What the BOQ item drawer offers to choose from. The BOQ page and the drawer fetched on its own both use it. */
final class BoqItemForm
{
    /** How many catalogue items the picker holds before it asks for a search. */
    public const CATALOGUE_LIMIT = 100;

    public function __construct(private WorkspaceSettings $settings) {}

    /**
     * @param  bool  $editing  a saved line keeps its catalogue item, so the picker is left out
     * @return array<string, mixed>
     */
    public function choices(bool $editing): array
    {
        $catalogue = $editing ? new Collection : $this->catalogue('', self::CATALOGUE_LIMIT + 1);

        return [
            'categories' => BoqCategory::where('status', 'active')->orderBy('name')->get(),
            'subcategories' => BoqSubcategory::where('status', 'active')->orderBy('name')->get(),
            'units' => BoqUnit::where('status', 'active')->orderBy('id')->get(),
            'catalogue' => $catalogue->take(self::CATALOGUE_LIMIT),
            'catalogueSearch' => $catalogue->count() > self::CATALOGUE_LIMIT,
            'workspaceDefaults' => $this->settings->read()['values'],
        ];
    }

    /** @return Collection<int, BoqCatalogueItem> */
    public function catalogue(string $search, int $limit = self::CATALOGUE_LIMIT): Collection
    {
        $term = '%'.addcslashes($search, '\\%_').'%';

        return BoqCatalogueItem::where('status', 'active')
            ->when($search !== '', fn ($items) => $items->where(fn ($match) => $match->whereLike('name', $term)->orWhereLike('code', $term)))
            ->with('currentVersion.unit')->orderBy('name')->orderBy('id')->limit($limit)->get();
    }

    /**
     * The rooms of a BOQ, and which room each of its work groups stands in.
     *
     * @param  iterable<array{group: string, name: string, parent: ?string, type: string}>  $rows  parents before their children
     * @return array{groups: Rows<string, array{group: string, name: string, parent: ?string, type: string}>, rooms: Rows<string, array{group: string, name: string, parent: ?string, type: string}>, roomFor: array<string, ?string>}
     */
    public static function rooms(iterable $rows): array
    {
        $groups = $rooms = $roomFor = [];
        foreach ($rows as $row) {
            $id = $row['group'];
            $groups[$id] = $row;
            $isRoom = $row['type'] === 'room' || $row['parent'] === null;
            $roomFor[$id] = $isRoom ? $id : ($roomFor[$row['parent']] ?? null);
            if ($isRoom) {
                $rooms[$id] = $row;
            }
        }

        return ['groups' => new Rows($groups), 'rooms' => new Rows($rooms), 'roomFor' => $roomFor];
    }
}
