<?php

namespace App\Domain\Boq;

use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\FriendlyUrl;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class BoqWorkspace
{
    public function __construct(private TenantContext $context, private BoqTemplateService $templates, private CostingEngine $engine, private BoqLeadScope $leadScope) {}

    public function scopes(): Builder
    {
        return $this->templates->documents()->where('kind', 'scope');
    }

    /** Leads in the BOQ Builder queue; a BOQ Maker sees only the leads given to them. */
    public function transferredLeads(): Builder
    {
        return $this->leadScope->limitLeads(DB::table('leads')->where('leads.tenant_id', $this->context->id())
            ->whereNull('leads.archived_at')->whereNotNull('leads.boq_transferred_at'));
    }

    /** A lead is open to BOQ work once it is in the BOQ Builder list or already has a BOQ. */
    public function coversLead(object $lead): bool
    {
        return $this->leadScope->allowsLead((int) $lead->id)
            && ($lead->boq_transferred_at !== null || $this->scopes()->where('lead_id', $lead->id)->exists());
    }

    public function activeScope(?int $lead = null): ?object
    {
        return $this->scopes()->where('status', 'active')->when($lead !== null, fn ($rows) => $rows->where('lead_id', $lead))
            ->latest('id')->first(['id', 'tenant_id', 'lead_id', 'public_id', 'name', 'revision', 'status']);
    }

    public function create(User $actor, string $lead, array $data): array
    {
        return DB::transaction(function () use ($actor, $lead, $data): array {
            app(BoqAccess::class)->lock();
            $current = User::whereKey($actor->id)->where('status', 'active')->firstOrFail();
            Gate::forUser($current)->authorize('create', BoqCategory::class);

            return $this->templates->mutate('create', ['lead' => $lead, 'kind' => 'scope', 'type' => 'project', 'name' => $data['name'], 'request_key' => $data['request_key']]);
        }, 3);
    }

    public function scope(string $public): object
    {
        return FriendlyUrl::where($this->scopes(), $public, 'boq_templates')->firstOrFail();
    }

    public function versions(int $scope): Builder
    {
        return DB::table('boq_workspace_versions')->where('tenant_id', $this->context->id())->where('template_id', $scope);
    }

    public function savedVersion(object $scope, string $public): array
    {
        $row = FriendlyUrl::where($this->versions($scope->id), $public)->firstOrFail();
        $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
        // MySQL normalizes JSON object order. Restore the writer's field order
        // before checking the original hash, including for pre-existing versions.
        $ordered = $this->orderedSnapshotFields($snapshot, ['scope', 'name', 'revision', 'status', 'lead', 'lines', 'groups', 'totals',
            'charge_label', 'charge_tax_percent', 'missing_calculations', 'ready', 'quote_valid_until', 'payment_schedule', 'terms_conditions', 'revision_reason']);
        $ordered['lead'] = $this->orderedSnapshotFields($snapshot['lead'], ['id', 'name', 'email', 'phone']);
        $ordered['lines'] = array_map(fn (array $line) => $this->orderedSnapshotFields($line, ['line', 'group', 'room', 'name',
            'specification', 'image', 'quantity', 'included', 'rate_version', 'calculation', 'result', 'trade']), $snapshot['lines']);
        if (isset($ordered['payment_schedule']) && is_array($ordered['payment_schedule'])) {
            $ordered['payment_schedule'] = array_map(
                fn (array $stage) => $this->orderedSnapshotFields($stage, ['label', 'percent', 'amount_minor']),
                $ordered['payment_schedule']
            );
        }
        $ordered['groups'] = array_map(fn (array $group) => $this->orderedSnapshotFields($group, ['group', 'name', 'parent', 'depth',
            'total_minor', 'cost_minor']), $snapshot['groups']);
        $ordered['totals'] = $this->orderedSnapshotFields($snapshot['totals'], ['material_cost_minor', 'labour_cost_minor', 'cost_minor',
            'subtotal_minor', 'discount_minor', 'taxable_minor', 'tax_minor', 'total_minor', 'margin_minor', 'additional_charge_minor',
            'charge_tax_minor', 'grand_total_minor', 'budget_minor', 'budget_remaining_minor']);
        if (! hash_equals($row->snapshot_hash, hash('sha256', json_encode($ordered, JSON_THROW_ON_ERROR)))) {
            throw new PlanConflict('Saved BOQ could not be verified.');
        }

        return $ordered;
    }

    private function orderedSnapshotFields(array $data, array $keys): array
    {
        return array_replace(array_intersect_key(array_fill_keys($keys, null), $data), $data);
    }

    public function summary(object $scope, bool $editor = false, bool $saveTrade = false): array
    {
        $lead = DB::table('leads')->where('tenant_id', $this->context->id())->where('id', $scope->lead_id)->firstOrFail();
        $groups = $this->templates->orderedGroups($scope->id);
        $byId = $groups->keyBy('id');
        $keys = ['material_cost_minor', 'labour_cost_minor', 'cost_minor', 'subtotal_minor', 'discount_minor', 'taxable_minor', 'tax_minor', 'total_minor', 'margin_minor'];
        $totals = array_fill_keys($keys, 0);
        $insights = [];
        foreach ($groups as $group) {
            $insights[$group->public_id] = ['group' => $group->public_id, 'name' => $group->name, 'parent' => $byId->get($group->parent_id)?->public_id, 'depth' => $group->depth, 'total_minor' => 0, 'cost_minor' => 0];
        }
        $lines = [];
        $missing = [];
        $categoryTotals = [];
        foreach ($this->lineRows($scope, $editor, $saveTrade)->get() as $row) {
            $group = $byId->get($row->group_id);
            $line = $this->describeLine($row, $group, $editor, $saveTrade);
            $lines[] = $line;
            $result = $line['result'];
            if (! $row->included) {
                continue;
            }
            if ($result === null) {
                $missing[] = $row->public_id;

                continue;
            }
            if ($editor) {
                $trade = $line['trade'];
                $categoryTotals[$trade] = $this->sum($categoryTotals[$trade] ?? 0, $result['subtotal_minor']);
            }
            foreach ($keys as $key) {
                $totals[$key] = $this->sum($totals[$key], $result[$key], signed: $key === 'margin_minor');
            }
            while ($group !== null) {
                $insights[$group->public_id] = $this->groupTotal($insights[$group->public_id], $result);
                $group = $byId->get($group->parent_id);
            }
        }
        $charges = $this->engine->calculate(['method' => 'manual', 'rows' => [['Q' => '1']], 'tax_percent' => bcdiv((string) $scope->charge_tax_bps, '100', 2)],
            ['code' => 'nos', 'name' => 'Charge', 'measurement_type' => 'count'], ['material_rate_minor' => $scope->additional_charge_minor, 'labour_rate_minor' => 0]);
        $totals['additional_charge_minor'] = (int) $scope->additional_charge_minor;
        $totals['charge_tax_minor'] = $charges['tax_minor'];
        $totals['grand_total_minor'] = $this->sum($totals['total_minor'], $charges['total_minor']);
        $totals['budget_minor'] = (int) $scope->budget_minor;
        $totals['budget_remaining_minor'] = (int) $scope->budget_minor - $totals['grand_total_minor'];
        $groupRows = [];
        foreach ($groups as $room) {
            $groupRows[] = ['group' => $room->public_id, 'name' => $room->name, 'parent' => $byId->get($room->parent_id)?->public_id,
                'depth' => $room->depth, 'total_minor' => $insights[$room->public_id]['total_minor'], 'cost_minor' => $insights[$room->public_id]['cost_minor']]
                + ($editor ? ['type' => $room->type] : []);
        }

        arsort($categoryTotals);
        $paymentSchedule = $this->resolvePaymentSchedule($scope->payment_schedule ?? null, $totals['grand_total_minor']);
        $termsConditions = isset($scope->terms_conditions) && trim((string) $scope->terms_conditions) !== ''
            ? trim((string) $scope->terms_conditions)
            : null;

        return ['scope' => $scope->public_id, 'name' => $scope->name, 'revision' => (int) $scope->revision, 'status' => $scope->status,
            'lead' => ['id' => $lead->public_id, 'name' => $lead->name, 'email' => $lead->email, 'phone' => $lead->phone],
            'lines' => $lines, 'groups' => $groupRows, 'totals' => $totals, 'charge_label' => $scope->charge_label,
            'charge_tax_percent' => bcdiv((string) $scope->charge_tax_bps, '100', 2), 'missing_calculations' => $missing,
            'ready' => $missing === [] && count(array_filter($lines, fn ($line) => $line['included'])) > 0]
            + ($scope->quote_valid_until === null ? [] : ['quote_valid_until' => $scope->quote_valid_until])
            + ($paymentSchedule === [] ? [] : ['payment_schedule' => $paymentSchedule])
            + ($termsConditions === null ? [] : ['terms_conditions' => $termsConditions])
            + ($editor ? [
                'category_totals' => array_slice($categoryTotals, 0, 5, true),
                'lead_context' => ['url_reference' => $lead->url_reference, 'assignee_id' => $lead->assignee_id, 'intake' => $lead->intake],
            ] : []);
    }

    /**
     * The rooms and work groups of a BOQ, parents first, without its items.
     *
     * @return list<array{group: string, name: string, parent: ?string, type: string}>
     */
    public function groupRows(object $scope): array
    {
        $groups = $this->templates->orderedGroups($scope->id);
        $byId = $groups->keyBy('id');

        $rows = [];
        foreach ($groups as $group) {
            $rows[] = ['group' => $group->public_id, 'name' => $group->name, 'parent' => $byId->get($group->parent_id)?->public_id, 'type' => $group->type];
        }

        return $rows;
    }

    /** The lines of a BOQ with their rate, saved costing and, for the editor, everything the item form shows. */
    private function lineRows(object $scope, bool $editor, bool $saveTrade = false): Builder
    {
        $rows = $this->templates->lines($scope->id)
            ->join('boq_catalogue_item_versions as rate', function ($join) {
                $join->on('rate.id', '=', 'boq_template_lines.catalogue_version_id')->on('rate.tenant_id', '=', 'boq_template_lines.tenant_id');
            })->leftJoin('boq_line_calculations as calc', function ($join) {
                $join->on('calc.id', '=', 'boq_template_lines.current_calculation_id')->on('calc.tenant_id', '=', 'boq_template_lines.tenant_id')
                    ->on('calc.template_id', '=', 'boq_template_lines.template_id')->on('calc.line_id', '=', 'boq_template_lines.id');
            })->orderBy('boq_template_lines.position')->orderBy('boq_template_lines.id');
        $columns = ['boq_template_lines.public_id', 'boq_template_lines.group_id', 'boq_template_lines.quantity', 'boq_template_lines.included',
            'rate.name', 'rate.specification', 'rate.public_id as rate_version', 'calc.public_id as calculation', 'calc.result', 'boq_template_lines.details'];
        if ($editor || $saveTrade) {
            $rows->join('boq_catalogue_items as item', function ($join) {
                $join->on('item.id', '=', 'rate.catalogue_item_id')->on('item.tenant_id', '=', 'rate.tenant_id');
            })->join('boq_categories as trade', function ($join) {
                $join->on('trade.id', '=', 'item.category_id')->on('trade.tenant_id', '=', 'item.tenant_id');
            });
            $columns[] = 'trade.name as trade';
        }
        if ($editor) {
            $rows->leftJoin('boq_subcategories as subcategory', function ($join) {
                $join->on('subcategory.id', '=', 'item.subcategory_id')->on('subcategory.tenant_id', '=', 'item.tenant_id');
            })->join('boq_units as unit', function ($join) {
                $join->on('unit.id', '=', 'rate.unit_id')->on('unit.tenant_id', '=', 'rate.tenant_id');
            });
            $columns = [...$columns, 'item.code', 'item.status as item_status', 'trade.public_id as category_id', 'subcategory.name as subcategory', 'subcategory.public_id as subcategory_id',
                'unit.code as unit', 'unit.public_id as unit_id', 'unit.name as unit_name', 'unit.measurement_type as unit_type', 'rate.material_rate_minor', 'rate.labour_rate_minor', 'rate.default_waste_bps', 'calc.inputs'];
        }

        return $rows->select($columns);
    }

    /** @return array<string, mixed> */
    private function describeLine(object $row, object $group, bool $editor, bool $saveTrade = false): array
    {
        $result = $row->result === null ? null : json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);
        $details = json_decode($row->details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $classification = $editor ? ($details['classification'] ?? ['trade' => $row->trade, 'subcategory' => $row->subcategory,
            'category_id' => $row->category_id, 'subcategory_id' => $row->subcategory_id]) : [];
        $baseLine = ['line' => $row->public_id, 'group' => $group->public_id, 'room' => $group->name, 'name' => $details['name'] ?? $row->name,
            'specification' => array_key_exists('specification', $details) ? $details['specification'] : $row->specification]
            + (! empty($details['image']) ? ['image' => $details['image']] : [])
            + ['quantity' => $row->quantity, 'included' => (bool) $row->included,
                'rate_version' => $row->rate_version, 'calculation' => $row->calculation, 'result' => $result];

        return $baseLine
            + ($saveTrade ? ['trade' => $details['classification']['trade'] ?? $row->trade] : [])
            + ($editor ? $classification + ['code' => $details['code'] ?? $row->code, 'unit' => $details['unit']['code'] ?? $row->unit,
                'unit_id' => $details['unit']['id'] ?? $row->unit_id, 'unit_name' => $details['unit']['name'] ?? $row->unit_name,
                'unit_type' => $details['unit']['measurement_type'] ?? $row->unit_type,
                'brand' => $details['brand'] ?? null, 'execution_notes' => $details['execution_notes'] ?? null,
                'material_rate_minor' => (int) ($details['material_rate_minor'] ?? $row->material_rate_minor),
                'labour_rate_minor' => (int) ($details['labour_rate_minor'] ?? $row->labour_rate_minor),
                'default_waste_bps' => (int) $row->default_waste_bps,
                // Whether its catalogue item can still be picked for a new line.
                'in_catalogue' => $row->item_status === 'active',
                'inputs' => json_decode($row->inputs ?? '{}', true, flags: JSON_THROW_ON_ERROR)] : []);
    }

    /**
     * One line as the item form needs it, without loading the rest of the BOQ.
     *
     * @return array<string, mixed>|null null when the line is not in this BOQ, or no longer
     */
    public function editorLine(object $scope, string $reference): ?array
    {
        $row = FriendlyUrl::where($this->lineRows($scope, editor: true), $reference, 'boq_template_lines')->first();
        $group = $row === null ? null : $this->templates->groups($scope->id)->where('id', $row->group_id)->first(['public_id', 'name']);

        return $group === null ? null : $this->describeLine($row, $group, editor: true);
    }

    /** Changes whenever the line does, so a form can tell whether it still shows the saved item. */
    public static function lineStamp(array $line): string
    {
        // Renaming the room or archiving the catalogue item is not a change to the line.
        return hash('sha256', json_encode(array_diff_key($line, ['room' => true, 'in_catalogue' => true]), JSON_THROW_ON_ERROR));
    }

    /**
     * Two people often work on one BOQ. A save that started from an older revision is refused, except an item
     * that is new or that nobody else touched: the other change was to something else.
     */
    private function requireCurrent(object $scope, string $operation, array $data): void
    {
        if ($scope->status === 'active' && (int) $scope->revision === (int) $data['revision']) {
            return;
        }
        $stamp = $operation === 'item' ? ($data['line_stamp'] ?? null) : null;
        if ($stamp === null) {
            throw new PlanConflict('This BOQ changed or was archived. Reload it before saving.');
        }
        if ($scope->status !== 'active') {
            throw new BoqConflict('This BOQ was archived, so items cannot be saved in it.', 'archived');
        }
        if (empty($data['line'])) {
            return;
        }
        $line = $this->editorLine($scope, $data['line']);
        $current = ['revision' => (int) $scope->revision];
        if ($line === null) {
            throw new BoqConflict('This item was removed from the BOQ while you were editing it.', 'item_removed', $current);
        }
        $now = self::lineStamp($line);
        if (! hash_equals($now, $stamp)) {
            throw new BoqConflict('This item was changed in another tab or by another member while you were editing it.', 'item_changed', $current + ['line_stamp' => $now]);
        }
    }

    public function mutate(User $actor, string $public, string $operation, array $data): array
    {
        return DB::transaction(function () use ($actor, $public, $operation, $data): array {
            app(BoqAccess::class)->lock();
            $actor = User::whereKey($actor->id)->where('status', 'active')->firstOrFail();
            Gate::forUser($actor)->authorize('create', BoqCategory::class);
            $scope = $this->scope($public);
            $canonicalScopeId = $scope->public_id;
            $data['request_key'] = strtolower($data['request_key']);
            ksort($data);
            $payload = hash('sha256', json_encode([$canonicalScopeId, $operation, $data], JSON_THROW_ON_ERROR));
            $claim = DB::table('boq_template_requests')->where('tenant_id', $this->context->id())->where('key_hash', hash('sha256', 'workspace:'.$data['request_key']));
            $prior = $claim->first();
            if ($prior !== null) {
                if (! hash_equals($prior->payload_hash, $payload)) {
                    throw new BoqConflict('This workspace request key was already used for different data.', 'already_saved');
                }

                return json_decode($prior->response, true, flags: JSON_THROW_ON_ERROR);
            }
            $this->requireCurrent($scope, $operation, $data);
            $response = ['scope' => $canonicalScopeId];
            if (in_array($operation, ['snapshot', 'prepare-quotation'], true)) {
                $summary = $this->summary($scope, saveTrade: true);
                if (! $summary['ready']) {
                    $pending = count($summary['missing_calculations']);
                    throw new PlanConflict($pending === 0
                        ? 'This BOQ has no items yet. Add at least one item with its measurement before saving a version.'
                        : $pending.' '.Str::plural('item', $pending).' still '.($pending === 1 ? 'needs' : 'need').' a measurement. Calculate '.($pending === 1 ? 'it' : 'them').' before saving a BOQ version.');
                }
                $version = $this->versions($scope->id)->where('scope_revision', $scope->revision)->first();
                if ($version === null) {
                    $snapshot = json_encode($summary + ['revision_reason' => $data['reason'] ?? null], JSON_THROW_ON_ERROR);
                    $versionId = (string) Str::ulid();
                    $this->versions($scope->id)->insert(['tenant_id' => $this->context->id(), 'template_id' => $scope->id,
                        'public_id' => $versionId, 'scope_revision' => $scope->revision, 'snapshot_hash' => hash('sha256', $snapshot),
                        'snapshot' => $snapshot, 'created_by' => $actor->id, 'created_at' => now()]);
                } else {
                    $versionId = $version->public_id;
                }
                $response['version'] = $versionId;
                $response['revision'] = (int) $scope->revision;
                if ($operation === 'prepare-quotation') {
                    $response['quotation'] = app(BoqQuotations::class)->prepare($actor, $versionId, $data)['quotation'];
                }
            } elseif ($operation === 'item') {
                $response += app(BoqLineEditor::class)->save($actor, $scope, $data);
            } elseif ($operation === 'price-line') {
                $response += app(BoqLineEditor::class)->saveInline($actor, $scope, $data);
                $summary = $this->summary($scope, editor: true);
                $response += ['totals' => $summary['totals'], 'ready' => $summary['ready'], 'category_totals' => $summary['category_totals']];
            } elseif ($operation === 'calculate-pending') {
                $editor = app(BoqLineEditor::class);
                $pending = $this->templates->lines($scope->id)
                    ->where('included', true)
                    ->whereNull('current_calculation_id')
                    ->orderBy('position')
                    ->orderBy('id')
                    ->pluck('public_id');
                foreach ($pending as $linePublicId) {
                    $scope = $this->scope($public);
                    $editor->saveInline($actor, $scope, ['line' => $linePublicId, 'request_key' => (string) Str::uuid()]);
                }
                $scope = $this->scope($public);
                $summary = $this->summary($scope, editor: true);
                $response += ['revision' => (int) $scope->revision, 'calculated' => $pending->count(), 'totals' => $summary['totals'], 'ready' => $summary['ready']];
            } else {
                // A save that changes nothing keeps the revision, so a quotation already sent
                // from this BOQ stays current and can still be accepted and converted.
                $changed = true;
                if ($operation === 'remove-item') {
                    $line = $this->templates->lines($scope->id)->where('public_id', $data['line'])->firstOrFail();
                    $this->templates->lines($scope->id)->where('id', $line->id)->update(['archived_at' => now(), 'updated_at' => now()]);
                } elseif ($operation === 'line') {
                    $line = $this->templates->lines($scope->id)->where('public_id', $data['line'])->firstOrFail();
                    $group = $this->templates->groups($scope->id)->where('public_id', $data['group'])->firstOrFail();
                    $placement = $line->group_id === $group->id ? [] : ['group_id' => $group->id,
                        'position' => (int) $this->templates->lines($scope->id)->where('group_id', $group->id)->max('position') + 1];
                    $changed = $placement !== [] || (bool) $line->included !== (bool) $data['included'];
                    if ($changed) {
                        $this->templates->lines($scope->id)->where('id', $line->id)->update($placement + [
                            'included' => (bool) $data['included'], 'updated_at' => now()]);
                    }
                } elseif ($operation === 'settings') {
                    $settingsUpdate = [
                        'budget_minor' => $this->money($data['budget']), 'additional_charge_minor' => $this->money($data['additional_charge']),
                        'charge_tax_bps' => (int) DecimalMath::multiply(DecimalMath::input($data['charge_tax_percent'], '100', 2), '100'),
                        'charge_label' => trim($data['charge_label']),
                        'quote_valid_until' => array_key_exists('quote_valid_until', $data) ? $data['quote_valid_until'] : $scope->quote_valid_until,
                    ];
                    if (array_key_exists('installments', $data) || ! empty($data['payment_schedule_present'])) {
                        $normalizedStages = $this->normalizeInstallments($data['installments'] ?? []);
                        $settingsUpdate['payment_schedule'] = $normalizedStages === [] ? null : json_encode($normalizedStages, JSON_THROW_ON_ERROR);
                    }
                    if (array_key_exists('terms_conditions', $data)) {
                        $trimmedTerms = trim((string) ($data['terms_conditions'] ?? ''));
                        $settingsUpdate['terms_conditions'] = $trimmedTerms === '' ? null : $trimmedTerms;
                    }
                    $changed = $this->settingsDiffer($scope, $settingsUpdate);
                    if ($changed) {
                        $this->templates->documents()->where('id', $scope->id)->update($settingsUpdate);
                    }
                } else {
                    throw new \LogicException('Unknown workspace action.');
                }
                if ($changed) {
                    $this->templates->documents()->where('id', $scope->id)->update(['revision' => $scope->revision + 1, 'updated_at' => now()]);
                }
                $response['revision'] = (int) $scope->revision + ($changed ? 1 : 0);
            }
            $claim->insert(['tenant_id' => $this->context->id(), 'key_hash' => hash('sha256', 'workspace:'.$data['request_key']),
                'payload_hash' => $payload, 'response' => json_encode($response, JSON_THROW_ON_ERROR), 'created_at' => now()]);

            return $response;
        }, 3);
    }

    /**
     * Whether a settings save would change what is stored on the BOQ.
     *
     * @param  array<string, mixed>  $update
     */
    private function settingsDiffer(object $scope, array $update): bool
    {
        foreach ($update as $column => $value) {
            $current = $scope->{$column} ?? null;
            $same = match ($column) {
                'payment_schedule' => json_decode((string) ($current ?? 'null'), true) == json_decode((string) ($value ?? 'null'), true),
                'quote_valid_until' => ($current === null ? '' : substr((string) $current, 0, 10)) === ($value === null ? '' : substr((string) $value, 0, 10)),
                'charge_label', 'terms_conditions' => (string) ($current ?? '') === (string) ($value ?? ''),
                default => (int) $current === (int) $value,
            };
            if (! $same) {
                return true;
            }
        }

        return false;
    }

    private function money(string $value): int
    {
        return (int) DecimalMath::multiply(DecimalMath::input($value, '99999999999', 2), '100');
    }

    private function groupTotal(array $insight, array $result): array
    {
        return array_replace($insight, [
            'total_minor' => $this->sum($insight['total_minor'], $result['total_minor']),
            'cost_minor' => $this->sum($insight['cost_minor'], $result['cost_minor']),
        ]);
    }

    private function sum(int $left, int $right, bool $signed = false): int
    {
        $value = $left + $right;
        if (abs($value) > 99999999999999 || (! $signed && $value < 0)) {
            throw new \DomainException('BOQ total exceeds the supported amount.');
        }

        return $value;
    }

    /**
     * @return list<array{label: string, percent: string}>
     */
    private function normalizeInstallments(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }
        $stages = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $label = trim((string) ($row['label'] ?? ''));
            $pctRaw = trim((string) ($row['percent'] ?? ''));
            if ($label === '' || $pctRaw === '' || ! is_numeric($pctRaw)) {
                continue;
            }
            $formatted = rtrim(rtrim(number_format(round((float) $pctRaw, 2), 2, '.', ''), '0'), '.');
            $pct = DecimalMath::input($formatted, '100', 2);
            if (bccomp($pct, '0', 4) <= 0) {
                continue;
            }
            $stages[] = ['label' => $label, 'percent' => $pct];
        }

        return $stages;
    }

    /**
     * @return list<array{label: string, percent: string, amount_minor: int}>
     */
    private function resolvePaymentSchedule(?string $json, int $grandTotalMinor): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (! is_array($decoded) || $decoded === []) {
            return [];
        }
        $validStages = [];
        foreach ($decoded as $stage) {
            if (! is_array($stage) || empty($stage['label']) || ! isset($stage['percent'])) {
                continue;
            }
            $validStages[] = [
                'label' => (string) $stage['label'],
                'percent' => (string) $stage['percent'],
            ];
        }
        if ($validStages === []) {
            return [];
        }
        $stages = [];
        $allocated = 0;
        $allocatedPercent = '0';
        $lastIndex = count($validStages) - 1;
        foreach ($validStages as $idx => $stage) {
            $pct = $stage['percent'];
            if ($idx === $lastIndex) {
                $amount = max(0, $grandTotalMinor - $allocated);
                // The last stage takes whatever is left, so label it with what is left (33.33 × 3 → 33.34).
                $remainder = bcsub('100', $allocatedPercent, 2);
                if ($lastIndex > 0 && bccomp($remainder, '0', 2) > 0 && is_numeric($pct) && bccomp($remainder, (string) $pct, 2) !== 0) {
                    $pct = DecimalMath::input(str_contains($remainder, '.') ? rtrim(rtrim($remainder, '0'), '.') : $remainder, '100', 2);
                }
            } else {
                $amount = (int) DecimalMath::round(DecimalMath::multiply((string) $grandTotalMinor, DecimalMath::divide($pct, '100')), 0);
                $allocated += $amount;
                $allocatedPercent = is_numeric($pct) ? bcadd($allocatedPercent, (string) $pct, 4) : $allocatedPercent;
            }
            $stages[] = [
                'label' => $stage['label'],
                'percent' => $pct,
                'amount_minor' => $amount,
            ];
        }

        return $stages;
    }
}
