<?php

namespace App\Domain\Entitlements\Actions;

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\PlanExtras;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Entitlements\PlanStatus;
use App\Domain\Entitlements\StorageAllowance;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManagePlanCatalogue
{
    public function __construct(private RunPlanMutation $idempotency, private RecordPlatformAudit $audit) {}

    /** @return array{body: array, status: int} */
    public function create(PlatformUser $actor, array $data): array
    {
        $payload = ['code' => $data['code'], 'name' => $data['name'], 'description' => $data['description'] ?? null] + $this->terms($data);

        try {
            return $this->idempotency->handle($actor, $data['request_key'], 'plan.create', $payload, function () use ($actor, $payload) {
                $plan = new Plan;
                $plan->forceFill(['code' => $payload['code'], 'name' => $payload['name'], 'description' => $payload['description'], 'created_by' => $actor->id])->save();
                $version = $this->append($plan, $actor, $payload);
                $this->event($plan, $actor, 'created', $version->id);

                return $this->result($plan, $version, 201);
            });
        } catch (PlanConflict $conflict) {
            // A plan code another plan already has is a mistake in the form: the drawer comes back with the
            // reason next to the field and with everything that was typed.
            $cause = $conflict->getPrevious();
            if ($cause instanceof UniqueConstraintViolationException && str_contains($cause->getMessage(), 'plans_code_unique')) {
                throw ValidationException::withMessages(['code' => 'Another plan already uses this code. Choose a different one.']);
            }
            throw $conflict;
        }
    }

    public function update(PlatformUser $actor, Plan $plan, array $data): array
    {
        $hasPricing = array_key_exists('monthly_price', $data) && array_key_exists('annual_price', $data);
        $publishNow = (bool) ($data['publish_now'] ?? false);
        $payload = ['plan' => $plan->public_id, 'revision' => (int) $data['revision'], 'name' => $data['name'], 'description' => $data['description'] ?? null, 'publish_now' => $publishNow];
        if ($hasPricing) {
            $payload += $this->terms($data);
        } else {
            foreach (['seat_limit', 'project_limit', 'boq_limit', 'quotation_limit', 'widget_limit', 'lead_limit', 'whatsapp_qr_limit', 'whatsapp_api_limit', 'storage_limit_bytes', 'meta_integration', 'google_integration', 'unlimited_leads', 'boq_pdf_only', 'conversion_api', 'personal_whatsapp', 'whatsapp_business_api', 'automation_level', 'site_visit', 'mobile_app', 'web_access', 'custom_seats', 'custom_storage', 'quarterly_amount_minor', 'half_yearly_amount_minor'] as $field) {
                if (array_key_exists($field, $data)) {
                    $payload[$field] = in_array($field, ['meta_integration', 'google_integration', 'unlimited_leads', 'boq_pdf_only', 'conversion_api', 'personal_whatsapp', 'whatsapp_business_api', 'site_visit', 'mobile_app', 'web_access', 'custom_seats', 'custom_storage'], true)
                        ? (bool) $data[$field]
                        : ($field === 'automation_level' ? (string) $data[$field] : (int) $data[$field]);
                }
            }
            if (array_key_exists('storage_limit_gb', $data)) {
                $payload['storage_limit_bytes'] = StorageAllowance::bytes($data['storage_limit_gb']);
            }
            if (array_key_exists('ai_limit', $data)) {
                $payload['ai_limit'] = self::aiLimit($data['ai_limit']);
            }
        }

        return $this->idempotency->handle($actor, $data['request_key'], 'plan.update', $payload, function () use ($actor, $plan, $payload, $hasPricing, $publishNow) {
            $locked = $this->editable($plan, $payload['revision']);
            $prices = $locked->versions()->whereKey($locked->latest_version_id)->firstOrFail();
            $locked->forceFill(['name' => $payload['name'], 'description' => $payload['description']])->save();
            $versionInput = $hasPricing
                ? $payload
                : array_merge(
                    ['currency' => $prices->currency, 'monthly_amount_minor' => $prices->monthly_amount_minor, 'annual_amount_minor' => $prices->annual_amount_minor],
                    array_intersect_key($payload, array_flip(['seat_limit', 'project_limit', 'boq_limit', 'quotation_limit', 'widget_limit', 'lead_limit', 'ai_limit', 'whatsapp_qr_limit', 'whatsapp_api_limit', 'storage_limit_bytes', 'meta_integration', 'google_integration', 'unlimited_leads', 'boq_pdf_only', 'conversion_api', 'personal_whatsapp', 'whatsapp_business_api', 'automation_level', 'site_visit', 'mobile_app', 'web_access', 'custom_seats', 'custom_storage', 'quarterly_amount_minor', 'half_yearly_amount_minor'])),
                );
            $version = $this->append($locked, $actor, $versionInput);
            $this->event($locked, $actor, $hasPricing ? 'version.created' : 'metadata.updated', $version->id);

            if ($publishNow) {
                if ($version->seat_limit < 1) {
                    throw new PlanConflict('Configure at least one team seat before publishing this plan.');
                }
                $locked->forceFill(['status' => PlanStatus::Published, 'published_version_id' => $version->id, 'revision' => $locked->revision + 1])->save();
                $this->event($locked, $actor, 'published', $version->id);
            }

            return $this->result($locked, $version);
        });
    }

    public function version(PlatformUser $actor, Plan $plan, array $data): array
    {
        $payload = ['plan' => $plan->public_id, 'revision' => (int) $data['revision']] + $this->terms($data);

        return $this->idempotency->handle($actor, $data['request_key'], 'plan.version', $payload, function () use ($actor, $plan, $payload) {
            $locked = $this->editable($plan, $payload['revision']);
            $version = $this->append($locked, $actor, $payload);
            $this->event($locked, $actor, 'version.created', $version->id);

            return $this->result($locked, $version, 201);
        });
    }

    public function publish(PlatformUser $actor, Plan $plan, array $data): array
    {
        $payload = ['plan' => $plan->public_id, 'revision' => (int) $data['revision'], 'version' => $data['version']];

        return $this->idempotency->handle($actor, $data['request_key'], 'plan.publish', $payload, function () use ($actor, $plan, $payload) {
            $locked = $this->editable($plan, $payload['revision']);
            $version = $locked->versions()->where('public_id', $payload['version'])->first();
            if ($version === null || $version->id !== $locked->latest_version_id) {
                throw new PlanConflict('Only the latest draft belonging to this plan can be published. Refresh and try again.');
            }
            if ($version->seat_limit < 1) {
                throw new PlanConflict('Configure at least one team seat before publishing this plan.');
            }
            $locked->forceFill(['status' => PlanStatus::Published, 'published_version_id' => $version->id, 'revision' => $locked->revision + 1])->save();
            $this->event($locked, $actor, 'published', $version->id);

            return $this->result($locked, $version);
        });
    }

    public function archive(PlatformUser $actor, Plan $plan, array $data): array
    {
        $payload = ['plan' => $plan->public_id, 'revision' => (int) $data['revision']];

        return $this->idempotency->handle($actor, $data['request_key'], 'plan.archive', $payload, function () use ($actor, $plan, $payload) {
            $locked = $this->editable($plan, $payload['revision']);
            $locked->forceFill(['status' => PlanStatus::Archived, 'revision' => $locked->revision + 1])->save();
            $this->event($locked, $actor, 'archived');

            return $this->result($locked);
        });
    }

    /** An archived plan comes back as a draft with all its versions. It is sold again once it is published. */
    public function reopen(PlatformUser $actor, Plan $plan, array $data): array
    {
        $payload = ['plan' => $plan->public_id, 'revision' => (int) $data['revision']];

        return $this->idempotency->handle($actor, $data['request_key'], 'plan.reopen', $payload, function () use ($actor, $plan, $payload) {
            $locked = Plan::query()->lockForUpdate()->findOrFail($plan->id);
            if ($locked->revision !== $payload['revision'] || $locked->status !== PlanStatus::Archived) {
                throw new PlanConflict('This plan changed or is not archived any more. Refresh and try again.');
            }
            $locked->forceFill(['status' => PlanStatus::Draft, 'revision' => $locked->revision + 1])->save();
            $this->event($locked, $actor, 'reopened');

            return $this->result($locked);
        });
    }

    /** A hidden plan is not on the website, at sign-up or on Plan & Billing. The SaaS Admin can still give it to a company. */
    public function visibility(PlatformUser $actor, Plan $plan, array $data): array
    {
        $payload = ['plan' => $plan->public_id, 'revision' => (int) $data['revision'], 'hidden' => (bool) $data['hidden']];

        return $this->idempotency->handle($actor, $data['request_key'], 'plan.visibility', $payload, function () use ($actor, $plan, $payload) {
            $locked = $this->editable($plan, $payload['revision']);
            PlanExtras::hide($locked->id, $payload['hidden']);
            $locked->forceFill(['revision' => $locked->revision + 1])->save();
            $this->event($locked, $actor, $payload['hidden'] ? 'hidden' : 'shown');

            return $this->result($locked);
        });
    }

    /** @return array{body: array, status: int} */
    public function delete(PlatformUser $actor, Plan $plan, array $data): array
    {
        $payload = ['plan' => $plan->public_id, 'revision' => (int) $data['revision']];

        return $this->idempotency->handle($actor, $data['request_key'], 'plan.delete', $payload, function () use ($actor, $plan, $payload) {
            $locked = Plan::query()->lockForUpdate()->findOrFail($plan->id);
            if ($locked->revision !== $payload['revision']) {
                throw new PlanConflict('This plan changed. Refresh before deleting.');
            }

            if ($this->hasLinkedRecords($locked->id)) {
                throw new PlanConflict('This plan is linked to company subscriptions or billing records and cannot be deleted. Archive it instead to preserve billing history.');
            }

            $publicId = $locked->public_id;
            $code = $locked->code;
            $name = $locked->name;

            DB::table('plans')->where('id', $locked->id)->update([
                'status' => PlanStatus::Draft->value,
                'latest_version_id' => null,
                'published_version_id' => null,
            ]);
            DB::table('plan_events')->where('plan_id', $locked->id)->delete();
            DB::table('plan_versions')->where('plan_id', $locked->id)->delete();
            DB::table('plans')->where('id', $locked->id)->delete();

            // The subject of a log entry holds 26 characters, a plan code may be longer.
            $this->audit->handle($actor->id, 'plan.deleted', strlen($code) <= 26 ? $code : $publicId, changes: ['plan' => $publicId, 'code' => $code, 'name' => $name]);

            return ['body' => ['deleted' => true, 'plan' => $publicId], 'status' => 200];
        });
    }

    /**
     * @param  list<int>  $planIds
     * @return array<int, true>
     */
    public function linkedPlanIds(array $planIds): array
    {
        $planIds = array_values(array_unique(array_map('intval', $planIds)));
        if ($planIds === []) {
            return [];
        }

        $linked = [];
        foreach (DB::table('tenant_subscriptions')->whereIn('plan_id', $planIds)->distinct()->pluck('plan_id') as $id) {
            $linked[(int) $id] = true;
        }

        $remaining = array_values(array_filter($planIds, static fn (int $id): bool => ! isset($linked[$id])));
        if ($remaining === []) {
            return $linked;
        }

        $versionLinked = DB::table('plan_versions as pv')
            ->whereIn('pv.plan_id', $remaining)
            ->where(function ($q): void {
                $q->whereExists(fn ($sub) => $sub->selectRaw('1')->from('billing_orders as bo')->whereColumn('bo.plan_version_id', 'pv.id'))
                    ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('billing_orders as bou')->whereColumn('bou.upgrade_from_version_id', 'pv.id'))
                    ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('manual_subscription_payments as mp')->whereColumn('mp.plan_version_id', 'pv.id'))
                    ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('billing_mandates as bm')->whereColumn('bm.plan_version_id', 'pv.id'))
                    ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('saas_invoices as si')->whereColumn('si.plan_version_id', 'pv.id'));
            })
            ->distinct()
            ->pluck('pv.plan_id');

        foreach ($versionLinked as $id) {
            $linked[(int) $id] = true;
        }

        return $linked;
    }

    public function hasLinkedRecords(int $planId): bool
    {
        return isset($this->linkedPlanIds([$planId])[$planId]);
    }

    /** The prices and limits of a plan form, as they are saved in a version. */
    public function terms(array $data): array
    {
        $payload = [
            'currency' => (string) ($data['currency'] ?? 'INR'),
            'monthly_amount_minor' => PlanPrice::minor($data['monthly_price']),
            'annual_amount_minor' => PlanPrice::minor($data['annual_price']),
        ];
        // Only a price the admin typed is recorded here; append() decides what an empty one means.
        foreach (['quarterly_price' => 'quarterly_amount_minor', 'half_yearly_price' => 'half_yearly_amount_minor'] as $input => $column) {
            if (isset($data[$input]) && $data[$input] !== '') {
                $payload[$column] = PlanPrice::minor($data[$input]);
            }
        }
        foreach (['seat_limit', 'project_limit', 'boq_limit', 'quotation_limit', 'widget_limit', 'lead_limit', 'whatsapp_qr_limit', 'whatsapp_api_limit', 'storage_limit_bytes', 'meta_integration', 'google_integration', 'unlimited_leads', 'boq_pdf_only', 'conversion_api', 'personal_whatsapp', 'whatsapp_business_api', 'automation_level', 'site_visit', 'mobile_app', 'web_access', 'custom_seats', 'custom_storage'] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = in_array($field, ['meta_integration', 'google_integration', 'unlimited_leads', 'boq_pdf_only', 'conversion_api', 'personal_whatsapp', 'whatsapp_business_api', 'site_visit', 'mobile_app', 'web_access', 'custom_seats', 'custom_storage'], true)
                    ? (bool) $data[$field]
                    : ($field === 'automation_level' ? (string) $data[$field] : (int) $data[$field]);
            }
        }
        if (array_key_exists('storage_limit_gb', $data)) {
            $payload['storage_limit_bytes'] = StorageAllowance::bytes($data['storage_limit_gb']);
        }
        if (array_key_exists('ai_limit', $data)) {
            $payload['ai_limit'] = self::aiLimit($data['ai_limit']);
        }

        return $payload;
    }

    /** An empty field sets no number. */
    private static function aiLimit(mixed $given): ?int
    {
        return $given === null || $given === '' ? null : (int) $given;
    }

    private function editable(Plan $plan, int $revision): Plan
    {
        $locked = Plan::query()->lockForUpdate()->findOrFail($plan->id);
        if ($locked->revision !== $revision || $locked->status === PlanStatus::Archived) {
            throw new PlanConflict('This plan changed or was archived. Refresh before making another change.');
        }

        return $locked;
    }

    /** The next version of a plan. What is not given stays as it was. The caller holds the plan's lock. */
    public function append(Plan $plan, PlatformUser $actor, array $prices): PlanVersion
    {
        $previous = $plan->latest_version_id ? $plan->versions()->whereKey($plan->latest_version_id)->firstOrFail() : null;
        $limits = [];
        $boolFields = ['meta_integration', 'google_integration', 'unlimited_leads', 'boq_pdf_only', 'conversion_api', 'personal_whatsapp', 'whatsapp_business_api', 'site_visit', 'mobile_app', 'web_access', 'custom_seats', 'custom_storage'];
        foreach (['seat_limit', 'project_limit', 'boq_limit', 'quotation_limit', 'widget_limit', 'whatsapp_qr_limit', 'whatsapp_api_limit', 'storage_limit_bytes', 'meta_integration', 'google_integration', 'unlimited_leads', 'boq_pdf_only', 'conversion_api', 'personal_whatsapp', 'whatsapp_business_api', 'automation_level', 'site_visit', 'mobile_app', 'web_access', 'custom_seats', 'custom_storage', 'quarterly_amount_minor', 'half_yearly_amount_minor'] as $field) {
            $default = match (true) {
                $field === 'automation_level' => 'none',
                in_array($field, ['unlimited_leads', 'web_access'], true) => true,
                in_array($field, $boolFields, true) => false,
                default => 0,
            };
            $limits[$field] = $prices[$field] ?? $previous->{$field} ?? $default;
        }
        // A quarterly or half-yearly price that was not given stays as it was while the monthly price is
        // unchanged; when the monthly price moves, it follows it (3 or 6 months) instead of going stale.
        // The edit form sends back the old term price it was showing, so a price that was simply following
        // the monthly one (3 or 6 months) and came back untouched keeps following the new monthly price.
        foreach (['quarterly_amount_minor' => 3, 'half_yearly_amount_minor' => 6] as $field => $months) {
            $monthly = (int) $prices['monthly_amount_minor'];
            $moved = $previous === null || (int) $previous->monthly_amount_minor !== $monthly;
            if (! isset($prices[$field])) {
                $limits[$field] = $moved ? $monthly * $months : (int) $previous->{$field};

                continue;
            }
            if ($previous === null || ! $moved) {
                continue;
            }
            $was = (int) $previous->{$field};
            $followed = (int) $previous->monthly_amount_minor * $months;
            if (in_array($was, [0, $followed], true) && (int) $prices[$field] === $followed) {
                $limits[$field] = $monthly * $months;
            }
        }
        $version = new PlanVersion;
        $version->forceFill([
            'plan_id' => $plan->id, 'version' => (int) $plan->versions()->max('version') + 1,
            'name' => $plan->name, 'description' => $plan->description, 'currency' => $prices['currency'],
            'monthly_amount_minor' => $prices['monthly_amount_minor'], 'annual_amount_minor' => $prices['annual_amount_minor'], 'created_by' => $actor->id,
        ] + $limits)->save();
        $plan->forceFill(['latest_version_id' => $version->id, 'revision' => $plan->revision + 1])->save();
        PlanExtras::setLeadsPerMonth($version->id, (int) ($prices['lead_limit'] ?? ($previous === null ? 0 : PlanExtras::savedLeads($previous->id))));
        PlanExtras::setAiPerDay($version->id, array_key_exists('ai_limit', $prices) ? self::aiLimit($prices['ai_limit']) : ($previous === null ? null : PlanExtras::aiPerDay($previous->id)));

        return $version;
    }

    private function event(Plan $plan, PlatformUser $actor, string $action, ?int $version = null): void
    {
        DB::table('plan_events')->insert(['plan_id' => $plan->id, 'actor_id' => $actor->id, 'action' => $action, 'version_id' => $version, 'created_at' => now()]);
    }

    private function result(Plan $plan, ?PlanVersion $version = null, int $status = 200): array
    {
        return ['body' => ['plan' => $plan->public_id, 'version' => $version?->public_id, 'revision' => $plan->revision], 'status' => $status];
    }
}
