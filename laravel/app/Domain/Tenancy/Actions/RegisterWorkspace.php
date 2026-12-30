<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Crm\LeadForms;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RegisterWorkspace
{
    /**
     * @param array{
     *     name: string,
     *     company_name: string,
     *     email: string,
     *     phone?: ?string,
     *     city?: ?string,
     *     password?: string,
     *     password_hash?: string,
     *     password_is_hashed?: bool,
     *     plan_version?: ?string,
     *     cycle?: ?string
     * } $data
     * @return array{user: User, tenant: Tenant, selected_paid_version: ?PlanVersion}
     */
    public function handle(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $baseSlug = Str::slug($data['company_name']) ?: 'studio';
            $slug = $baseSlug;
            if (DB::table('tenants')->where('slug', $slug)->exists()) {
                $slug = Str::limit($baseSlug, 48, '').'-'.Str::lower(Str::random(6));
            }

            $tenant = new Tenant;
            $tenant->forceFill([
                'name' => trim($data['company_name']),
                'slug' => $slug,
                'status' => 'active',
                'contact_name' => trim($data['name']),
                'contact_email' => mb_strtolower(trim($data['email'])),
                'phone' => isset($data['phone']) && trim($data['phone']) !== '' ? trim($data['phone']) : null,
                'city' => isset($data['city']) && trim($data['city']) !== '' ? trim($data['city']) : null,
                'revision' => 1,
            ])->save();
            app(WorkspaceDeviceToken::class)->ensureTenantToken((int) $tenant->id);

            $user = new User;
            $user->forceFill([
                'public_id' => (string) Str::ulid(),
                'name' => trim($data['name']),
                'email' => mb_strtolower(trim($data['email'])),
                'password' => ! empty($data['password_is_hashed']) && is_string($data['password_hash'] ?? null)
                    ? $data['password_hash']
                    : Hash::make((string) ($data['password'] ?? '')),
                'email_verified_at' => now(),
                'status' => 'active',
                'security_version' => 1,
            ])->save();

            $membershipPublicId = (string) Str::ulid();
            DB::table('memberships')->insert([
                'public_id' => $membershipPublicId,
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'role' => 'owner',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // This browser is let in without the PIN, but the owner's next device will be asked for it.
            app(EmailWorkspacePin::class)->queue((int) $tenant->id, $user->email);

            $cycle = BillingCycle::normalize($data['cycle'] ?? 'monthly');
            $selectedVersion = null;
            if (! empty($data['plan_version'])) {
                $selectedVersion = Plan::query()->onSale()
                    ->whereHas('publishedVersion', fn ($q) => $q->where('public_id', $data['plan_version']))
                    ->with('publishedVersion')
                    ->first()
                    ?->publishedVersion;
            }

            $freeVersion = Plan::freeOnSale();

            $selectedPaidVersion = null;
            // Without a free plan on sale a new company still gets limits: a trial of the cheapest plan, or the last free one.
            $provisionVersion = $selectedVersion ?? $freeVersion ?? Plan::cheapestOnSale() ?? Plan::lastFree();
            if ($selectedVersion !== null && $selectedVersion->amountForCycle($cycle) > 0) {
                $selectedPaidVersion = $selectedVersion;
                if ($freeVersion !== null) {
                    $provisionVersion = $freeVersion;
                }
            }

            if ($provisionVersion !== null) {
                $isFree = $provisionVersion->amountForCycle($cycle) === 0;
                $status = $isFree ? 'active' : 'trial';
                $endsAt = $isFree
                    ? BillingCycle::addPeriod(now(), $cycle)
                    : now()->addDays(14);
                $platformActorId = PlatformUser::query()->orderBy('id')->value('id');
                $subPublicId = (string) Str::ulid();

                $subId = DB::table('tenant_subscriptions')->insertGetId([
                    'public_id' => $subPublicId,
                    'tenant_id' => $tenant->id,
                    'plan_id' => $provisionVersion->plan_id,
                    'plan_version_id' => $provisionVersion->id,
                    'status' => $status,
                    'cycle' => $isFree ? 'monthly' : $cycle,
                    'starts_at' => now(),
                    'ends_at' => $endsAt,
                    'grace_ends_at' => $endsAt->copy()->addDays(7),
                    'revision' => 1,
                    'created_by' => $platformActorId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach (QuotaResource::cases() as $resource) {
                    DB::table('entitlement_usage')->insert([
                        'tenant_id' => $tenant->id,
                        'resource' => $resource->value,
                        'used' => $resource === QuotaResource::Seats ? 1 : 0,
                    ]);
                }

                $claimResponse = ['claim' => (string) Str::ulid(), 'resource' => 'seats', 'amount' => 1];
                DB::table('quota_claims')->insert([
                    'public_id' => $claimResponse['claim'],
                    'tenant_id' => $tenant->id,
                    'resource' => 'seats',
                    'key_hash' => hash('sha256', 'membership:'.$membershipPublicId),
                    'amount' => 1,
                    'response' => json_encode($claimResponse, JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);

                DB::table('subscription_events')->insert([
                    'subscription_id' => $subId,
                    'tenant_id' => $tenant->id,
                    'revision' => 1,
                    'action' => $isFree ? 'free.activated' : 'trial.started',
                    'from_status' => null,
                    'to_status' => $status,
                    'actor_id' => $platformActorId,
                    'created_at' => now(),
                ]);
            }

            LeadForms::ensureDefaultSiteVisitTemplates((int) $tenant->id);

            LeadForms::ensureDefaultSiteVisitTemplates((int) $tenant->id);

            return [
                'user' => $user,
                'tenant' => $tenant,
                'selected_paid_version' => $selectedPaidVersion,
            ];
        });
    }
}
