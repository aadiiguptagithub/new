<?php

namespace App\Domain\Crm;

use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\SubscriptionStatus;
use App\Domain\Tenancy\TenantContext;
use App\Support\FriendlyUrl;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LeadForms
{
    public function __construct(private TenantContext $context, private LeadDirectory $leads) {}

    public function latest(): Builder
    {
        return DB::table('lead_forms as form')->join('lead_form_versions as version', function ($join) {
            $join->on('version.form_id', '=', 'form.id')->on('version.tenant_id', '=', 'form.tenant_id')->on('version.revision', '=', 'form.revision');
        })->whereNull('form.archived_at')->select(['form.public_id', 'form.id as form_id', 'form.kind', 'form.tenant_id', 'form.questionnaire_for_leads', 'form.questionnaire_for_site_visits',
            'version.revision', 'version.id as version_id', 'version.title', 'version.fields', 'version.origins', 'version.theme', 'version.pixel_id', 'version.appearance']);
    }

    public function owned(): Builder
    {
        return $this->latest()->where('form.tenant_id', $this->context->id());
    }

    public function ownedByStatus(bool $archived): Builder
    {
        $tenantId = $this->context->id();

        return DB::table('lead_forms as form')
            ->join('lead_form_versions as version', function ($join) {
                $join->on('version.form_id', '=', 'form.id')
                    ->on('version.tenant_id', '=', 'form.tenant_id')
                    ->on('version.revision', '=', 'form.revision');
            })
            ->where('form.tenant_id', $tenantId)
            ->when($archived, fn ($q) => $q->whereNotNull('form.archived_at'), fn ($q) => $q->whereNull('form.archived_at'))
            ->select([
                'form.public_id', 'form.id as form_id', 'form.kind', 'form.tenant_id', 'form.archived_at', 'form.updated_at',
                'form.questionnaire_for_leads', 'form.questionnaire_for_site_visits',
                'version.revision', 'version.id as version_id', 'version.title', 'version.fields', 'version.origins', 'version.theme', 'version.pixel_id', 'version.appearance',
            ])
            ->selectSub(
                DB::table('lead_form_responses as r')
                    ->join('lead_form_versions as rv', fn ($join) => $join->on('rv.id', '=', 'r.version_id')->on('rv.tenant_id', '=', 'r.tenant_id'))
                    ->whereColumn('rv.form_id', 'form.id')
                    ->where('r.tenant_id', $tenantId)
                    ->selectRaw('COUNT(*)'),
                'leads_count'
            );
    }

    /** @return string the kind of the form ('lead' or 'questionnaire'), so the caller can return to the right list */
    public function setArchived(string $publicId, bool $archive): string
    {
        return DB::transaction(function () use ($publicId, $archive): string {
            $this->lockTenant();
            $tenantId = $this->context->id();
            $row = FriendlyUrl::where(DB::table('lead_forms')->where('tenant_id', $tenantId), $publicId)
                ->lockForUpdate()
                ->first(['id', 'kind', 'archived_at']);
            abort_unless($row !== null, 404);

            // P-13 / H-05: Fail closed without an active subscription and enforce widget_limit when restoring
            if (! $archive && $row->archived_at !== null && $row->kind === 'lead') {
                $widgetLimit = $this->resolveWidgetLimit($tenantId);
                $activeWidgets = DB::table('lead_forms')
                    ->where('tenant_id', $tenantId)
                    ->where('kind', 'lead')
                    ->whereNull('archived_at')
                    ->count();
                if ($widgetLimit > 0 && $activeWidgets >= $widgetLimit) {
                    throw ValidationException::withMessages([
                        'title' => "Your current plan allows up to {$widgetLimit} active website widget forms. Archive another widget or upgrade in Plan & Billing before restoring.",
                    ]);
                }
            }

            if ($archive && $row->kind === 'questionnaire') {
                DB::table('lead_questionnaire_shares')
                    ->where('tenant_id', $tenantId)
                    ->whereNull('revoked_at')
                    ->where('expires_at', '>', now())
                    ->whereIn('version_id', DB::table('lead_form_versions')
                        ->where('tenant_id', $tenantId)->where('form_id', $row->id)->select('id'))
                    ->update(['revoked_at' => now()]);
            }

            DB::table('lead_forms')
                ->where('tenant_id', $tenantId)
                ->where('id', $row->id)
                ->update(['archived_at' => $archive ? now() : null, 'updated_at' => now()]);

            return (string) $row->kind;
        }, 3);
    }

    public function publish(array $definition, ?string $publicId = null, int $expected = 0): object
    {
        return DB::transaction(function () use ($definition, $publicId, $expected): object {
            $this->lockTenant();
            $forms = DB::table('lead_forms')->where('tenant_id', $this->context->id())->whereNull('archived_at');
            if ($publicId === null) {
                if (($definition['kind'] ?? '') === 'lead') {
                    $widgetLimit = $this->resolveWidgetLimit($this->context->id());
                    if ($widgetLimit > 0 && (clone $forms)->where('kind', 'lead')->count() >= $widgetLimit) {
                        throw ValidationException::withMessages([
                            'title' => "Your current plan allows up to {$widgetLimit} active website widget forms. Upgrade your plan in Plan & Billing to create more.",
                        ]);
                    }
                }
                $publicId = (string) Str::ulid();
                DB::table('lead_forms')->insert([
                    'tenant_id' => $this->context->id(), 'public_id' => $publicId, 'kind' => $definition['kind'],
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $target = FriendlyUrl::where($forms, $publicId)->lockForUpdate()->firstOrFail();
            $forLeads = $definition['kind'] === 'lead' || (bool) ($definition['questionnaire_for_leads'] ?? $target->questionnaire_for_leads);
            $forVisits = $definition['kind'] === 'questionnaire' && (bool) ($definition['questionnaire_for_site_visits'] ?? $target->questionnaire_for_site_visits);
            if (! $forLeads && ! $forVisits) {
                throw ValidationException::withMessages(['questionnaire_for_leads' => 'Mark this questionnaire for Leads, Site Visits, or both.']);
            }
            $canonicalPublicId = $target->public_id;
            if ((int) $target->revision !== $expected || $target->kind !== $definition['kind'] || $expected >= 65000) {
                throw new PlanConflict('The form changed. Reload the current version before publishing.');
            }
            $appearance = isset($definition['appearance']) ? json_encode($definition['appearance'], JSON_THROW_ON_ERROR)
                : ($expected === 0 ? null : $this->owned()->where('form.public_id', $canonicalPublicId)->firstOrFail()->appearance);
            DB::table('lead_form_versions')->insert([
                'tenant_id' => $this->context->id(), 'form_id' => $target->id, 'revision' => $expected + 1,
                'title' => $definition['title'], 'fields' => json_encode($definition['fields'], JSON_THROW_ON_ERROR),
                'origins' => json_encode($definition['origins'] ?? [], JSON_THROW_ON_ERROR), 'theme' => $definition['theme'] ?? 'orange',
                'pixel_id' => $definition['pixel_id'] ?? null,
                'appearance' => $appearance,
                // The app clock (UTC), never the database default: the server's own time zone may differ.
                'created_at' => now(),
            ]);
            DB::table('lead_forms')->where('tenant_id', $this->context->id())->where('id', $target->id)
                ->update(['revision' => $expected + 1, 'questionnaire_for_leads' => $forLeads, 'questionnaire_for_site_visits' => $forVisits, 'updated_at' => now()]);

            return $this->owned()->where('form.public_id', $canonicalPublicId)->firstOrFail();
        }, 3);
    }

    public function share(string $leadId, object $form, int $actor, ?string $callReference = null): string
    {
        return DB::transaction(function () use ($leadId, $form, $actor, $callReference): string {
            $this->lockTenant();
            $lead = $this->leads->find($leadId, lock: true);
            abort_unless((int) $form->tenant_id === $this->context->id() && $form->kind === 'questionnaire'
                && DB::table('lead_forms')->where('tenant_id', $this->context->id())->where('id', $form->form_id)
                    ->where('questionnaire_for_leads', true)->whereNull('archived_at')->exists(), 404);
            $publicId = (string) Str::ulid();
            $token = bin2hex(random_bytes(32));
            DB::table('lead_questionnaire_shares')->insert([
                'public_id' => $publicId, 'tenant_id' => $this->context->id(), 'lead_id' => $lead->id,
                'version_id' => $form->version_id, 'token_hash' => hash('sha256', $token), 'call_reference' => $callReference,
                'expires_at' => now()->addDays(7), 'created_at' => now(),
            ]);
            $this->leads->activity($lead, $actor, 'questionnaire.shared', details: ['questionnaire' => $form->title]);

            $friendlyShare = FriendlyUrl::id($publicId, $lead->name, $form->title);

            return route('public.questionnaire.show', $friendlyShare).'#'.$token;
        }, 3);
    }

    private function resolveWidgetLimit(int $tenantId): int
    {
        $sub = DB::table('tenant_subscriptions as s')
            ->join('plan_versions as pv', 'pv.id', '=', 's.plan_version_id')
            ->where('s.tenant_id', $tenantId)
            ->orderByDesc('s.id')
            ->first(['s.status', 's.starts_at', 's.ends_at', 's.grace_ends_at', 'pv.widget_limit']);
        if ($sub === null || now()->lessThan($sub->starts_at)
            || ! SubscriptionStatus::from((string) $sub->status)->effective($sub->ends_at, $sub->grace_ends_at)->allowsAccess()) {
            throw new EntitlementDenied('An active subscription is required to publish or restore website widget forms.');
        }

        return (int) ($sub->widget_limit ?? 0);
    }

    public function shares(object $lead): Builder
    {
        return DB::table('lead_questionnaire_shares')->where('tenant_id', $this->context->id())->where('lead_id', $lead->id);
    }

    /** The studio's copy of a ready-made questionnaire (see ReadyQuestionnaires), made now when it has none yet. */
    public function readyMade(string $key): ?object
    {
        $ready = ReadyQuestionnaires::forLeads()[$key] ?? null;

        return $ready === null ? null
            : $this->copyOf($ready) ?? $this->publish(['kind' => 'questionnaire', 'title' => $ready['title'], 'fields' => $ready['fields']]);
    }

    /** @return list<array{title: string, fields: list<array<string, mixed>>}> the ready-made ones for leads without a copy */
    public function unusedReadyMade(): array
    {
        return array_values(array_filter(ReadyQuestionnaires::forLeads(), fn (array $ready): bool => $this->copyOf($ready) === null));
    }

    /** @param  array{title: string, fields: list<array<string, mixed>>}  $ready */
    private function copyOf(array $ready): ?object
    {
        return $this->owned()->where('form.kind', 'questionnaire')->where('form.questionnaire_for_leads', true)
            ->where('version.title', $ready['title'])->latest('form.id')->get()
            ->first(fn (object $form): bool => ReadyQuestionnaires::matches($ready, $form->title, $this->fieldsOf($form)));
    }

    /**
     * What can be sent to the client of a lead, in two groups: ready-made ones and the studio's own. A call makes a copy
     * of a ready-made one every time, so the copies are one entry here.
     *
     * @param  Collection<int, \stdClass>  $templates  the studio's questionnaires for leads
     * @return array{ready: list<array<string, mixed>>, own: list<array<string, mixed>>}
     */
    public function choices(Collection $templates): array
    {
        $sent = DB::table('lead_questionnaire_shares as share')
            ->join('lead_form_versions as version', fn ($join) => $join->on('version.id', '=', 'share.version_id')->on('version.tenant_id', '=', 'share.tenant_id'))
            ->where('share.tenant_id', $this->context->id())->whereIn('version.form_id', $templates->pluck('form_id'))
            ->groupBy('version.form_id')->pluck(DB::raw('COUNT(*)'), 'version.form_id');
        $ready = array_map(static fn (string $key, array $one): array => $one + ['value' => $key, 'sent' => 0],
            array_keys(ReadyQuestionnaires::forLeads()), ReadyQuestionnaires::forLeads());
        $own = [];
        foreach ($templates as $form) {
            $fields = $this->fieldsOf($form);
            $times = (int) ($sent[$form->form_id] ?? 0);
            foreach ($ready as $index => $one) {
                if (ReadyQuestionnaires::matches($one, $form->title, $fields)) {
                    $ready[$index]['value'] = $form->public_id;
                    $ready[$index]['sent'] += $times;

                    continue 2;
                }
            }
            $own[] = ['value' => $form->public_id, 'title' => $form->title, 'fields' => $fields, 'sent' => $times];
        }

        return ['ready' => $ready, 'own' => $own];
    }

    /**
     * The questionnaires sent to the client of a lead, newest first, each with its state and who sent it.
     *
     * @return Collection<int, \stdClass>
     */
    public function sent(object $lead, int $limit = 20): Collection
    {
        $sent = DB::table('lead_questionnaire_shares as share')
            ->join('lead_form_versions as version', fn ($join) => $join->on('version.id', '=', 'share.version_id')->on('version.tenant_id', '=', 'share.tenant_id'))
            ->join('lead_forms as form', fn ($join) => $join->on('form.id', '=', 'version.form_id')->on('form.tenant_id', '=', 'version.tenant_id'))
            ->leftJoin('lead_form_responses as response', fn ($join) => $join->on('response.share_id', '=', 'share.id')->on('response.tenant_id', '=', 'share.tenant_id'))
            ->where('share.tenant_id', $this->context->id())->where('share.lead_id', $lead->id)
            ->latest('share.id')->limit($limit)
            ->get(['share.public_id', 'share.created_at', 'share.expires_at', 'share.revoked_at', 'share.call_reference', 'version.title',
                'form.public_id as form_id', 'form.archived_at', 'form.questionnaire_for_leads', 'response.created_at as answered_at']);
        // Who sent it stands in the activity of the lead, written in the same moment as the link.
        $senders = $sent->isEmpty() ? collect() : DB::table('lead_activity as activity')->join('users as user', 'user.id', '=', 'activity.user_id')
            ->where('activity.tenant_id', $this->context->id())->where('activity.lead_id', $lead->id)->where('activity.kind', 'questionnaire.shared')
            ->latest('activity.id')->limit($limit * 2)->get(['user.name', 'activity.created_at', 'activity.details']);

        return $sent->each(function (object $share) use ($senders): void {
            $share->state = match (true) {
                $share->answered_at !== null => 'answered',
                $share->revoked_at !== null => 'revoked',
                now()->greaterThanOrEqualTo($share->expires_at) => 'expired',
                default => 'waiting',
            };
            $share->sender = $senders->first(fn (object $entry): bool => abs(strtotime($entry->created_at) - strtotime($share->created_at)) <= 2
                && (json_decode($entry->details ?? '{}', true)['questionnaire'] ?? null) === $share->title)?->name;
        });
    }

    /** @return list<array<string, mixed>> */
    private function fieldsOf(object $form): array
    {
        return json_decode((string) $form->fields, true, flags: JSON_THROW_ON_ERROR);
    }

    public function revoke(string $leadId, string $shareId, int $actor): void
    {
        DB::transaction(function () use ($leadId, $shareId, $actor): void {
            $lead = $this->leads->find($leadId, lock: true);
            $share = FriendlyUrl::where($this->shares($lead), $shareId);
            if ((clone $share)->lockForUpdate()->firstOrFail()->revoked_at === null) {
                $share->update(['revoked_at' => now()]);
                $this->leads->activity($lead, $actor, 'questionnaire.revoked');
            }
        }, 3);
    }

    private function lockTenant(): void
    {
        DB::table('tenants')->where('id', $this->context->id())->where('status', 'active')->lockForUpdate()->firstOrFail();
    }

    /**
     * @return list<array{title: string, fields: list<array{key: string, label: string, type: string, required: bool, options: list<string>}>}>
     */
    public static function defaultSiteVisitTemplates(): array
    {
        $field = static fn (int $index, string $label, string $type = 'text', array $options = []): array => [
            'key' => 'field_'.$index,
            'label' => $label,
            'type' => $type,
            'required' => false,
            'options' => $options,
        ];

        return [
            [
                'title' => 'Full Home / Room BOQ & Measurements',
                'fields' => [
                    $field(1, 'Room / Space Name', 'select', ['Living / Dining', 'Master Bedroom', 'Bedroom 2', 'Bedroom 3', 'Modular Kitchen', 'Bathroom', 'Foyer / Balcony', 'Whole Property']),
                    $field(2, 'Carpet / Floor Area (sq ft)', 'number'),
                    $field(3, 'Dimensions (L x W x H in ft)', 'text'),
                    $field(4, 'Work Scope', 'select', ['Full Turnkey', 'Carpentry & Wardrobes', 'Modular Kitchen', 'False Ceiling & Lighting', 'Painting & Wall Finishes', 'Flooring & Civil']),
                    $field(5, 'Material / Finish Grade', 'select', ['Economy', 'Standard', 'Premium', 'Luxury']),
                    $field(6, 'Estimated Budget (INR)', 'number'),
                    $field(7, 'Target Handover Date', 'date'),
                    $field(8, 'Site Measurements & BOQ Notes', 'textarea'),
                ],
            ],
            [
                'title' => 'Modular Kitchen & Carpentry BOQ',
                'fields' => [
                    $field(1, 'Kitchen / Wardrobe Layout', 'select', ['L-Shaped Kitchen', 'U-Shaped Kitchen', 'Parallel Kitchen', 'Island Kitchen', 'Hinged Wardrobe', 'Sliding Wardrobe', 'Walk-in Closet']),
                    $field(2, 'Total Area / Running ft', 'number'),
                    $field(3, 'Carcass / Core Material', 'select', ['BWP Marine Plywood', 'BWR Plywood', 'HDHMR Board']),
                    $field(4, 'Shutter Finish', 'select', ['Matte Laminate', 'Gloss Acrylic', 'PU Paint', 'Veneer', 'Aluminium Profile + Glass']),
                    $field(5, 'Countertop & Hardware', 'select', ['Quartz + Hettich/Hafele', 'Granite + Hettich/Hafele', 'Quartz + Blum', 'Standard Soft-Close']),
                    $field(6, 'Appliances / Accessories', 'text'),
                    $field(7, 'Estimated Price (INR)', 'number'),
                    $field(8, 'Plumbing, Chimney & Carpentry Notes', 'textarea'),
                ],
            ],
            [
                'title' => 'False Ceiling, Electrical, Civil & Paint BOQ',
                'fields' => [
                    $field(1, 'Rooms / Areas Covered', 'text'),
                    $field(2, 'Total Area (sq ft)', 'number'),
                    $field(3, 'False Ceiling Type', 'select', ['Gypsum Plain', 'Cove / Profile LED', 'Wooden Rafters', 'POP Cornice', 'None']),
                    $field(4, 'Lighting & Electrical Scope', 'select', ['Warm White + Point Shifting', 'Neutral White + Rewiring', 'Smart / Profile LED + Full Rewiring', 'Retain Existing']),
                    $field(5, 'Flooring & Wall Finish', 'select', ['Retain Flooring + Premium Paint', 'Vitrified Tiles + Premium Paint', 'Wooden/SPC + Luxury Paint', 'Marble + Texture/Wallpaper']),
                    $field(6, 'Civil / Waterproofing Work', 'select', ['None', 'Partition Wall', 'Bathroom Waterproofing & Tiling', 'Full Civil Modification']),
                    $field(7, 'Estimated Price (INR)', 'number'),
                    $field(8, 'Site Condition, AC Points & Special Notes', 'textarea'),
                ],
            ],
        ];
    }

    public static function ensureDefaultSiteVisitTemplates(int $tenantId): int
    {
        $existingTitles = DB::table('lead_forms as f')
            ->join('lead_form_versions as v', fn ($join) => $join->on('v.form_id', '=', 'f.id')->on('v.tenant_id', '=', 'f.tenant_id')->on('v.revision', '=', 'f.revision'))
            ->where('f.tenant_id', $tenantId)
            ->where('f.kind', 'questionnaire')
            ->whereNull('f.archived_at')
            ->pluck('v.title')
            ->map(fn ($t) => mb_strtolower(trim((string) $t)))
            ->all();

        $created = 0;
        foreach (self::defaultSiteVisitTemplates() as $template) {
            if (in_array(mb_strtolower($template['title']), $existingTitles, true)) {
                continue;
            }
            $formId = DB::table('lead_forms')->insertGetId([
                'tenant_id' => $tenantId,
                'public_id' => (string) Str::ulid(),
                'kind' => 'questionnaire',
                'revision' => 1,
                'questionnaire_for_leads' => false,
                'questionnaire_for_site_visits' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('lead_form_versions')->insert([
                'tenant_id' => $tenantId,
                'form_id' => $formId,
                'revision' => 1,
                'created_at' => now(),
                'title' => $template['title'],
                'fields' => json_encode($template['fields'], JSON_THROW_ON_ERROR),
                'origins' => json_encode([], JSON_THROW_ON_ERROR),
                'theme' => 'orange',
                'pixel_id' => null,
                'appearance' => null,
            ]);
            $created++;
        }

        return $created;
    }
}
