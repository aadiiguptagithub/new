<?php

namespace App\Domain\Entitlements\Actions;

use App\Domain\Billing\ProRenewal;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\Models\Subscription;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\PlanUsage;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Entitlements\SubscriptionStatus;
use App\Domain\Entitlements\VerifiedSubscriptionPeriod;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Actions\SaasEmails;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ManageSubscriptions
{
    /** Free plans are renewed this many days before their period ends. */
    public const FREE_RENEW_AHEAD_DAYS = 3;

    public const FREE_GRACE_DAYS = 7;

    public function __construct(private RunPlanMutation $mutations, private TenantContext $context, private SaasEmails $emails) {}

    public function activateVerifiedPeriod(VerifiedSubscriptionPeriod $period): array
    {
        $tenantId = $this->context->id();
        if (! $period->isVerified() || $period->tenantId() !== $tenantId || trim($period->reference()) === '' || strlen($period->reference()) > 200) {
            throw new EntitlementDenied('A verified, tenant-owned billing period is required.');
        }
        $start = $period->startsAt();
        $end = $period->endsAt();
        $grace = $period->graceEndsAt();
        if ($end->lessThanOrEqualTo($start) || $grace->lessThan($end) || $grace->greaterThan($end->addDays(30)) || $end->greaterThan($start->addDays(BillingCycle::maxDays($period->cycle())))) {
            throw new EntitlementDenied('The verified billing period dates are invalid.');
        }
        $payload = ['tenant' => $tenantId, 'version' => $period->planVersionId(), 'cycle' => $period->cycle(), 'currency' => $period->currency(), 'amount' => $period->amountMinor(), 'start' => $start->toIso8601String(), 'end' => $end->toIso8601String(), 'grace' => $grace->toIso8601String()];
        $payloadHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $keyHash = hash('sha256', $period->reference());
        try {
            return DB::transaction(function () use ($tenantId, $payload, $payloadHash, $keyHash, $start, $end, $grace) {
                $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
                if ($tenant->status !== 'active') {
                    throw new EntitlementDenied('An active company is required.');
                }
                $row = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->lockForUpdate()->firstOrFail();
                $prior = DB::table('subscription_period_grants')->where('verification_hash', $keyHash)->lockForUpdate()->first();
                if ($prior !== null) {
                    if (! hash_equals($prior->payload_hash, $payloadHash)) {
                        throw new PlanConflict('This verified period reference was already used with different data.');
                    }

                    return json_decode($prior->response, true, flags: JSON_THROW_ON_ERROR);
                }
                $version = DB::table('plan_versions')->where('id', $row->plan_version_id)->firstOrFail();
                $amount = BillingCycle::amountFromVersion($version, (string) $row->cycle);
                if ((int) $row->plan_version_id !== $payload['version'] || $row->cycle !== $payload['cycle'] || $version->currency !== $payload['currency'] || (int) $amount !== $payload['amount']) {
                    throw new EntitlementDenied('The verified period does not match the assigned plan, cycle, currency and price.');
                }
                if (ProRenewal::applies($version, $row->cycle)) {
                    $grace = $end->addDays(ProRenewal::graceDays());
                }
                $underlying = $row->status === 'suspended' ? $row->suspended_from : $row->status;
                // A free period has nothing paid to overlap: the first payment after a free
                // plan was upgraded starts the paid period today.
                $paidBefore = ! self::runsOnFreePeriod($row) && (in_array($underlying, ['active', 'grace'], true)
                    || DB::table('subscription_period_grants')->where('subscription_id', $row->id)->exists());
                if ($paidBefore && $start->lessThan($row->ends_at)) {
                    throw new PlanConflict('Verified renewal periods must not overlap the current paid period.');
                }
                $coversNow = $paidBefore && now()->greaterThanOrEqualTo($row->starts_at) && now()->lessThan($row->ends_at);
                if ($start->isFuture() && (! $coversNow || ! $start->equalTo($row->ends_at))) {
                    throw new PlanConflict('A future renewal must continue the current paid period without a gap.');
                }
                $status = $row->status === 'suspended' ? 'suspended' : 'active';
                $response = ['subscription' => $row->public_id, 'status' => $status, 'revision' => (int) $row->revision + 1];
                DB::table('tenant_subscriptions')->where('id', $row->id)->update(['status' => $status, 'suspended_from' => $status === 'suspended' ? 'active' : null, 'starts_at' => $coversNow ? $row->starts_at : $start, 'ends_at' => $end, 'grace_ends_at' => $grace, 'revision' => $response['revision'], 'updated_at' => now()]);
                DB::table('subscription_period_grants')->insert(['tenant_id' => $tenantId, 'subscription_id' => $row->id, 'verification_hash' => $keyHash, 'payload_hash' => $payloadHash, 'response' => json_encode($response, JSON_THROW_ON_ERROR), 'created_at' => now()]);
                $this->event(DB::table('tenant_subscriptions')->where('id', $row->id)->firstOrFail(), 'period.activated', $row->status);

                return $response;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw new PlanConflict('The verified period reference has already been consumed.', previous: $exception);
        }
    }

    public function startTrial(PlatformUser $actor, array $data): array
    {
        return $this->provision($actor, $data, false);
    }

    public function activateFree(PlatformUser $actor, array $data): array
    {
        return $this->provision($actor, $data, true);
    }

    private function provision(PlatformUser $actor, array $data, bool $activeFree): array
    {
        $payload = ['tenant' => $data['tenant'], 'plan' => $data['plan'], 'cycle' => $data['cycle'], 'trial_days' => $activeFree ? 0 : (int) $data['trial_days'], 'grace_days' => $activeFree ? 0 : (int) ($data['grace_days'] ?? 0)];

        $statusField = isset($data['assignment']) ? 'assignment' : 'initial_status';

        return $this->mutations->handle($actor, $data['request_key'], $activeFree ? 'subscription.activate-free' : 'subscription.trial', $payload, function () use ($actor, $payload, $activeFree, $statusField) {
            $tenant = DB::table('tenants')->where('public_id', $payload['tenant'])->lockForUpdate()->firstOrFail();
            $plan = DB::table('plans')->where('public_id', $payload['plan'])->lockForUpdate()->firstOrFail();
            if ($tenant->status !== 'active' || $plan->status !== 'published' || $plan->published_version_id === null || DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->exists()) {
                throw new PlanConflict('An active company and published plan without an existing subscription are required.');
            }
            $version = DB::table('plan_versions')->where('id', $plan->published_version_id)->firstOrFail();
            $amount = BillingCycle::amountFromVersion($version, (string) $payload['cycle']);
            if ($activeFree && (int) $amount !== 0) {
                throw ValidationException::withMessages([$statusField => 'Paid plans require a verified payment. Create a trial or select a free plan.']);
            }
            $memberships = DB::table('memberships')->where('tenant_id', $tenant->id)->where('status', 'active')->get(['public_id']);
            if ((int) $version->seat_limit < max(1, $memberships->count())) {
                throw new PlanConflict('The plan must have enough configured seats for the existing members.');
            }
            $publicId = (string) Str::ulid();
            $status = $activeFree ? 'active' : 'trial';
            $endsAt = $activeFree ? BillingCycle::addPeriod(now(), (string) $payload['cycle']) : now()->addDays($payload['trial_days']);
            $id = DB::table('tenant_subscriptions')->insertGetId(['public_id' => $publicId, 'tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'plan_version_id' => $version->id, 'status' => $status, 'cycle' => $payload['cycle'], 'starts_at' => now(), 'ends_at' => $endsAt, 'grace_ends_at' => $endsAt->copy()->addDays($payload['grace_days']), 'revision' => 1, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            foreach (QuotaResource::cases() as $resource) {
                DB::table('entitlement_usage')->insert(['tenant_id' => $tenant->id, 'resource' => $resource->value, 'used' => $resource === QuotaResource::Seats ? $memberships->count() : 0]);
            }
            foreach ($memberships as $membership) {
                $response = ['claim' => (string) Str::ulid(), 'resource' => 'seats', 'amount' => 1];
                DB::table('quota_claims')->insert(['public_id' => $response['claim'], 'tenant_id' => $tenant->id, 'resource' => 'seats', 'key_hash' => hash('sha256', 'membership:'.$membership->public_id), 'amount' => 1, 'response' => json_encode($response, JSON_THROW_ON_ERROR), 'created_at' => now()]);
            }
            $row = DB::table('tenant_subscriptions')->where('id', $id)->firstOrFail();
            $this->event($row, $activeFree ? 'free.activated' : 'trial.started', null, $actor->id);

            return ['body' => ['subscription' => $publicId, 'status' => $status, 'revision' => 1], 'status' => 201];
        }, Subscription::class);
    }

    public function change(PlatformUser $actor, string $publicId, array $data): array
    {
        $payload = array_filter([
            'subscription' => $publicId,
            'action' => $data['action'],
            'revision' => (int) $data['revision'],
            'plan' => $data['plan'] ?? null,
            'cycle' => $data['cycle'] ?? null,
            'grace_days' => isset($data['grace_days']) ? (int) $data['grace_days'] : null,
            'days' => $data['action'] === 'extend' ? (int) ($data['days'] ?? 0) : null,
            'accept_over_limit' => ($data['accept_over_limit'] ?? false) ? true : null,
            'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null,
        ], static fn ($v) => $v !== null);

        $requestKey = (string) $data['request_key'];

        return $this->mutations->handle($actor, $requestKey, 'subscription.change', $payload, function () use ($actor, $payload, $requestKey) {
            $found = DB::table('tenant_subscriptions')->where('public_id', $payload['subscription'])->firstOrFail();
            $tenantRow = DB::table('tenants')->where('id', $found->tenant_id)->lockForUpdate()->firstOrFail();
            $row = DB::table('tenant_subscriptions')->where('id', $found->id)->lockForUpdate()->firstOrFail();
            if ((int) $row->revision !== $payload['revision']) {
                throw new PlanConflict('The subscription changed. Refresh before retrying.');
            }
            $status = SubscriptionStatus::from($row->status);
            $auditChanges = ['action' => $payload['action']];
            $event = 'subscription.'.$payload['action'];
            if (! empty($payload['note'])) {
                $auditChanges['note'] = $payload['note'];
            }

            if ($payload['action'] === 'suspend' && $status !== SubscriptionStatus::Suspended) {
                $updates = ['status' => SubscriptionStatus::Suspended->value, 'suspended_from' => $status->value];
            } elseif ($payload['action'] === 'resume' && $status === SubscriptionStatus::Suspended) {
                $next = SubscriptionStatus::from($row->suspended_from)->effective($row->ends_at, $row->grace_ends_at);
                $updates = ['status' => $next->value, 'suspended_from' => null];
            } elseif ($payload['action'] === 'change_plan') {
                if ($tenantRow->status !== 'active') {
                    throw new PlanConflict('Reactivate this company before changing its subscription plan.');
                }
                $plan = DB::table('plans')->where('public_id', $payload['plan'] ?? '')->where('status', 'published')->whereNotNull('published_version_id')->lockForUpdate()->first();
                if ($plan === null) {
                    throw new PlanConflict('Select an active published plan before changing subscription tier.');
                }
                $version = DB::table('plan_versions')->where('id', $plan->published_version_id)->firstOrFail();
                $nextCycle = $payload['cycle'] ?? $row->cycle;
                $targetAmount = BillingCycle::amountFromVersion($version, (string) $nextCycle);
                if ($targetAmount > 0) {
                    Gate::forUser($actor->fresh())->authorize('manageAccess', Tenant::class);
                }
                if ((int) $version->seat_limit < 1) {
                    throw new PlanConflict('This plan has no team seats configured. Set its limits first.');
                }
                $beyond = PlanUsage::beyond(PlanUsage::of((int) $row->tenant_id), $version);
                if ($beyond !== null && ! ($payload['accept_over_limit'] ?? false)) {
                    throw new PlanConflict('This workspace currently exceeds the selected plan limits: '.$beyond.'. Tick “Move even if it uses more than the plan allows” to move it anyway. Nothing is deleted then; the company only cannot add more.');
                }
                if ($beyond !== null) {
                    $auditChanges['over_limit'] = Str::limit($beyond, 200);
                }
                [$updates, $event] = $this->onVersion($row, $version, (string) $nextCycle, $event);
                $this->emails->planChanged((int) $row->tenant_id, (string) DB::table('plan_versions')->where('id', $row->plan_version_id)->value('name'),
                    (string) $version->name, (string) $row->public_id, (int) $row->revision + 1);
                $auditChanges += ['to_plan' => $plan->code, 'to_version' => (int) $version->version, 'cycle' => $nextCycle];
            } elseif ($payload['action'] === 'change_cycle') {
                $nextCycle = $payload['cycle'] ?? $row->cycle;
                $updates = ['cycle' => $nextCycle];
                $auditChanges += ['from_cycle' => $row->cycle, 'to_cycle' => $nextCycle];
            } elseif ($payload['action'] === 'renew') {
                if ($tenantRow->status !== 'active') {
                    throw new PlanConflict('Reactivate this company before renewing its subscription.');
                }
                if ($status === SubscriptionStatus::Suspended) {
                    throw new PlanConflict('Resume this subscription before renewing its billing period.');
                }
                $currentVersion = DB::table('plan_versions')->where('id', $row->plan_version_id)->first();
                $nextCycle = $payload['cycle'] ?? $row->cycle;
                $renewAmount = $currentVersion !== null
                    ? BillingCycle::amountFromVersion($currentVersion, (string) $nextCycle)
                    : 0;
                if ($renewAmount > 0) {
                    Gate::forUser($actor->fresh())->authorize('manageAccess', Tenant::class);
                }
                $currentEnd = CarbonImmutable::parse((string) $row->ends_at, 'UTC');
                $baseStart = $currentEnd->isFuture() ? $currentEnd : now()->toImmutable();
                $nextEnds = BillingCycle::addPeriod($baseStart, (string) $nextCycle);
                $graceDays = $currentVersion && ProRenewal::applies($currentVersion, $nextCycle)
                    ? ProRenewal::graceDays() : (int) ($payload['grace_days'] ?? ProRenewal::graceDays());
                $nextGrace = $nextEnds->addDays($graceDays);
                $updates = [
                    'status' => SubscriptionStatus::Active->value,
                    'suspended_from' => null,
                    'cycle' => $nextCycle,
                    'starts_at' => $currentEnd->isFuture() ? $row->starts_at : $baseStart,
                    'ends_at' => $nextEnds,
                    'grace_ends_at' => $nextGrace,
                ];
                if ($renewAmount > 0 && $requestKey !== '') {
                    $grantPayload = [
                        'tenant' => (int) $row->tenant_id,
                        'version' => (int) $row->plan_version_id,
                        'cycle' => $nextCycle,
                        'amount' => $renewAmount,
                        'start' => $baseStart->toIso8601String(),
                        'end' => $nextEnds->toIso8601String(),
                    ];
                    DB::table('subscription_period_grants')->insertOrIgnore([
                        'tenant_id' => $row->tenant_id,
                        'subscription_id' => $row->id,
                        'verification_hash' => hash('sha256', 'manual-renew:'.strtolower($requestKey)),
                        'payload_hash' => hash('sha256', json_encode($grantPayload, JSON_THROW_ON_ERROR)),
                        'response' => json_encode(['subscription' => $row->public_id, 'status' => SubscriptionStatus::Active->value, 'revision' => (int) $row->revision + 1], JSON_THROW_ON_ERROR),
                        'created_at' => now(),
                    ]);
                }
                DB::table('renewal_work')->where('subscription_id', $row->id)->whereNull('resolved_at')->update(['resolved_at' => now()]);
                $auditChanges += ['cycle' => $nextCycle, 'ends_at' => $nextEnds->toIso8601String(), 'grace_days' => $graceDays];
            } elseif ($payload['action'] === 'extend') {
                [$updates, $changes] = $this->extended($actor, $tenantRow, $row, $status, $payload['days']);
                $auditChanges += $changes;
            } else {
                throw new PlanConflict('This subscription transition is not available.');
            }

            DB::table('tenant_subscriptions')->where('id', $row->id)->update($updates + [
                'revision' => $row->revision + 1,
                'updated_at' => now(),
            ]);
            $updated = DB::table('tenant_subscriptions')->where('id', $row->id)->firstOrFail();
            $this->event($updated, $event, $status->value, $actor->id);
            app(RecordPlatformAudit::class)->handle(
                $actor->id,
                'subscription.'.$payload['action'],
                (string) $updated->public_id,
                (int) $updated->tenant_id,
                $auditChanges,
            );

            return ['body' => ['subscription' => $updated->public_id, 'status' => $updated->status, 'revision' => (int) $updated->revision], 'status' => 200];
        }, Subscription::class);
    }

    /**
     * More days without a payment. An ended plan or trial runs again from today for that many days.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function extended(PlatformUser $actor, object $tenant, object $row, SubscriptionStatus $status, int $days): array
    {
        Gate::forUser($actor->fresh())->authorize('manageAccess', Tenant::class);
        if ($tenant->status !== 'active' || $status === SubscriptionStatus::Suspended) {
            throw new PlanConflict('Reactivate this company and its subscription before adding days.');
        }
        if ($days < 1 || $days > 90) {
            throw ValidationException::withMessages(['days' => 'Add between 1 and 90 days.']);
        }
        $ends = CarbonImmutable::parse($row->ends_at, 'UTC');
        $graceDays = (int) $ends->diffInDays(CarbonImmutable::parse($row->grace_ends_at, 'UTC'));
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $over = $ends->lessThanOrEqualTo($now);
        $nextEnds = ($over ? $now : $ends)->addDays($days);
        $updates = ['ends_at' => $nextEnds, 'grace_ends_at' => $nextEnds->addDays($graceDays)];
        if ($status === SubscriptionStatus::Expired || $status === SubscriptionStatus::Grace) {
            $updates['status'] = self::origin($row) === 'trial.started' ? SubscriptionStatus::Trial->value : SubscriptionStatus::Active->value;
        }
        DB::table('renewal_work')->where('subscription_id', $row->id)->whereNull('resolved_at')->update(['resolved_at' => now()]);

        return [$updates, ['days' => $days, 'ends_at' => $nextEnds->toIso8601String()]];
    }

    /** Puts a company on another plan version. The caller holds the tenant and subscription locks. */
    public function placeOn(object $row, object $version, string $cycle, string $event, int $actor): object
    {
        [$updates, $event] = $this->onVersion($row, $version, $cycle, $event);
        DB::table('tenant_subscriptions')->where('id', $row->id)->update($updates + ['revision' => $row->revision + 1, 'updated_at' => now()]);
        $updated = DB::table('tenant_subscriptions')->where('id', $row->id)->firstOrFail();
        $this->event($updated, $event, $row->status, $actor);

        return $updated;
    }

    /**
     * The columns a subscription gets on another plan version, and the event that says so. Its dates stay, except
     * that a free plan starts at once when nothing paid is running any more.
     *
     * @return array{array<string, mixed>, string}
     */
    private function onVersion(object $row, object $version, string $cycle, string $event): array
    {
        $updates = ['plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'cycle' => $cycle];
        $effective = SubscriptionStatus::from($row->status)->effective($row->ends_at, $row->grace_ends_at);
        if (self::isFreeVersion($version) && in_array($effective, [SubscriptionStatus::Trial, SubscriptionStatus::Grace, SubscriptionStatus::Expired], true)) {
            DB::table('renewal_work')->where('subscription_id', $row->id)->whereNull('resolved_at')->update(['resolved_at' => now()]);

            return [$this->freePeriod($version), 'free.activated'];
        }
        if (in_array($row->status, ['active', 'grace'], true) && ProRenewal::applies($version, $cycle)) {
            $updates['grace_ends_at'] = CarbonImmutable::parse($row->ends_at, 'UTC')->addDays(ProRenewal::graceDays());
        }

        return [$updates, $event];
    }

    /** @return array<string, mixed> the columns of a free period that starts now */
    private function freePeriod(object $version): array
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $endsAt = CarbonImmutable::instance(BillingCycle::addPeriod($now, BillingCycle::MONTHLY));

        return ['plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'status' => SubscriptionStatus::Active->value, 'suspended_from' => null,
            'cycle' => BillingCycle::MONTHLY, 'starts_at' => $now, 'ends_at' => $endsAt, 'grace_ends_at' => $endsAt->addDays(self::FREE_GRACE_DAYS)];
    }

    /**
     * Puts a company on a free plan from now on. Everything it saved stays; only adding more than the plan
     * allows is stopped. The caller holds the tenant and subscription locks.
     */
    public function startFreePeriod(object $row, object $version): void
    {
        DB::table('tenant_subscriptions')->where('id', $row->id)->update($this->freePeriod($version) + ['revision' => $row->revision + 1, 'updated_at' => now()]);
        DB::table('renewal_work')->where('subscription_id', $row->id)->whereNull('resolved_at')->update(['resolved_at' => now()]);
        $this->event(DB::table('tenant_subscriptions')->where('id', $row->id)->firstOrFail(), 'free.activated', $row->status);
    }

    public function refreshTenant(int $tenantId): bool
    {
        return DB::transaction(function () use ($tenantId) {
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
            $row = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }
            if ($this->renewFreePeriod($row)) {
                return true;
            }
            $next = SubscriptionStatus::from($row->status)->effective($row->ends_at, $row->grace_ends_at);
            if ($next->value === $row->status) {
                return false;
            }
            DB::table('tenant_subscriptions')->where('id', $row->id)->update(['status' => $next->value, 'revision' => $row->revision + 1, 'updated_at' => now()]);
            $this->event(DB::table('tenant_subscriptions')->where('id', $row->id)->firstOrFail(), 'subscription.expiry', $row->status);

            return true;
        }, 3);
    }

    /**
     * A free plan has nothing to pay, so its period simply continues: move the end date
     * forward before it lapses, and restore a free workspace that already lapsed.
     * Called while the tenant and its subscription are locked.
     */
    private function renewFreePeriod(object $row): bool
    {
        if (! in_array($row->status, ['active', 'grace', 'expired'], true)) {
            return false;
        }
        $horizon = CarbonImmutable::now('UTC')->addDays(self::FREE_RENEW_AHEAD_DAYS);
        $endsAt = CarbonImmutable::parse($row->ends_at, 'UTC');
        if ($endsAt->greaterThan($horizon)) {
            return false;
        }
        $version = DB::table('plan_versions')->where('id', $row->plan_version_id)->first();
        if ($version === null || ! self::isFreeVersion($version)) {
            return false;
        }
        $cycle = BillingCycle::normalize($row->cycle);
        while ($endsAt->lessThanOrEqualTo($horizon)) {
            $endsAt = CarbonImmutable::instance(BillingCycle::addPeriod($endsAt, $cycle));
        }
        DB::table('tenant_subscriptions')->where('id', $row->id)->update([
            'status' => 'active', 'ends_at' => $endsAt, 'grace_ends_at' => $endsAt->addDays(self::FREE_GRACE_DAYS),
            'revision' => $row->revision + 1, 'updated_at' => now(),
        ]);
        $this->event(DB::table('tenant_subscriptions')->where('id', $row->id)->firstOrFail(), 'subscription.free_renewed', $row->status);

        return true;
    }

    /**
     * True while the running period came from a free plan: the first activation, a free renewal or a
     * switch back to Free. A payment applied after that ends it.
     */
    public static function runsOnFreePeriod(object $row): bool
    {
        return in_array(self::origin($row), ['free.activated', 'subscription.free_renewed'], true);
    }

    /** What the running period came from: a trial, a free period or a payment. */
    private static function origin(object $row): ?string
    {
        return DB::table('subscription_events')->where('subscription_id', $row->id)
            ->whereIn('action', ['free.activated', 'subscription.free_renewed', 'trial.started', 'period.activated', 'subscription.renew'])
            ->orderByDesc('revision')->orderByDesc('id')->value('action');
    }

    public static function isFreeVersion(object $version): bool
    {
        foreach (BillingCycle::VALUES as $cycle) {
            if (BillingCycle::amountFromVersion($version, $cycle) > 0) {
                return false;
            }
        }

        return true;
    }

    private function event(object $row, string $action, ?string $from, ?int $actor = null): void
    {
        DB::table('subscription_events')->insert(['tenant_id' => $row->tenant_id, 'subscription_id' => $row->id, 'revision' => $row->revision, 'action' => $action, 'from_status' => $from, 'to_status' => $row->status, 'actor_id' => $actor, 'created_at' => now()]);
    }
}
