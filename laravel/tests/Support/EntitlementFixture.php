<?php

namespace Tests\Support;

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait EntitlementFixture
{
    protected function integrationFixture(): array
    {
        $company = $this->entitlementFixture();
        DB::table('plan_versions')->where('id', $company['plan']->latest_version_id)
            ->update(['meta_integration' => true, 'google_integration' => true]);

        return $company;
    }

    protected function entitlementFixture(bool $start = true): array
    {
        $actor = PlatformUser::factory()->create(['role' => 'owner', 'password' => 'acceptance-test-passphrase']);
        $tenant = Tenant::create(['name' => 'Entitlement fixture', 'slug' => 'entitlement-'.Str::ulid()]);
        $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
        DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => 'owner', 'status' => 'active']);
        $plan = Plan::factory()->create();
        $plan->forceFill(['status' => 'published', 'published_version_id' => $plan->latest_version_id])->save();
        $payload = ['request_key' => (string) Str::uuid(), 'tenant' => $tenant->public_id, 'plan' => $plan->public_id, 'cycle' => 'monthly', 'trial_days' => 14, 'grace_days' => 3];
        $result = $start ? app(ManageSubscriptions::class)->startTrial($actor, $payload) : null;

        return compact('actor', 'tenant', 'user', 'plan', 'payload', 'result');
    }
}
