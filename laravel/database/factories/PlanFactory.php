<?php

namespace Database\Factories;

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Plan> */
class PlanFactory extends Factory
{
    protected $model = Plan::class;

    public function definition(): array
    {
        return ['code' => 'test-'.Str::lower((string) Str::ulid()), 'name' => 'Acceptance plan', 'description' => null, 'created_by' => PlatformUser::factory()];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Plan $plan) {
            $version = new PlanVersion;
            $version->forceFill(['plan_id' => $plan->id, 'version' => 1, 'name' => $plan->name, 'description' => null, 'currency' => 'INR', 'monthly_amount_minor' => 10000, 'annual_amount_minor' => 100000, 'created_by' => $plan->created_by, 'seat_limit' => 3, 'project_limit' => 3, 'storage_limit_bytes' => 100, 'site_visit' => true])->save();
            $plan->forceFill(['latest_version_id' => $version->id])->save();
        });
    }
}
