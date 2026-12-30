<?php

namespace Database\Factories;

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\Subscription;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Subscription> */
class SubscriptionFactory extends Factory
{
    protected $model = Subscription::class;

    public function definition(): array
    {
        $plan = Plan::factory()->create();
        $plan->forceFill(['status' => 'published', 'published_version_id' => $plan->latest_version_id])->save();

        return ['tenant_id' => app(TenantContext::class)->id(), 'plan_id' => $plan->id, 'plan_version_id' => $plan->latest_version_id, 'status' => 'trial', 'cycle' => 'monthly', 'starts_at' => now(), 'ends_at' => now()->addDays(14), 'grace_ends_at' => now()->addDays(17), 'created_by' => $plan->created_by];
    }
}
