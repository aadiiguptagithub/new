<?php

namespace App\Domain\Crm;

use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SiteVisitMeasurements
{
    /** @var array<string, array{label:string,expression:string,fields:list<string>,kind:string,unit_imperial:string,unit_metric:string}> */
    public const FORMULAS = [
        'area_lw' => [
            'label' => 'Floor / Ceiling Area (L × W)',
            'expression' => 'L × W × Qty',
            'fields' => ['length', 'width', 'qty'],
            'kind' => 'area',
            'unit_imperial' => 'sq.ft',
            'unit_metric' => 'sq.m',
        ],
        'area_lh' => [
            'label' => 'Wall / Wardrobe / Partition (L × H)',
            'expression' => 'L × H × Qty',
            'fields' => ['length', 'height', 'qty'],
            'kind' => 'area',
            'unit_imperial' => 'sq.ft',
            'unit_metric' => 'sq.m',
        ],
        'wall_net' => [
            'label' => 'Wall Minus Opening (L × H − Ded.)',
            'expression' => '(L × H − Deduction) × Qty',
            'fields' => ['length', 'height', 'deduction', 'qty'],
            'kind' => 'area',
            'unit_imperial' => 'sq.ft',
            'unit_metric' => 'sq.m',
        ],
        'four_walls' => [
            'label' => '4 Walls Paint Area (2 × (L+W) × H − Ded.)',
            'expression' => '2 × (L + W) × H − Deduction',
            'fields' => ['length', 'width', 'height', 'deduction'],
            'kind' => 'area',
            'unit_imperial' => 'sq.ft',
            'unit_metric' => 'sq.m',
        ],
        'running_length' => [
            'label' => 'Running Length (L × Qty)',
            'expression' => 'L × Qty',
            'fields' => ['length', 'qty'],
            'kind' => 'length',
            'unit_imperial' => 'rft',
            'unit_metric' => 'rm',
        ],
        'perimeter' => [
            'label' => 'Room Perimeter (2 × (L + W))',
            'expression' => '2 × (L + W) × Qty',
            'fields' => ['length', 'width', 'qty'],
            'kind' => 'length',
            'unit_imperial' => 'rft',
            'unit_metric' => 'rm',
        ],
        'volume' => [
            'label' => 'Volume / Storage Box (L × W × H)',
            'expression' => 'L × W × H × Qty',
            'fields' => ['length', 'width', 'height', 'qty'],
            'kind' => 'volume',
            'unit_imperial' => 'cu.ft',
            'unit_metric' => 'cu.m',
        ],
        'count' => [
            'label' => 'Count / Electrical Points (Qty)',
            'expression' => 'Qty',
            'fields' => ['qty'],
            'kind' => 'count',
            'unit_imperial' => 'nos',
            'unit_metric' => 'nos',
        ],
    ];

    /** Linear conversion factors into feet (imperial) or metres (metric) */
    public const UNITS = [
        'ft' => ['label' => 'Feet (ft)', 'system' => 'imperial', 'factor' => 1.0],
        'in' => ['label' => 'Inches (in)', 'system' => 'imperial', 'factor' => 1.0 / 12.0],
        'm' => ['label' => 'Metres (m)', 'system' => 'metric', 'factor' => 1.0],
        'cm' => ['label' => 'Centimetres (cm)', 'system' => 'metric', 'factor' => 0.01],
        'mm' => ['label' => 'Millimetres (mm)', 'system' => 'metric', 'factor' => 0.001],
    ];

    public function __construct(
        private TenantContext $context,
        private LeadDirectory $leads,
        private SiteVisitWorkflow $workflow,
        private SiteVisitAttachments $attachments,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int|string, UploadedFile|null>  $uploadedPhotos
     * @return array<string, mixed>
     */
    public function save(string $leadRef, string $taskRef, User $actor, array $data, array $uploadedPhotos = []): array
    {
        // Pre-validate uploaded photos before doing any writes
        foreach ($uploadedPhotos as $idx => $file) {
            if ($file instanceof UploadedFile) {
                [$kind] = VisitMedia::inspect($file);
                if ($kind !== 'photo') {
                    throw ValidationException::withMessages([
                        "item_photos.{$idx}" => 'Only image photos (JPG, PNG, WebP, GIF) can be attached to measurement rows.',
                    ]);
                }
            }
        }

        $tenant = $this->context->id();
        $member = DB::table('memberships as member')
            ->leftJoin('workspace_roles as role', fn ($join) => $join->on('role.id', '=', 'member.custom_role_id')->on('role.tenant_id', '=', 'member.tenant_id'))
            ->where('member.tenant_id', $tenant)->where('member.user_id', $actor->id)->where('member.status', 'active')
            ->first(['member.*', 'role.permissions as custom_role_permissions']);
        abort_if($member === null, 403);

        [$lead, $task] = $this->workflow->task($leadRef, $taskRef);
        abort_unless($this->workflow->canHandleVisit($member, $task), 403);
        abort_unless($task->state === 'open' && $task->visit_submitted_at === null, 422, 'Submitted or closed site visits are read-only.');

        $roomTitle = trim((string) ($data['room_title'] ?? ''));
        if ($roomTitle === '') {
            throw ValidationException::withMessages(['room_title' => 'Enter a room or area name (e.g. Living Room).']);
        }

        $rawItems = is_array($data['items'] ?? null) ? $data['items'] : [];
        if ($rawItems === []) {
            throw ValidationException::withMessages(['items' => 'Add at least one measurement row.']);
        }

        $preparedRows = [];
        foreach ($rawItems as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $formulaKey = (string) ($item['formula'] ?? 'area_lw');
            if (! isset(self::FORMULAS[$formulaKey])) {
                throw ValidationException::withMessages(["items.{$idx}.formula" => 'Choose a valid measurement formula.']);
            }
            $formulaMeta = self::FORMULAS[$formulaKey];
            $unitKey = (string) ($item['unit'] ?? 'ft');
            if (! isset(self::UNITS[$unitKey])) {
                $unitKey = 'ft';
            }

            $length = $this->positiveFloat($item['length'] ?? null);
            $width = $this->positiveFloat($item['width'] ?? null);
            $height = $this->positiveFloat($item['height'] ?? null);
            $deduction = $this->positiveFloat($item['deduction'] ?? null);
            $qty = max(0.01, $this->positiveFloat($item['qty'] ?? 1) ?: 1.0);

            foreach ($formulaMeta['fields'] as $reqField) {
                if ($reqField === 'deduction' || $reqField === 'qty') {
                    continue;
                }
                $val = match ($reqField) {
                    'length' => $length,
                    'width' => $width,
                    'height' => $height,
                };
                if ($val <= 0) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.{$reqField}" => 'Enter a value greater than 0 for '.ucfirst($reqField).' in row '.(((int) $idx) + 1).'.',
                    ]);
                }
            }

            $calc = self::calculate($formulaKey, $unitKey, $length, $width, $height, $deduction, $qty);
            $preparedRows[] = [
                'idx' => $idx,
                'label' => trim((string) ($item['label'] ?? '')) ?: $formulaMeta['label'],
                'formula' => $formulaKey,
                'formula_meta' => $formulaMeta,
                'unit' => $unitKey,
                'length' => $length,
                'width' => $width,
                'height' => $height,
                'deduction' => $deduction,
                'qty' => $qty,
                'calc' => $calc,
                'notes' => trim((string) ($item['notes'] ?? '')) ?: null,
            ];
        }

        if ($preparedRows === []) {
            throw ValidationException::withMessages(['items' => 'Add at least one valid measurement row.']);
        }

        // Resolve or ensure the default "Measurements" folder for photo uploads
        $this->attachments->ensureDefaultFolders([(int) $task->id]);
        $measurementsFolderPublicId = DB::table('visit_folders')
            ->where('tenant_id', $tenant)
            ->where('task_id', $task->id)
            ->where('name', 'Measurements')
            ->value('public_id');

        $computedItems = [];
        foreach ($preparedRows as $row) {
            $formulaMeta = $row['formula_meta'];
            $photoMeta = null;
            $file = $uploadedPhotos[$row['idx']] ?? null;
            if ($file instanceof UploadedFile) {
                $uploaded = $this->attachments->upload(
                    $lead->public_id,
                    $task->public_id,
                    $file,
                    $actor->id,
                    is_string($measurementsFolderPublicId) ? $measurementsFolderPublicId : null,
                );
                $photoMeta = [
                    'public_id' => $uploaded->public_id,
                    'name' => $uploaded->original_name,
                    'mime_type' => $uploaded->mime_type,
                ];
            }

            $computedItems[] = [
                'id' => (string) Str::ulid(),
                'label' => $row['label'],
                'formula' => $row['formula'],
                'formula_label' => $formulaMeta['label'],
                'unit' => $row['unit'],
                'length' => in_array('length', $formulaMeta['fields'], true) ? round($row['length'], 3) : null,
                'width' => in_array('width', $formulaMeta['fields'], true) ? round($row['width'], 3) : null,
                'height' => in_array('height', $formulaMeta['fields'], true) ? round($row['height'], 3) : null,
                'deduction' => in_array('deduction', $formulaMeta['fields'], true) ? round($row['deduction'], 3) : null,
                'qty' => in_array('qty', $formulaMeta['fields'], true) ? round($row['qty'], 2) : 1,
                'result' => $row['calc']['value'],
                'result_unit' => $row['calc']['unit'],
                'notes' => $row['notes'],
                'photo' => $photoMeta,
            ];
        }

        return DB::transaction(function () use ($tenant, $leadRef, $taskRef, $actor, $roomTitle, $computedItems, $data): array {
            [$leadRow, $visitRow] = $this->workflow->task($leadRef, $taskRef);
            abort_unless($visitRow->state === 'open' && $visitRow->visit_submitted_at === null, 422, 'Submitted or closed site visits are read-only.');

            $report = json_decode($visitRow->visit_report ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $entries = is_array($report['visit_measurements'] ?? null) ? $report['visit_measurements'] : [];

            $requestKey = (string) ($data['request_key'] ?? '');
            if ($requestKey !== '') {
                foreach ($entries as $existing) {
                    if (($existing['request_key'] ?? '') === $requestKey) {
                        return $existing;
                    }
                }
            }

            $entry = [
                'id' => (string) Str::ulid(),
                'request_key' => $requestKey !== '' ? $requestKey : null,
                'room_title' => mb_substr($roomTitle, 0, 120),
                'items' => $computedItems,
                'recorded_at' => now('UTC')->toIso8601String(),
                'author_id' => $actor->id,
                'author_name' => $actor->name,
            ];

            $entries[] = $entry;
            $report['visit_measurements'] = $entries;

            DB::table('lead_tasks')->where('tenant_id', $tenant)->where('id', $visitRow->id)->update([
                'visit_report' => json_encode($report, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);

            $this->leads->activity($leadRow, $actor->id, 'visit.measured', details: [
                'task' => $visitRow->public_id,
                'room' => $entry['room_title'],
                'rows' => count($computedItems),
            ]);

            return $entry;
        }, 3);
    }

    public function destroy(string $leadRef, string $taskRef, string $measurementId, User $actor): void
    {
        DB::transaction(function () use ($leadRef, $taskRef, $measurementId, $actor): void {
            $tenant = $this->context->id();
            $member = DB::table('memberships as member')
                ->leftJoin('workspace_roles as role', fn ($join) => $join->on('role.id', '=', 'member.custom_role_id')->on('role.tenant_id', '=', 'member.tenant_id'))
                ->where('member.tenant_id', $tenant)->where('member.user_id', $actor->id)->where('member.status', 'active')
                ->lockForUpdate()->firstOrFail(['member.*', 'role.permissions as custom_role_permissions']);

            [$lead, $task] = $this->workflow->task($leadRef, $taskRef);
            abort_unless($this->workflow->canHandleVisit($member, $task), 403);
            abort_unless($task->state === 'open' && $task->visit_submitted_at === null, 422, 'Submitted or closed site visits are read-only.');

            $report = json_decode($task->visit_report ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $entries = is_array($report['visit_measurements'] ?? null) ? $report['visit_measurements'] : [];
            $index = array_search($measurementId, array_column($entries, 'id'), true);
            abort_if($index === false, 404);

            $isSupervisor = empty($member->custom_role_id) && in_array($member->role, ['owner', 'site_visitor_lead'], true);
            abort_unless($isSupervisor || (int) ($entries[$index]['author_id'] ?? 0) === (int) $actor->id, 403);

            array_splice($entries, $index, 1);
            $report['visit_measurements'] = $entries;

            DB::table('lead_tasks')->where('tenant_id', $tenant)->where('id', $task->id)->update([
                'visit_report' => json_encode($report, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);

            $this->leads->activity($lead, $actor->id, 'visit.note_deleted', details: [
                'task' => $task->public_id,
                'measurement_id' => $measurementId,
            ]);
        }, 3);
    }

    /** @return array{value:float,unit:string} */
    public static function calculate(
        string $formulaKey,
        string $unitKey,
        float $length,
        float $width,
        float $height,
        float $deduction,
        float $qty,
    ): array {
        $meta = self::FORMULAS[$formulaKey] ?? self::FORMULAS['area_lw'];
        $u = self::UNITS[$unitKey] ?? self::UNITS['ft'];
        $f = $u['factor'];
        $l = $length * $f;
        $w = $width * $f;
        $h = $height * $f;
        $d = max(0.0, $deduction);
        $n = max(0.0, $qty);

        $raw = match ($formulaKey) {
            'area_lw' => $l * $w * $n,
            'area_lh' => $l * $h * $n,
            'wall_net' => max(0.0, ($l * $h) - $d) * $n,
            'four_walls' => max(0.0, (2.0 * ($l + $w) * $h) - $d),
            'running_length' => $l * $n,
            'perimeter' => 2.0 * ($l + $w) * $n,
            'volume' => $l * $w * $h * $n,
            'count' => $n,
            default => $l * $w * $n,
        };

        $outUnit = $u['system'] === 'metric' ? $meta['unit_metric'] : $meta['unit_imperial'];

        return [
            'value' => round($raw, 2),
            'unit' => $outUnit,
        ];
    }

    private function positiveFloat(mixed $value): float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return 0.0;
        }

        return max(0.0, (float) $value);
    }
}
