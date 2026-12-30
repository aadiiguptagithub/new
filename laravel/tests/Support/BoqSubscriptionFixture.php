<?php

namespace Tests\Support;

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BoqSubscriptionFixture
{
    public static function start(Tenant $tenant): array
    {
        $actor = PlatformUser::factory()->create(['role' => 'owner']);
        $plan = Plan::factory()->create(['created_by' => $actor->id]);
        DB::table('plan_versions')->where('id', $plan->latest_version_id)->update(['storage_limit_bytes' => 1_073_741_824]);
        $plan->forceFill(['status' => 'published', 'published_version_id' => $plan->latest_version_id])->save();
        app(ManageSubscriptions::class)->startTrial($actor, ['tenant' => $tenant->public_id, 'plan' => $plan->public_id,
            'request_key' => (string) Str::uuid(), 'cycle' => 'monthly', 'trial_days' => 14, 'grace_days' => 0]);

        return ['subscription_plan' => $plan->id, 'subscription_actor' => $actor->id];
    }

    public static function cleanup(int $tenant, array $fixture): void
    {
        foreach (['saas_email_outbox', 'renewal_work', 'subscription_period_grants', 'quota_claims', 'subscription_events', 'entitlement_usage', 'tenant_subscriptions'] as $table) {
            DB::table($table)->where('tenant_id', $tenant)->delete();
        }
        $actor = $fixture['subscription_actor'];
        $plan = $fixture['subscription_plan'];
        DB::table('platform_audit_events')->where('actor_id', $actor)->delete();
        DB::table('idempotency_keys')->where('scope', 'atelier:testing:platform:actor:'.$actor)->delete();
        DB::table('plans')->where('id', $plan)->where('created_by', $actor)->update(['latest_version_id' => null, 'published_version_id' => null, 'status' => 'draft']);
        DB::table('plan_events')->where('plan_id', $plan)->delete();
        DB::table('plan_versions')->where('plan_id', $plan)->delete();
        DB::table('plans')->where('id', $plan)->where('created_by', $actor)->delete();
        DB::table('platform_users')->where('id', $actor)->delete();
    }
}
