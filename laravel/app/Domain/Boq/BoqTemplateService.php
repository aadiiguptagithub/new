<?php

namespace App\Domain\Boq;

use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\FriendlyUrl;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BoqTemplateService
{
    public function __construct(private TenantContext $context, private BoqLeadScope $leadScope) {}

    /**
     * The BOQ documents the signed-in member may open: every one in the studio, or — for a BOQ Maker —
     * the templates plus the BOQs of the leads given to them.
     */
    public function documents(): Builder
    {
        return $this->leadScope->limitDocuments($this->allDocuments());
    }

    private function allDocuments(): Builder
    {
        return DB::table('boq_templates')->where('boq_templates.tenant_id', $this->context->id());
    }

    public function groups(int $document): Builder
    {
        return DB::table('boq_template_groups')->where('tenant_id', $this->context->id())->where('template_id', $document);
    }

    public function lines(int $document): Builder
    {
        return DB::table('boq_template_lines')->where('boq_template_lines.tenant_id', $this->context->id())->where('boq_template_lines.template_id', $document)->whereNull('boq_template_lines.archived_at');
    }

    public function document(string $id): object
    {
        return FriendlyUrl::where($this->documents(), $id, 'boq_templates')->firstOrFail();
    }

    public function mutateFor(User $actor, string $operation, array $data, ?string $id = null): array
    {
        return DB::transaction(function () use ($actor, $operation, $data, $id): array {
            app(BoqAccess::class)->lock();
            $current = User::whereKey($actor->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            Gate::forUser($current)->authorize('create', BoqCategory::class);

            return $this->mutate($operation, $data, $id);
        }, 3);
    }

    /** Trusted internal entry point; authenticated requests must use mutateFor. */
    public function mutate(string $operation, array $data, ?string $id = null): array
    {
        $data['request_key'] = strtolower($data['request_key']);
        ksort($data);

        return DB::transaction(function () use ($operation, $data, $id): array {
            app(BoqAccess::class)->lock();
            $document = $id === null ? null : $this->document($id);
            $canonicalId = $document?->public_id;
            $hash = hash('sha256', json_encode([$operation, $canonicalId, $data], JSON_THROW_ON_ERROR));
            $requests = DB::table('boq_template_requests')->where('tenant_id', $this->context->id())->where('key_hash', hash('sha256', strtolower($data['request_key'])));
            $prior = $requests->first();
            if ($prior !== null) {
                if (! hash_equals($prior->payload_hash, $hash)) {
                    throw new PlanConflict('This request key was used for different scope data.');
                }

                return json_decode($prior->response, true, flags: JSON_THROW_ON_ERROR);
            }
            if ($document !== null && (int) $document->revision !== (int) $data['revision']) {
                throw new PlanConflict('This template or scope changed. Refresh before saving.');
            }
            if ($document !== null && $document->status !== 'active' && $operation !== 'update') {
                throw new PlanConflict('Archived templates and scopes cannot be changed or copied.');
            }
            $result = $document === null ? $this->create($data) : $this->change($operation, $document, $data);
            $requests->insert(['tenant_id' => $this->context->id(), 'key_hash' => hash('sha256', strtolower($data['request_key'])),
                'payload_hash' => $hash, 'response' => json_encode($result, JSON_THROW_ON_ERROR), 'created_at' => now()]);

            return $result;
        }, 3);
    }

    private function create(array $data): array
    {
        $leadQuery = DB::table('leads')->where('tenant_id', $this->context->id());
        $lead = empty($data['lead']) ? null : FriendlyUrl::where(clone $leadQuery, $data['lead'])
            ->lockForUpdate()->firstOrFail(['id', 'name', 'archived_at', 'boq_transferred_at', 'assignee_id']);
        abort_if($lead !== null && ! $this->leadScope->allowsLead((int) $lead->id), 404);
        if (($data['kind'] === 'scope' && $lead === null) || ($data['kind'] === 'template' && $lead !== null)) {
            throw ValidationException::withMessages(['lead' => 'A lead is required only for a lead-owned scope.']);
        }
        if ($data['kind'] === 'scope') {
            if ($lead->archived_at !== null || DB::table('lead_conversions')->where('tenant_id', $this->context->id())->where('lead_id', $lead->id)->exists()) {
                throw new PlanConflict('New BOQs require an active, unconverted enquiry.');
            }
            if ($lead->boq_transferred_at === null) {
                // BOQ work starts only after the lead's handler turned BOQ on: the client said yes, and any site visit is approved.
                throw new PlanConflict('BOQ is not turned on for this lead yet. Turn it on from the BOQ card on the lead page.');
            }
            $this->assertNoOtherActiveScope((int) $lead->id);
            $this->assertPlanHasRoom();
        }
        $public = (string) Str::ulid();
        $id = $this->allDocuments()->insertGetId(['tenant_id' => $this->context->id(), 'public_id' => $public, 'name' => trim($data['name']),
            'kind' => $data['kind'], 'type' => $data['type'], 'lead_id' => $lead?->id,
            'description' => $data['description'] ?? null, 'property_type' => $data['property_type'] ?? null,
            'publication_status' => $data['publication_status'] ?? 'published', 'created_at' => now(), 'updated_at' => now()]);
        FriendlyUrl::claim('boq_templates', $id, $lead?->name, $data['name']);
        if (! empty($data['initialize_scope']) && $data['kind'] === 'template' && $data['type'] !== 'project') {
            $document = $this->document($public);
            $this->groups($document->id)->insert(['tenant_id' => $this->context->id(), 'template_id' => $document->id,
                'public_id' => (string) Str::ulid(), 'name' => $data['type'] === 'room' ? 'New room' : 'Work scope',
                'type' => $data['type'], 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['document' => $public, 'revision' => 1];
    }

    /** The plan counts the BOQs in use. An archived one gives its place back, and takes one again when it is restored. */
    private function assertPlanHasRoom(): void
    {
        $limit = app(BoqAccess::class)->planLimits($this->context->id())['boq_limit'];
        if ($limit > 0 && BoqAccess::boqsUsed((int) $this->context->id()) >= $limit) {
            throw ValidationException::withMessages([
                'name' => "Your current plan allows up to {$limit} lead BOQs. Archive one you no longer need, or upgrade your plan in Billing.",
            ]);
        }
    }

    /** One lead has one working BOQ; changes to it are saved as new versions, not as a second BOQ. */
    private function assertNoOtherActiveScope(int $leadId, ?int $exceptId = null): void
    {
        $exists = $this->allDocuments()->where('kind', 'scope')->where('status', 'active')->where('lead_id', $leadId)
            ->when($exceptId !== null, fn ($rows) => $rows->where('id', '<>', $exceptId))->exists();
        if ($exists) {
            throw new PlanConflict('This lead already has a BOQ. Open it and save a new version instead of creating a second BOQ.');
        }
    }

    /** A BOQ whose quotation is with the client, is final, or became a project stays open: its numbers are a promise. */
    private function assertScopeMayBeArchived(object $document): void
    {
        $quotes = DB::table('boq_quotations')->where('boq_quotations.tenant_id', $this->context->id())->where('boq_quotations.template_id', $document->id);
        $converted = (clone $quotes)->join('lead_conversions as conversion', fn ($join) => $join
            ->on('conversion.quotation_id', '=', 'boq_quotations.id')->on('conversion.tenant_id', '=', 'boq_quotations.tenant_id'))->exists();
        if ($converted) {
            throw new PlanConflict('A project was created from this BOQ, so it cannot be archived.');
        }
        $final = (clone $quotes)->where(fn ($rows) => $rows->where('status', 'accepted')->orWhere('is_final', true))->orderByDesc('id')->value('number');
        if ($final !== null) {
            throw new PlanConflict("Quotation {$final} of this BOQ is final, so the BOQ cannot be archived.");
        }
        $waiting = (clone $quotes)->whereIn('status', ['send_queued', 'sent'])->orderByDesc('id')->value('number');
        if ($waiting !== null) {
            throw new PlanConflict("Quotation {$waiting} of this BOQ is with the client. Record the client's answer before archiving the BOQ.");
        }
    }

    private function change(string $operation, object $document, array $data): array
    {
        $result = ['document' => $document->public_id];
        switch ($operation) {
            case 'update':
                if ($document->kind === 'scope' && $document->lead_id !== null && $document->status !== 'active' && $data['status'] === 'active') {
                    $this->assertNoOtherActiveScope((int) $document->lead_id, (int) $document->id);
                    $this->assertPlanHasRoom();
                }
                if ($document->kind === 'scope' && $document->status === 'active' && $data['status'] !== 'active') {
                    $this->assertScopeMayBeArchived($document);
                }
                $metadata = Arr::only($data, ['description', 'property_type', 'publication_status']);
                $this->documents()->where('id', $document->id)->update(['name' => trim($data['name']), 'status' => $data['status']] + $metadata);
                break;
            case 'group':
                $parent = empty($data['parent']) ? null : $this->group($document, $data['parent']);
                $this->capacity($document->id, 1, 0);
                $this->depth($document, $parent, 1);
                $public = (string) Str::ulid();
                $this->groups($document->id)->insert(['tenant_id' => $this->context->id(), 'template_id' => $document->id,
                    'public_id' => $public, 'name' => trim($data['name']), 'type' => $data['type'], 'parent_id' => $parent?->id,
                    'position' => $this->nextPosition($this->groups($document->id)->where('parent_id', $parent?->id)), 'created_at' => now(), 'updated_at' => now()]);
                $result['group'] = $public;
                break;
            case 'move':
                $group = $this->group($document, $data['group']);
                $parent = empty($data['parent']) ? null : $this->group($document, $data['parent']);
                $nodes = $this->orderedGroups($document->id, $group->id);
                if ($parent !== null && $nodes->contains('id', $parent->id)) {
                    throw ValidationException::withMessages(['parent' => 'A group cannot contain itself or an ancestor.']);
                }
                $this->depth($document, $parent, $nodes->max('depth') + 1);
                $this->groups($document->id)->where('id', $group->id)->update(['parent_id' => $parent?->id, 'name' => trim($data['name']),
                    'position' => $this->nextPosition($this->groups($document->id)->where('parent_id', $parent?->id)), 'updated_at' => now()]);
                break;
            case 'remove-group':
                $group = $this->group($document, $data['group']);
                if (! empty($data['force'])) {
                    $hasQuotations = DB::table('boq_quotations')
                        ->where('tenant_id', $this->context->id())
                        ->where('template_id', $document->id)
                        ->exists();
                    if ($hasQuotations) {
                        throw new PlanConflict('Groups cannot be force-deleted after quotations have been generated for this BOQ.');
                    }
                    $subtreeIds = $this->orderedGroups($document->id, $group->id)->pluck('id')->all();
                    $lineIds = DB::table('boq_template_lines')
                        ->where('tenant_id', $this->context->id())
                        ->where('template_id', $document->id)
                        ->whereIn('group_id', $subtreeIds)
                        ->pluck('id')
                        ->all();
                    if ($lineIds !== []) {
                        $hasCalcHistory = DB::table('boq_line_calculations')
                            ->where('tenant_id', $this->context->id())
                            ->where('template_id', $document->id)
                            ->whereIn('line_id', $lineIds)
                            ->exists();
                        if ($hasCalcHistory) {
                            throw new PlanConflict('Groups containing lines with calculation history cannot be permanently deleted.');
                        }
                        DB::table('boq_template_lines')
                            ->where('tenant_id', $this->context->id())
                            ->where('template_id', $document->id)
                            ->whereIn('id', $lineIds)
                            ->delete();
                    }
                    DB::table('boq_template_groups')
                        ->where('tenant_id', $this->context->id())
                        ->where('template_id', $document->id)
                        ->whereIn('id', $subtreeIds)
                        ->whereNotNull('parent_id')
                        ->update(['parent_id' => null]);
                    DB::table('boq_template_groups')
                        ->where('tenant_id', $this->context->id())
                        ->where('template_id', $document->id)
                        ->whereIn('id', $subtreeIds)
                        ->delete();
                    break;
                }
                $hasHistory = DB::table('boq_template_lines')->where('tenant_id', $this->context->id())
                    ->where('template_id', $document->id)->where('group_id', $group->id)->exists();
                if ($this->groups($document->id)->where('parent_id', $group->id)->exists() || $hasHistory) {
                    throw new PlanConflict('Groups containing child groups or line history cannot be removed.');
                }
                $this->groups($document->id)->where('id', $group->id)->delete();
                break;
            case 'clone-group':
                $sourceGroup = $this->group($document, $data['group']);
                $parent = $sourceGroup->parent_id === null ? null : $this->groups($document->id)->where('id', $sourceGroup->parent_id)->firstOrFail();
                $nodes = $this->orderedGroups($document->id, $sourceGroup->id);
                $sourceLines = $this->lines($document->id)->whereIn('group_id', $nodes->pluck('id'))->orderBy('position')->orderBy('id')->get();
                $sourceInputs = DB::table('boq_line_calculations')->where('tenant_id', $this->context->id())
                    ->whereIn('id', $sourceLines->pluck('current_calculation_id')->filter())->pluck('inputs', 'id');
                $this->capacity($document->id, $nodes->count(), $sourceLines->count());
                $this->depth($document, $parent, $nodes->max('depth') + 1);
                $mapped = [];
                $position = $this->nextPosition($this->groups($document->id)->where('parent_id', $parent?->id));
                foreach ($nodes as $node) {
                    $isRoot = $node->id === $sourceGroup->id;
                    $newPublic = (string) Str::ulid();
                    $mapped[$node->id] = $this->groups($document->id)->insertGetId([
                        'tenant_id' => $this->context->id(),
                        'template_id' => $document->id,
                        'public_id' => $newPublic,
                        'name' => $isRoot ? mb_substr($node->name, 0, 132).' (Copy)' : $node->name,
                        'type' => $node->type,
                        'parent_id' => $mapped[$node->parent_id] ?? $parent?->id,
                        'position' => $isRoot ? $position++ : $node->position,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    if ($isRoot) {
                        $result['group'] = $newPublic;
                    }
                }
                foreach ($sourceLines as $line) {
                    $this->lines($document->id)->insert([
                        'tenant_id' => $this->context->id(),
                        'template_id' => $document->id,
                        'group_id' => $mapped[$line->group_id],
                        'public_id' => (string) Str::ulid(),
                        'catalogue_version_id' => $line->catalogue_version_id,
                        'quantity' => $line->quantity,
                        'included' => $line->included,
                        'details' => $this->detailsWithPricing($line->details, $sourceInputs->get($line->current_calculation_id)),
                        'position' => $line->position,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                break;
            case 'order':
                $this->reorder($document, $data);
                break;
            case 'line':
                $group = $this->group($document, $data['group']);
                $version = DB::table('boq_catalogue_item_versions as version')->join('boq_catalogue_items as item', function ($join) {
                    $join->on('item.id', '=', 'version.catalogue_item_id')->on('item.tenant_id', '=', 'version.tenant_id');
                })->where('version.tenant_id', $this->context->id())->where('version.public_id', $data['catalogue_version'])->whereIn('item.status', ['active', BoqCatalogueItem::ONE_OFF])->firstOrFail(['version.id']);
                $this->capacity($document->id, 0, 1);
                $public = (string) Str::ulid();
                $this->lines($document->id)->insert(['tenant_id' => $this->context->id(), 'template_id' => $document->id, 'group_id' => $group->id,
                    'public_id' => $public, 'catalogue_version_id' => $version->id, 'quantity' => $data['quantity'],
                    'position' => $this->nextPosition($this->lines($document->id)->where('group_id', $group->id)), 'created_at' => now(), 'updated_at' => now()]);
                $result['line'] = $public;
                break;
            case 'edit-line':
                $line = $this->lines($document->id)->where('public_id', $data['line'])->firstOrFail();
                $details = json_decode($line->details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                foreach (['material_rate', 'labour_rate'] as $field) {
                    if (isset($data[$field])) {
                        $details[$field.'_minor'] = PlanPrice::minor((string) $data[$field]);
                    }
                }
                if (isset($data['markup_percent'])) {
                    $details['markup_percent'] = $data['markup_percent'];
                }
                $placement = [];
                if (isset($data['group'])) {
                    $group = $this->group($document, $data['group']);
                    if ($line->group_id !== $group->id) {
                        $placement = ['group_id' => $group->id, 'position' => $this->nextPosition($this->lines($document->id)->where('group_id', $group->id))];
                    }
                }
                $this->lines($document->id)->where('id', $line->id)->update($placement + ['quantity' => $data['quantity'], 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'current_calculation_id' => null, 'updated_at' => now()]);
                break;
            case 'remove-line':
                $line = $this->lines($document->id)->where('public_id', $data['line'])->firstOrFail();
                if (DB::table('boq_line_calculations')->where('tenant_id', $this->context->id())->where('line_id', $line->id)->exists()) {
                    throw new PlanConflict('Calculated items retain their history and cannot be deleted.');
                }
                $this->lines($document->id)->where('id', $line->id)->delete();
                break;
            case 'clone':
            case 'apply':
                return $this->copy($document, $data, $operation === 'clone');
            default:
                throw new \LogicException('Unknown template operation.');
        }
        $result['revision'] = $this->bump($document);

        return $result;
    }

    private function group(object $document, string $public): object
    {
        return $this->groups($document->id)->where('public_id', $public)->firstOrFail();
    }

    private function nextPosition(Builder $query): int
    {
        return (int) $query->max('position') + 1;
    }

    private function bump(object $document): int
    {
        $this->documents()->where('id', $document->id)->update(['revision' => $document->revision + 1, 'updated_at' => now()]);

        return (int) $document->revision + 1;
    }

    private function capacity(int $document, int $groups, int $lines): void
    {
        if ($this->groups($document)->count() + $groups > 200 || $this->lines($document)->count() + $lines > 500) {
            throw ValidationException::withMessages(['scope' => 'A scope supports up to 200 groups and 500 items.']);
        }
    }

    private function depth(object $document, ?object $parent, int $height): void
    {
        while ($parent !== null) {
            $height++;
            if ($height > 8) {
                throw ValidationException::withMessages(['parent' => 'Groups support a maximum depth of eight.']);
            }
            $parent = $parent->parent_id === null ? null : $this->groups($document->id)->where('id', $parent->parent_id)->firstOrFail();
        }
    }

    /** @return Collection<int, object> */
    public function orderedGroups(int $document, ?int $root = null): Collection
    {
        $rows = $this->groups($document)->orderBy('position')->orderBy('id')->get();
        $children = $rows->groupBy(fn ($row) => $row->parent_id ?? 0);
        $ordered = collect();
        $walk = function (int $parent, int $depth) use (&$walk, $children, $ordered): void {
            if ($depth > 8) {
                throw new PlanConflict('Invalid group hierarchy.');
            }
            foreach ($children->get($parent, collect()) as $row) {
                $row->depth = $depth;
                $ordered->push($row);
                $walk($row->id, $depth + 1);
            }
        };
        if ($root === null) {
            $walk(0, 0);
        } else {
            $row = $rows->firstWhere('id', $root) ?? abort(404);
            $row->depth = 0;
            $ordered->push($row);
            $walk($row->id, 1);
        }

        return $ordered;
    }

    private function reorder(object $document, array $data): void
    {
        $group = empty($data['parent']) ? null : $this->group($document, $data['parent']);
        $query = $data['kind'] === 'groups' ? $this->groups($document->id)->where('parent_id', $group?->id)
            : $this->lines($document->id)->where('group_id', $group?->id);
        $known = $query->pluck('public_id')->sort()->values()->all();
        $given = $data['order'];
        sort($given);
        if ($known !== $given) {
            throw ValidationException::withMessages(['order' => 'Supply every sibling exactly once.']);
        }
        foreach ($data['order'] as $position => $public) {
            (clone $query)->where('public_id', $public)->update(['position' => $position + 1, 'updated_at' => now()]);
        }
    }

    private function copy(object $source, array $data, bool $clone): array
    {
        if (! $clone && $source->kind !== 'template') {
            throw new PlanConflict('Apply requires a reusable template source.');
        }
        if (! $clone && $source->publication_status !== 'published') {
            throw new PlanConflict('Publish this template before applying it.');
        }
        $rootGroup = empty($data['root']) ? null : $this->group($source, $data['root']);
        $target = $clone ? $this->document($this->create(['name' => $data['name'], 'kind' => 'template', 'type' => $rootGroup->type ?? $source->type,
            'description' => $source->description, 'property_type' => $source->property_type, 'publication_status' => 'draft'])['document']) : $this->document($data['target']);
        $templateComposition = ! $clone && $target->kind === 'template' && $source->type === 'work' && ! empty($data['parent']) && $target->id !== $source->id;
        if (! $clone && ((! $templateComposition && $target->kind !== 'scope') || $target->status !== 'active' || (int) $target->revision !== (int) $data['target_revision'])) {
            throw new PlanConflict('Choose an active, unchanged lead scope.');
        }
        $parent = empty($data['parent']) ? null : $this->group($target, $data['parent']);
        $root = empty($data['root']) ? null : $this->group($source, $data['root'])->id;
        $groups = $this->orderedGroups($source->id, $root);
        $lines = $this->lines($source->id)->whereIn('group_id', $groups->pluck('id'))->orderBy('position')->orderBy('id')->get();
        $this->capacity($target->id, $groups->count(), $lines->count());
        $this->depth($target, $parent, $groups->max('depth') + 1);
        $mapped = [];
        $position = $this->nextPosition($this->groups($target->id)->where('parent_id', $parent?->id));
        foreach ($groups as $group) {
            $mapped[$group->id] = $this->groups($target->id)->insertGetId(['tenant_id' => $this->context->id(), 'template_id' => $target->id,
                'public_id' => (string) Str::ulid(), 'name' => $group->name, 'type' => $group->type,
                'parent_id' => $mapped[$group->parent_id] ?? $parent?->id, 'position' => isset($mapped[$group->parent_id]) ? $group->position : $position++,
                'created_at' => now(), 'updated_at' => now()]);
        }
        $pricingInputs = DB::table('boq_line_calculations')->where('tenant_id', $this->context->id())
            ->whereIn('id', $lines->pluck('current_calculation_id')->filter())->pluck('inputs', 'id');
        foreach ($lines as $line) {
            $details = json_decode($line->details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $inputs = json_decode($pricingInputs->get($line->current_calculation_id) ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            if (! isset($details['markup_percent']) && isset($inputs['markup_percent'])) {
                $details['markup_percent'] = $inputs['markup_percent'];
            }
            // The copy is priced with the same waste, markup, discount and tax as its source.
            $carried = array_intersect_key($inputs, array_flip(['waste_percent', 'markup_percent', 'discount_percent', 'tax_percent']));
            if ($carried !== []) {
                $details['pricing_inputs'] = $carried + (is_array($details['pricing_inputs'] ?? null) ? $details['pricing_inputs'] : []);
            }
            $this->lines($target->id)->insert(['tenant_id' => $this->context->id(), 'template_id' => $target->id, 'group_id' => $mapped[$line->group_id],
                'public_id' => (string) Str::ulid(), 'catalogue_version_id' => $line->catalogue_version_id, 'quantity' => $line->quantity, 'included' => $line->included,
                'details' => $details === [] ? $line->details : json_encode($details, JSON_THROW_ON_ERROR), 'position' => $line->position, 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['document' => $target->public_id, 'revision' => $this->bump($target), 'groups' => $groups->count(), 'items' => $lines->count()];
    }

    /**
     * A duplicated line carries the measurements, waste, markup, discount and tax it was priced with,
     * so the copy costs the same as the original instead of falling back to workspace defaults.
     */
    private function detailsWithPricing(?string $details, ?string $inputs): ?string
    {
        if ($inputs === null) {
            return $details;
        }
        $decoded = json_decode($details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $decoded['pricing_inputs'] = json_decode($inputs, true, flags: JSON_THROW_ON_ERROR);

        return json_encode($decoded, JSON_THROW_ON_ERROR);
    }
}
