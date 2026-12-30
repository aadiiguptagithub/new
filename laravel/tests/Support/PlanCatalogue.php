<?php

namespace Tests\Support;

use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Support\Str;

trait PlanCatalogue
{
    use PanelSession;

    protected function planActor(string $role = 'owner'): PlatformUser
    {
        $actor = PlatformUser::factory()->create(['role' => $role, 'password' => 'acceptance-test-passphrase']);
        $this->signIntoPanel($actor);

        return $actor;
    }

    protected function planPayload(array $overrides = []): array
    {
        return array_replace(['request_key' => (string) Str::uuid(), 'code' => 'studio-'.Str::lower((string) Str::ulid()), 'name' => 'Studio Pro', 'description' => 'For growing studios', 'currency' => 'INR', 'monthly_price' => '1299.95', 'annual_price' => '12999.50'], $overrides);
    }
}
