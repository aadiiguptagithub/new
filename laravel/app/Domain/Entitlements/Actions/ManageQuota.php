<?php

namespace App\Domain\Entitlements\Actions;

use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Entitlements\SubscriptionStatus;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\WhatsAppModule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

class ManageQuota
{
    public function __construct(private TenantContext $context) {}

    public function reserve(QuotaResource $resource, string $reference, int $amount = 1): array
    {
        if (trim($reference) === '' || strlen($reference) > 160 || $amount < 1 || $amount > 1099511627776) {
            throw new InvalidArgumentException('A bounded reference and positive quota amount are required.');
        }
        $tenantId = $this->context->id();

        return DB::transaction(function () use ($tenantId, $resource, $reference, $amount) {
            $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
            $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->lockForUpdate()->first();
            if ($tenant?->status !== 'active' || $subscription === null || now()->lessThan($subscription->starts_at) || ! SubscriptionStatus::from($subscription->status)->effective($subscription->ends_at, $subscription->grace_ends_at)->allowsAccess()) {
                throw new EntitlementDenied('An active company and available subscription are required.');
            }
            $claim = DB::table('quota_claims')->where('tenant_id', $tenantId)->where('resource', $resource->value)->where('key_hash', hash('sha256', $reference))->lockForUpdate()->first();
            if ($claim !== null) {
                if ((int) $claim->amount !== $amount || $claim->released_at !== null) {
                    throw new PlanConflict('This quota reference was changed or already released.');
                }

                return json_decode($claim->response, true, flags: JSON_THROW_ON_ERROR);
            }
            $version = DB::table('plan_versions')->where('id', $subscription->plan_version_id)->firstOrFail();
            $usage = DB::table('entitlement_usage')->where('tenant_id', $tenantId)->where('resource', $resource->value)->lockForUpdate()->first();
            $limit = (int) $version->{$resource->limitColumn()};
            if ($usage === null || $amount > $limit - (int) $usage->used) {
                throw new EntitlementDenied('The subscription '.$resource->value.' limit has been reached.');
            }
            $response = ['claim' => (string) Str::ulid(), 'resource' => $resource->value, 'amount' => $amount];
            DB::table('quota_claims')->insert(['public_id' => $response['claim'], 'tenant_id' => $tenantId, 'resource' => $resource->value, 'key_hash' => hash('sha256', $reference), 'amount' => $amount, 'response' => json_encode($response, JSON_THROW_ON_ERROR), 'created_at' => now()]);
            DB::table('entitlement_usage')->where('id', $usage->id)->increment('used', $amount);
            $this->forgetSnapshotMemo($tenantId);

            return $response;
        }, 3);
    }

    public function release(QuotaResource $resource, string $reference): bool
    {
        $tenantId = $this->context->id();

        return DB::transaction(function () use ($tenantId, $resource, $reference) {
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
            $claim = DB::table('quota_claims')->where('tenant_id', $tenantId)->where('resource', $resource->value)->where('key_hash', hash('sha256', $reference))->lockForUpdate()->first();
            if ($claim === null || $claim->released_at !== null) {
                return false;
            }
            $usage = DB::table('entitlement_usage')->where('tenant_id', $tenantId)->where('resource', $resource->value)->lockForUpdate()->firstOrFail();
            if ((int) $usage->used < (int) $claim->amount) {
                throw new LogicException('Quota accounting invariant failed.');
            }
            DB::table('entitlement_usage')->where('id', $usage->id)->decrement('used', (int) $claim->amount);
            DB::table('quota_claims')->where('id', $claim->id)->update(['released_at' => now()]);
            $this->forgetSnapshotMemo($tenantId);

            return true;
        }, 3);
    }

    public function snapshot(): array
    {
        $tenantId = $this->context->id();
        $req = app()->bound('request') ? request() : null;
        $canMemoize = $req !== null && $req->attributes->get('_active_http_dispatch') === true && DB::transactionLevel() === 0;
        $memoKey = 'quota_snapshot:'.$tenantId;
        if ($canMemoize && $req->attributes->has($memoKey)) {
            $cached = $req->attributes->get($memoKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $tenant = DB::table('tenants')->where('id', $tenantId)->firstOrFail();
        $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->first();
        $version = $subscription ? DB::table('plan_versions')->where('id', $subscription->plan_version_id)->firstOrFail() : null;
        $status = $subscription ? SubscriptionStatus::from($subscription->status)->effective($subscription->ends_at, $subscription->grace_ends_at) : null;
        $access = $tenant->status === 'active' && $status?->allowsAccess() && now()->greaterThanOrEqualTo($subscription->starts_at);
        $usage = DB::table('entitlement_usage')->where('tenant_id', $tenantId)->pluck('used', 'resource');
        $resources = [];
        foreach (QuotaResource::cases() as $resource) {
            $limit = (int) ($version->{$resource->limitColumn()} ?? 0);
            $used = (int) ($usage[$resource->value] ?? 0);
            $resources[$resource->value] = ['used' => $used, 'limit' => $limit, 'available' => $access ? max(0, $limit - $used) : 0];
        }

        $automationLevel = $access ? (string) ($version->automation_level ?? 'none') : 'none';
        $snapshot = [
            'tenant' => $tenant->public_id,
            'subscription' => $subscription?->public_id,
            'status' => $status->value ?? 'unconfigured',
            'access' => (bool) $access,
            'plan_version' => $version?->public_id,
            'resources' => $resources,
            'features' => [
                'unlimited_leads' => (bool) ($access && ($version->unlimited_leads ?? true)),
                'boq_pdf_only' => (bool) ($version->boq_pdf_only ?? false),
                'meta_integration' => (bool) ($access && $version?->meta_integration),
                'google_integration' => (bool) ($access && $version?->google_integration),
                'conversion_api' => (bool) ($access && ($version->conversion_api ?? false)),
                'personal_whatsapp' => (bool) ($access && ($version->personal_whatsapp ?? false)),
                'whatsapp_business_api' => (bool) ($access && ($version->whatsapp_business_api ?? false)),
                'whatsapp_business_api_coming_soon' => ! WhatsAppModule::enabled(),
                'automation' => in_array($automationLevel, ['standard', 'advanced'], true),
                'automation_level' => $automationLevel,
                'site_visit' => (bool) ($access && ($version->site_visit ?? false)),
                'mobile_app' => (bool) ($access && ($version->mobile_app ?? false)),
                'web_access' => (bool) ($access && ($version->web_access ?? true)),
                'custom_seats' => (bool) ($version->custom_seats ?? false),
                'custom_storage' => (bool) ($version->custom_storage ?? false),
            ],
        ];
        if ($canMemoize) {
            $req->attributes->set($memoKey, $snapshot);
        }

        return $snapshot;
    }

    private function forgetSnapshotMemo(int $tenantId): void
    {
        if (app()->bound('request')) {
            request()->attributes->remove('quota_snapshot:'.$tenantId);
        }
    }
}
