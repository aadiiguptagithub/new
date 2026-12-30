<?php

namespace App\Domain\Boq;

use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\Models\BoqLineCalculation;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\FriendlyUrl;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class BoqCalculations
{
    public function __construct(private TenantContext $context, private BoqTemplateService $templates, private CostingEngine $engine) {}

    public function line(object $scope, string $line): object
    {
        return FriendlyUrl::where($this->templates->lines($scope->id), $line, 'boq_template_lines')->firstOrFail();
    }

    public function rate(object $line): object
    {
        $rate = DB::table('boq_catalogue_item_versions as v')->join('boq_units as u', function ($join) {
            $join->on('u.id', '=', 'v.unit_id')->on('u.tenant_id', '=', 'v.tenant_id');
        })->where('v.tenant_id', $this->context->id())->where('v.id', $line->catalogue_version_id)
            ->firstOrFail(['v.public_id', 'v.name', 'v.version', 'v.material_rate_minor', 'v.labour_rate_minor', 'v.default_waste_bps', 'u.code', 'u.name as unit_name', 'u.measurement_type']);
        $details = json_decode($line->details ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $rate->name = $details['name'] ?? $rate->name;
        $rate->code = $details['unit']['code'] ?? $rate->code;
        $rate->unit_name = $details['unit']['name'] ?? $rate->unit_name;
        $rate->measurement_type = $details['unit']['measurement_type'] ?? $rate->measurement_type;
        $rate->material_rate_minor = $details['material_rate_minor'] ?? $rate->material_rate_minor;
        $rate->labour_rate_minor = $details['labour_rate_minor'] ?? $rate->labour_rate_minor;

        return $rate;
    }

    public function history(object $scope, object $line): Builder
    {
        return DB::table('boq_line_calculations')->where('tenant_id', $this->context->id())->where('template_id', $scope->id)->where('line_id', $line->id);
    }

    public function result(object $line, array $input): array
    {
        $rate = $this->rate($line);

        return $this->engine->calculate($input, ['code' => $rate->code, 'name' => $rate->unit_name, 'measurement_type' => $rate->measurement_type],
            ['material_rate_minor' => $rate->material_rate_minor, 'labour_rate_minor' => $rate->labour_rate_minor]);
    }

    public function save(User $actor, string $template, string $publicLine, array $data): array
    {
        return DB::transaction(function () use ($actor, $template, $publicLine, $data): array {
            app(BoqAccess::class)->lock();
            $current = User::whereKey($actor->id)->where('status', 'active')->firstOrFail();
            Gate::forUser($current)->authorize('create', BoqCategory::class);
            $scope = $this->templates->document($template);
            $line = $this->line($scope, $publicLine);
            $data['request_key'] = strtolower($data['request_key']);
            $fingerprint = hash('sha256', json_encode($this->canonical([$scope->public_id, $line->public_id, $data]), JSON_THROW_ON_ERROR));
            $prior = DB::table('boq_line_calculations')->where('tenant_id', $this->context->id())->where('request_hash', hash('sha256', $data['request_key']))->first();
            if ($prior !== null) {
                if (! hash_equals($prior->payload_hash, $fingerprint)) {
                    throw new PlanConflict('This calculation request was already used with different data.');
                }

                return $this->present($prior);
            }
            if ($scope->status !== 'active' || (int) $scope->revision !== (int) $data['revision']) {
                throw new PlanConflict('This scope changed or was archived. Reload before saving a calculation.');
            }
            $result = $this->result($line, $data);
            MeasurementRefused::whenEmpty($result, $data);
            $rate = $this->rate($line);
            $result['catalogue_version'] = $rate->public_id;
            $result['item_name'] = $rate->name;
            $result['catalogue_version_number'] = $rate->version;
            $input = array_diff_key($data, array_flip(['revision', 'request_key']));
            $snapshot = new BoqLineCalculation;
            $snapshot->forceFill([
                'public_id' => (string) Str::ulid(), 'tenant_id' => $this->context->id(), 'template_id' => $scope->id,
                'line_id' => $line->id, 'catalogue_version_id' => $line->catalogue_version_id,
                'version' => (int) $this->history($scope, $line)->max('version') + 1, 'scope_revision' => $scope->revision + 1,
                'request_hash' => hash('sha256', $data['request_key']), 'payload_hash' => $fingerprint,
                'inputs' => json_encode($input, JSON_THROW_ON_ERROR), 'result' => json_encode($result, JSON_THROW_ON_ERROR),
                'created_by' => $actor->id, 'created_at' => now(),
            ])->save();
            $id = $snapshot->id;
            $this->templates->lines($scope->id)->where('id', $line->id)->update(['current_calculation_id' => $id, 'quantity' => $result['measured_quantity'], 'updated_at' => now()]);
            $this->templates->documents()->where('id', $scope->id)->update(['revision' => $scope->revision + 1, 'updated_at' => now()]);

            return $this->present($this->history($scope, $line)->where('id', $id)->firstOrFail());
        }, 3);
    }

    public function present(object $calculation): array
    {
        return ['calculation' => $calculation->public_id, 'version' => $calculation->version, 'revision' => $calculation->scope_revision,
            'inputs' => json_decode($calculation->inputs, true, flags: JSON_THROW_ON_ERROR),
            'result' => json_decode($calculation->result, true, flags: JSON_THROW_ON_ERROR), 'created_at' => $calculation->created_at];
    }

    private function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonical($item);
            }
        }

        return $value;
    }
}
