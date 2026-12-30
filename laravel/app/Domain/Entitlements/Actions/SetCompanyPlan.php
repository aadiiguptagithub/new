<?php

namespace App\Domain\Entitlements\Actions;

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\Models\Subscription;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\PlanExtras;
use App\Domain\Entitlements\PlanStatus;
use App\Domain\Entitlements\PlanUsage;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Own limits or an own price for one company. It gets a plan of its own, hidden from everyone else, that starts
 * as a copy of the plan it is on. Its next payment is at the own price.
 */
class SetCompanyPlan
{
    public function __construct(
        private RunPlanMutation $mutations,
        private ManagePlanCatalogue $catalogue,
        private ManageSubscriptions $subscriptions,
        private RecordPlatformAudit $audit,
    ) {}

    /** @return array{body: array, status: int} */
    public function handle(PlatformUser $actor, int $tenantId, array $data): array
    {
        $terms = $this->catalogue->terms($data);
        $payload = ['tenant' => $tenantId, 'revision' => (int) $data['revision'], 'accept_over_limit' => (bool) ($data['accept_over_limit'] ?? false)] + $terms;

        return $this->mutations->handle($actor, $data['request_key'], 'subscription.own-plan', $payload, function () use ($actor, $tenantId, $payload, $terms): array {
            Gate::forUser($actor->fresh())->authorize('manageAccess', Tenant::class);
            $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
            $row = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->lockForUpdate()->first();
            if ($row === null || $tenant->status !== 'active') {
                throw new PlanConflict('An active company with a plan is required. Assign a plan first.');
            }
            if ((int) $row->revision !== $payload['revision']) {
                throw new PlanConflict('The subscription changed. Refresh before retrying.');
            }
            $current = PlanVersion::query()->findOrFail($row->plan_version_id);
            $code = Plan::OWN_PREFIX.strtolower((string) $tenant->public_id);
            $plan = Plan::query()->where('code', $code)->lockForUpdate()->first();
            if ($plan === null) {
                $plan = new Plan;
                $plan->forceFill(['code' => $code, 'name' => Str::limit((string) $current->name, 80, '').' (own)', 'description' => $current->description, 'created_by' => $actor->id])->save();
            }
            // What the form does not ask for stays as it is on the plan the company has now.
            $kept = array_diff_key($current->getAttributes(), array_flip(['id', 'public_id', 'plan_id', 'version', 'name', 'description', 'created_by', 'created_at', 'quarterly_amount_minor', 'half_yearly_amount_minor']));
            $version = $this->catalogue->append($plan, $actor, $terms + ['lead_limit' => PlanExtras::savedLeads((int) $current->id), 'ai_limit' => PlanExtras::aiPerDay((int) $current->id)] + $kept);
            $beyond = PlanUsage::beyond(PlanUsage::of($tenantId), $version);
            if ($beyond !== null && ! $payload['accept_over_limit']) {
                throw new PlanConflict('This company already uses more than these limits: '.$beyond.'. Raise them, or tick “Save even if it uses more than this”. Nothing is deleted then.');
            }
            $plan->forceFill(['status' => PlanStatus::Published, 'published_version_id' => $version->id])->save();
            PlanExtras::hide($plan->id, true);
            $updated = $this->subscriptions->placeOn($row, $version, (string) $row->cycle, 'subscription.own_plan', $actor->id);
            $this->audit->handle($actor->id, 'subscription.own_plan', (string) $updated->public_id, $tenantId, [
                'from' => $current->name.' v'.$current->version, 'to' => $plan->name.' v'.$version->version,
                'monthly_amount_minor' => $version->monthly_amount_minor, 'annual_amount_minor' => $version->annual_amount_minor,
            ] + ($beyond === null ? [] : ['over_limit' => Str::limit($beyond, 200)]));

            return ['body' => ['subscription' => $updated->public_id, 'plan' => $plan->public_id, 'revision' => (int) $updated->revision], 'status' => 200];
        }, Subscription::class);
    }
}
