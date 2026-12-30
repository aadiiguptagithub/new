<?php

namespace App\Domain\Boq;

use App\Domain\Ai\AiRateMark;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\DisplayTime;
use App\Support\FriendlyUrl;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BoqQuotations
{
    /** Shown when a draft is older than the working BOQ: a draft has to match the BOQ it is sent from. */
    public const STALE_SOURCE = 'The BOQ was edited after this quotation was prepared, so the two no longer match. Open the BOQ and prepare the quotation again.';

    /** Shown when someone who cannot approve tries to send a draft that is not approved. */
    public const NEEDS_APPROVAL = 'This quotation is not approved yet. Send it for review; it can go to the client once the BOQ Lead approves it.';

    public const ZERO_TOTAL = 'This quotation totals ₹0. Add the rates in the BOQ and prepare the quotation again.';

    public const PROJECT_CREATED = 'A project was already created from this lead\'s quotation, so a new quotation cannot be prepared for it.';

    public const PAST_VALIDITY = 'The "valid until" date of this BOQ has passed. Set a new date in the BOQ\'s quotation settings, then prepare the quotation again.';

    public const UNVERIFIED = 'The quotation snapshot could not be verified.';

    public const ARCHIVED_LEAD = 'This lead is archived. Restore it before working on its quotation.';

    /** How a quotation that went to the client reads for whoever handles the lead: label and badge tone. */
    public const CLIENT_STATUS = [
        'send_queued' => ['Being sent', 'neutral'],
        'sent' => ['Waiting for the client', 'warning'],
        'accepted' => ['Final', 'success'],
        'rejected' => ['Rejected', 'danger'],
        'superseded' => ['Replaced by a newer version', 'neutral'],
    ];

    public const REVIEW_LABELS = ['pending' => 'Waiting for approval', 'approved' => 'Approved', 'returned' => 'Sent back for changes'];

    public function __construct(private TenantContext $context, private BoqLeadScope $leadScope) {}

    /** Quotations the signed-in member may open; a member limited to their own leads sees only those leads' quotations. */
    public function query(): Builder
    {
        return $this->leadScope->limit(DB::table('boq_quotations')->where('tenant_id', $this->context->id()), 'boq_quotations.lead_id');
    }

    /**
     * The quotations of a lead that went to the client, newest first: what whoever handles the lead may read.
     *
     * @return Collection<int, \stdClass>
     */
    public function sentToClient(int $leadId): Collection
    {
        return $this->all()->where('lead_id', $leadId)->whereNotNull('sent_at')->orderByDesc('id')->limit(20)
            ->get(['public_id', 'number', 'edition', 'status', 'is_final', 'sent_at', 'finalized_at', 'grand_total_minor', 'rejection_reason']);
    }

    /** Every quotation of the studio, whoever is signed in. */
    private function all(): Builder
    {
        return DB::table('boq_quotations')->where('tenant_id', $this->context->id());
    }

    public function find(string $public): object
    {
        return FriendlyUrl::where($this->query(), $public)->firstOrFail();
    }

    public function events(int $quote): Builder
    {
        return DB::table('boq_quotation_events')->where('tenant_id', $this->context->id())->where('quotation_id', $quote);
    }

    /**
     * The saved quotation as an array, refused when it no longer matches the hash taken when it was made.
     *
     * @return array<string, mixed>
     */
    public function verifiedSnapshot(object $quote): array
    {
        $snapshot = json_decode($quote->snapshot, true, flags: JSON_THROW_ON_ERROR);
        if (! hash_equals($quote->snapshot_hash, $this->fingerprint($snapshot))) {
            throw new PlanConflict(self::UNVERIFIED);
        }

        return $snapshot;
    }

    public function present(object $quote): array
    {
        $snapshot = $this->verifiedSnapshot($quote);
        $scope = DB::table('boq_templates')->where('tenant_id', $this->context->id())->where('id', $quote->template_id)->firstOrFail(['public_id', 'url_reference', 'revision', 'status']);

        return ['quotation' => $quote->public_id, 'number' => $quote->number, 'edition' => (int) $quote->edition,
            'revision' => (int) $quote->revision, 'status' => $quote->status, 'is_final' => (bool) $quote->is_final,
            'current_source' => $scope->status === 'active' && (int) $scope->revision === (int) $quote->source_revision,
            'expired' => self::isExpired($snapshot),
            'scope' => $scope->public_id, 'scope_reference' => $scope->url_reference, 'snapshot' => $snapshot, 'snapshot_hash' => $quote->snapshot_hash,
            'sent_at' => $quote->sent_at, 'finalized_at' => $quote->finalized_at, 'rejection_reason' => $quote->rejection_reason,
            'review' => ['state' => $quote->review_state ?? null, 'remark' => $quote->review_remark ?? null,
                'requested_at' => $quote->review_requested_at ?? null, 'reviewed_at' => $quote->reviewed_at ?? null]];
    }

    private static function isExpired(array $snapshot): bool
    {
        $validUntil = $snapshot['quote_valid_until'] ?? null;

        return is_string($validUntil) && $validUntil !== '' && $validUntil < DisplayTime::now()->toDateString();
    }

    /**
     * Prepare a quotation from a saved BOQ version the way the builder does: reuse the live quotation
     * already made from that version, otherwise continue the BOQ's existing chain of editions.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function prepare(User $actor, string $publicVersion, array $data): array
    {
        $version = DB::table('boq_workspace_versions')->where('tenant_id', $this->context->id())->where('public_id', $publicVersion)->firstOrFail();
        $existing = $this->query()->where('template_id', $version->template_id)->where('source_revision', $version->scope_revision)
            ->whereIn('status', ['draft', 'send_queued', 'sent', 'accepted'])->latest('id')->first(['id', 'public_id', 'number', 'revision', 'status']);
        if ($existing !== null) {
            $revision = $existing->status === 'draft' ? $this->addressToLead($actor, (int) $existing->id) : (int) $existing->revision;

            return ['quotation' => $existing->public_id, 'number' => $existing->number, 'revision' => $revision, 'status' => $existing->status];
        }
        $previous = $this->query()->where('template_id', $version->template_id)->where('status', '<>', 'send_queued')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('boq_quotations as child')->whereColumn('child.previous_id', 'boq_quotations.id'))
            ->orderByDesc('edition')->orderByDesc('id')->first(['public_id', 'revision']);

        return $this->create($actor, $publicVersion, $previous === null ? $data : array_replace($data, ['revision' => (int) $previous->revision]), $previous?->public_id);
    }

    /**
     * Puts first the quotation that speaks for its lead: the final one, else the one still in play (a draft or
     * one with the client), else the newest. A refused V2 never hides the V1 the client took after all.
     */
    public static function currentFirst(Builder $quotations, string $alias): Builder
    {
        return $quotations->orderByDesc($alias.'.is_final')
            ->orderByRaw("{$alias}.status IN ('draft', 'send_queued', 'sent', 'accepted') DESC")
            ->orderByDesc($alias.'.id');
    }

    /**
     * The version number of the quotation that follows $previous in its chain. A number is used up only by a
     * quotation that reached the client: a draft replaced before it went out hands its number to the next one,
     * so the first quotation a client receives is always V1.
     */
    public static function nextEdition(?object $previous): int
    {
        if ($previous === null) {
            return 1;
        }

        return (int) $previous->edition + ($previous->sent_at === null ? 0 : 1);
    }

    public function create(User $actor, string $publicVersion, array $data, ?string $parent = null): array
    {
        return DB::transaction(function () use ($actor, $publicVersion, $data, $parent): array {
            $tenant = $this->lock($actor);
            $claim = $this->claim('create', [$publicVersion, $parent], $data);
            if ($claim['response'] !== null) {
                return $claim['response'];
            }
            $version = DB::table('boq_workspace_versions')->where('tenant_id', $this->context->id())->where('public_id', $publicVersion)->firstOrFail();
            $scope = DB::table('boq_templates')->where('tenant_id', $this->context->id())->where('id', $version->template_id)->where('kind', 'scope')->firstOrFail();
            abort_unless($this->leadScope->allowsLead($scope->lead_id === null ? null : (int) $scope->lead_id), 404);
            // The plan counts quotations, not their versions: V2 of a BOQ that already has one is always allowed.
            $quoteLimit = app(BoqAccess::class)->planLimits((int) $tenant->id)['quotation_limit'];
            if ($quoteLimit > 0 && BoqAccess::quotationsUsed((int) $tenant->id) >= $quoteLimit
                && ! DB::table('boq_quotations')->where('tenant_id', $tenant->id)->where('template_id', $scope->id)->exists()) {
                throw ValidationException::withMessages([
                    'version' => "Your current plan allows up to {$quoteLimit} quotations. Upgrade your plan in Billing to create more.",
                ]);
            }
            if ($scope->status !== 'active' || (int) $scope->revision !== (int) $version->scope_revision) {
                throw new PlanConflict('This saved version is older than the working BOQ. Open the BOQ, save a new version, then prepare the quotation from that version.');
            }
            $previous = $parent === null ? null : $this->find($parent);
            if ($previous !== null && ($previous->template_id !== $scope->id || $previous->status === 'send_queued' || (int) $previous->revision !== (int) $data['revision'] || $this->query()->where('previous_id', $previous->id)->exists())) {
                throw new PlanConflict('The earlier quotation changed or cannot be revised now.');
            }
            if (DB::table('lead_conversions')->where('tenant_id', $this->context->id())->where('lead_id', $scope->lead_id)->exists()
                || ($previous !== null && $this->isLinkedToConversion((int) $previous->id))) {
                throw new PlanConflict(self::PROJECT_CREATED);
            }
            $this->assertLeadActive((int) $scope->lead_id);
            $boq = json_decode($version->snapshot, true, flags: JSON_THROW_ON_ERROR);
            if (! $boq['ready']) {
                throw new PlanConflict('Some items of this BOQ version have no measurement yet. Calculate them in the BOQ, save a new version, then prepare the quotation.');
            }
            if (self::isExpired($boq)) {
                throw new PlanConflict(self::PAST_VALIDITY);
            }
            if ((int) ($boq['totals']['grand_total_minor'] ?? 0) <= 0) {
                throw new PlanConflict('This BOQ totals ₹0. Add the rates of its items before preparing a quotation.');
            }
            $localNow = DisplayTime::now();
            $year = (int) $localNow->format('Y');
            DB::table('boq_quotation_sequences')->insertOrIgnore(['tenant_id' => $tenant->id, 'year' => $year, 'last_number' => 0]);
            $sequence = DB::table('boq_quotation_sequences')->where('tenant_id', $tenant->id)->where('year', $year)->lockForUpdate();
            $number = (int) $sequence->firstOrFail()->last_number + 1;
            if ($number > 999999) {
                throw new PlanConflict('The annual quotation numbering limit was reached.');
            }
            $sequence->update(['last_number' => $number]);
            $reference = 'Q-'.$year.'-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
            $branding = app(WorkspaceSettings::class)->read()['values'];
            $snapshot = ['number' => $reference, 'edition' => self::nextEdition($previous),
                'date' => $localNow->toDateString(), 'currency' => 'INR',
                'company' => ['name' => $branding['brand_name'] ?: $tenant->name, 'tagline' => $branding['brand_tagline'], 'address' => $tenant->business_address, 'gstin' => $tenant->gstin,
                    'email' => $tenant->contact_email, 'phone' => $tenant->phone],
                'recipient' => $this->recipient((int) $scope->lead_id) ?? $boq['lead'], 'title' => $boq['name'], 'lines' => $this->publicLines($boq['lines']),
                'charge_label' => $boq['charge_label'], 'totals' => array_intersect_key($boq['totals'], array_flip(['subtotal_minor', 'discount_minor', 'taxable_minor', 'tax_minor', 'total_minor', 'additional_charge_minor', 'charge_tax_minor', 'grand_total_minor']))]
                + array_intersect_key($boq, ['quote_valid_until' => true, 'payment_schedule' => true, 'terms_conditions' => true]);
            $public = (string) Str::ulid();
            $insertPayload = ['public_id' => $public, 'tenant_id' => $tenant->id, 'template_id' => $scope->id,
                'workspace_version_id' => $version->id, 'lead_id' => $scope->lead_id, 'previous_id' => $previous?->id,
                'number' => $reference, 'edition' => $snapshot['edition'], 'source_revision' => $scope->revision,
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'snapshot_hash' => $this->fingerprint($snapshot),
                'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()];
            if (self::usesPhysicalDerivedColumns()) {
                $insertPayload['grand_total_minor'] = (int) ($snapshot['totals']['grand_total_minor'] ?? 0);
                $insertPayload['final_lead_id'] = null;
            }
            $id = $this->query()->insertGetId($insertPayload);
            $this->event($id, 'created', $actor->id, ['source_version' => $publicVersion]);
            $result = ['quotation' => $public, 'number' => $reference, 'revision' => 1, 'status' => 'draft'];
            $this->finish($claim, $result);

            return $result;
        }, 3);
    }

    /**
     * The client's decision on a quotation that was sent: accept makes it final, reject closes it with a
     * reason, reopen brings back an earlier version after its replacement was turned down. The decision
     * is about the quotation as it was sent; later edits to the working BOQ do not touch it.
     */
    public function transition(User $actor, string $public, string $operation, array $data): array
    {
        return DB::transaction(function () use ($actor, $public, $operation, $data): array {
            app(BoqAccess::class)->lock();
            $currentActor = User::whereKey($actor->id)->where('status', 'active')->firstOrFail();
            // Whoever handles the lead decides even without BOQ access, so the quotation is looked up studio-wide.
            $quote = FriendlyUrl::where($this->all(), $public)->lockForUpdate()->firstOrFail();
            abort_unless($this->mayDecide($currentActor, (int) $quote->lead_id), 403, 'Only whoever handles this lead, or a member who approves quotes, can record the client\'s decision.');
            $claim = $this->claim($operation, [$quote->public_id], $data);
            if ($claim['response'] !== null) {
                return $claim['response'];
            }
            $view = $this->present($quote);
            if ((int) $quote->revision !== (int) $data['revision']) {
                throw new PlanConflict('This quotation changed while you were viewing it. Reload it and record the decision again.');
            }
            if (! in_array($operation, ['accept', 'reject', 'reopen'], true)) {
                throw new \LogicException('Unknown quotation decision.');
            }
            if ($operation === 'reopen') {
                $this->assertCanReopen($quote, $view);
            } elseif ($quote->status !== 'sent' || $quote->sent_at === null) {
                throw new PlanConflict('Only a quotation that has been sent to the client can be accepted or rejected.');
            }
            if ($operation !== 'reject') {
                $this->assertLeadActive((int) $quote->lead_id);
            }
            if ($operation === 'accept' && $view['expired']) {
                throw new PlanConflict('This quotation has expired. Revise its validity before recording acceptance.');
            }
            if ($operation === 'accept' && (int) ($view['snapshot']['totals']['grand_total_minor'] ?? 0) <= 0) {
                throw new PlanConflict(self::ZERO_TOTAL);
            }
            if ($operation === 'accept' && $this->all()->where('lead_id', $quote->lead_id)->where('is_final', true)->where('id', '<>', $quote->id)->exists()) {
                throw new PlanConflict('This lead already has a final quotation. Revise that quotation first.');
            }
            $status = ['accept' => 'accepted', 'reject' => 'rejected', 'reopen' => 'sent'][$operation];
            $updatePayload = ['status' => $status, 'is_final' => $operation === 'accept',
                'rejection_reason' => $operation === 'reject' ? $data['reason'] : null,
                'finalized_at' => $operation === 'accept' ? now() : null,
                'decided_by' => $operation === 'reopen' ? null : $actor->id,
                'revision' => $quote->revision + 1, 'updated_at' => now()];
            if (self::usesPhysicalDerivedColumns()) {
                $updatePayload['final_lead_id'] = $operation === 'accept' ? (int) $quote->lead_id : null;
            }
            $this->all()->where('id', $quote->id)->update($updatePayload);
            $this->event($quote->id, $operation === 'reopen' ? 'reopened' : $status, $actor->id, $operation === 'reject' ? ['reason' => $data['reason']] : []);
            $response = ['quotation' => $quote->public_id, 'status' => $status, 'revision' => $quote->revision + 1];
            $this->finish($claim, $response);

            return $response;
        }, 3);
    }

    /**
     * Whether this member may record the client's yes or no on a quotation of the lead: a member who
     * approves quotes, or whoever handles the lead.
     */
    public function mayDecide(User $actor, int $leadId): bool
    {
        if (Gate::forUser($actor)->allows(Permission::FinalizeQuotation->value) && $this->leadScope->allowsLead($leadId)) {
            return true;
        }

        return Gate::forUser($actor)->allows(Permission::EditLeads->value)
            && DB::table('leads as lead')
                ->join('memberships as handler', fn ($join) => $join->on('handler.id', '=', 'lead.assignee_id')->on('handler.tenant_id', '=', 'lead.tenant_id'))
                ->where('lead.tenant_id', $this->context->id())->where('lead.id', $leadId)
                ->where('handler.user_id', $actor->id)->where('handler.status', 'active')->exists();
    }

    /** Whether this version can be reopened right now. */
    public function canReopen(object $quote): bool
    {
        try {
            $this->assertCanReopen($quote, $this->present($quote));

            return true;
        } catch (PlanConflict) {
            return false;
        }
    }

    /**
     * An earlier version comes back when the version that replaced it was turned down and the client
     * wants the earlier one after all. Nothing else of the lead may be with the client at that moment.
     */
    private function assertCanReopen(object $quote, array $view): void
    {
        if ($quote->status !== 'superseded' || $quote->sent_at === null) {
            throw new PlanConflict('Only an earlier version that was sent to the client and then replaced can be reopened.');
        }
        if ($view['expired']) {
            throw new PlanConflict('This quotation has expired. Prepare a new version with a new validity date instead of reopening it.');
        }
        $live = $this->all()->where('lead_id', $quote->lead_id)->where('id', '<>', $quote->id)
            ->whereIn('status', ['send_queued', 'sent', 'accepted'])->orderByDesc('id')->value('number');
        if ($live !== null) {
            throw new PlanConflict('Quotation '.$live.' of this lead is still with the client. Record the client\'s decision on it before reopening an earlier version.');
        }
        if (DB::table('lead_conversions')->where('tenant_id', $this->context->id())->where('lead_id', $quote->lead_id)->exists()) {
            throw new PlanConflict('This lead is already a project. Its quotations are closed.');
        }
    }

    /**
     * The review a draft passes before it may go to the client: its maker asks for it, and whoever runs
     * the BOQ desk approves it or sends it back with a remark.
     *
     * @param  array{revision: int|string, request_key: string, remark?: ?string}  $data
     */
    public function review(User $actor, string $public, string $operation, array $data): array
    {
        return DB::transaction(function () use ($actor, $public, $operation, $data): array {
            app(BoqAccess::class)->lock();
            $current = User::whereKey($actor->id)->where('status', 'active')->firstOrFail();
            $operation === 'request'
                ? Gate::forUser($current)->authorize('create', BoqCategory::class)
                : Gate::forUser($current)->authorize(Permission::LeadBoq->value);
            $quote = $this->find($public);
            $claim = $this->claim('review-'.$operation, [$quote->public_id], $data);
            if ($claim['response'] !== null) {
                return $claim['response'];
            }
            if ((int) $quote->revision !== (int) $data['revision']) {
                throw new PlanConflict('This quotation changed while you were viewing it. Reload it and try again.');
            }
            if ($quote->status !== 'draft') {
                throw new PlanConflict('Only a draft can be reviewed. This quotation has already gone to the client or was replaced.');
            }
            $this->assertLeadActive((int) $quote->lead_id);
            if (! $this->present($quote)['current_source']) {
                throw new PlanConflict(self::STALE_SOURCE);
            }
            $state = $quote->review_state;
            $remark = trim((string) ($data['remark'] ?? '')) ?: null;
            $changes = match ($operation) {
                'request' => match ($state) {
                    'pending' => throw new PlanConflict('This quotation is already waiting for approval.'),
                    'approved' => throw new PlanConflict('This quotation is already approved. It can be sent to the client.'),
                    default => ['review_state' => 'pending', 'review_requested_by' => $actor->id, 'review_requested_at' => now(),
                        'reviewed_by' => null, 'reviewed_at' => null, 'review_remark' => null],
                },
                'approve' => $state === 'approved'
                    ? throw new PlanConflict('This quotation is already approved.')
                    : ['review_state' => 'approved', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_remark' => $remark],
                'return' => match (true) {
                    $state === 'returned' => throw new PlanConflict('This quotation was already sent back.'),
                    $remark === null => throw ValidationException::withMessages(['remark' => 'Write what has to change, so the BOQ Maker knows what to fix.']),
                    default => ['review_state' => 'returned', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_remark' => $remark],
                },
                default => throw new \LogicException('Unknown review step.'),
            };
            $this->query()->where('id', $quote->id)->update($changes + ['revision' => $quote->revision + 1, 'updated_at' => now()]);
            $kind = ['request' => 'review_requested', 'approve' => 'approved', 'return' => 'returned'][$operation];
            $this->event((int) $quote->id, $kind, $actor->id, $remark === null ? [] : ['remark' => $remark]);
            $response = ['quotation' => $quote->public_id, 'status' => 'draft', 'review' => $changes['review_state'], 'revision' => $quote->revision + 1];
            $this->finish($claim, $response);

            return $response;
        }, 3);
    }

    /**
     * A draft goes to the client only once it is approved. Whoever runs the BOQ desk approves by
     * sending it, and that is recorded; everyone else is refused until the review is done.
     * Call inside the transaction that sends the draft.
     */
    public function releaseToClient(object $quote, User $actor): void
    {
        if ($quote->status !== 'draft') {
            return;
        }
        $this->assertLeadActive((int) $quote->lead_id);
        if ((int) ($quote->grand_total_minor ?? 0) <= 0) {
            throw new PlanConflict(self::ZERO_TOTAL);
        }
        if (($quote->review_state ?? null) === 'approved') {
            return;
        }
        if (! Gate::forUser($actor)->allows(Permission::LeadBoq->value)) {
            throw new PlanConflict(self::NEEDS_APPROVAL);
        }
        $this->query()->where('id', $quote->id)->update(['review_state' => 'approved', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_remark' => null]);
        $this->event((int) $quote->id, 'approved', $actor->id, ['on_send' => true]);
    }

    /** Whether this member may take the quotation out of the studio as a PDF: an unapproved draft stays with the desk. */
    public function mayExport(object $quote, User $actor): bool
    {
        return $quote->status !== 'draft' || ($quote->review_state ?? null) === 'approved'
            || Gate::forUser($actor)->allows(Permission::LeadBoq->value);
    }

    /**
     * The lead's contact details as they read today. The saved BOQ version may be older than a correction
     * made on the lead, and the quotation is addressed to the client, not to the version.
     *
     * @return array{id: string, name: ?string, email: ?string, phone: ?string}|null
     */
    private function recipient(int $leadId): ?array
    {
        $lead = DB::table('leads')->where('tenant_id', $this->context->id())->where('id', $leadId)->first(['public_id', 'name', 'email', 'phone']);

        return $lead === null ? null : ['id' => $lead->public_id, 'name' => $lead->name, 'email' => $lead->email, 'phone' => $lead->phone];
    }

    /**
     * A draft has not gone to the client, so it follows the lead: a name, phone or email corrected after the
     * draft was made shows on it the next time it is prepared. A quotation that went out never changes.
     */
    private function addressToLead(User $actor, int $draftId): int
    {
        return DB::transaction(function () use ($actor, $draftId): int {
            $draft = $this->all()->where('id', $draftId)->lockForUpdate()->firstOrFail(['id', 'status', 'sent_at', 'revision', 'lead_id', 'snapshot']);
            $recipient = $this->recipient((int) $draft->lead_id);
            $snapshot = json_decode($draft->snapshot, true, flags: JSON_THROW_ON_ERROR);
            if ($recipient === null || $draft->status !== 'draft' || $draft->sent_at !== null || ($snapshot['recipient'] ?? null) == $recipient) {
                return (int) $draft->revision;
            }
            $snapshot['recipient'] = $recipient;
            $this->all()->where('id', $draft->id)->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'snapshot_hash' => $this->fingerprint($snapshot), 'revision' => (int) $draft->revision + 1, 'updated_at' => now()]);
            $this->event((int) $draft->id, 'recipient_updated', $actor->id, ['name' => $recipient['name']]);

            return (int) $draft->revision + 1;
        });
    }

    private function assertLeadActive(int $leadId): void
    {
        if (DB::table('leads')->where('tenant_id', $this->context->id())->where('id', $leadId)->whereNotNull('archived_at')->exists()) {
            throw new PlanConflict(self::ARCHIVED_LEAD);
        }
    }

    public function markSent(User $actor, string $public, array $data): array
    {
        return DB::transaction(function () use ($actor, $public, $data): array {
            $this->lock($actor);
            $quote = $this->find($public);
            $claim = $this->claim('mark-sent', [$quote->public_id], $data);
            if ($claim['response'] !== null) {
                return $claim['response'];
            }
            $view = $this->present($quote);
            if (isset($data['revision']) && (int) $quote->revision !== (int) $data['revision']) {
                throw new PlanConflict('The quotation changed before it could be marked as sent. Reload and try again.');
            }
            if (! in_array($quote->status, ['draft', 'sent'], true)) {
                throw new PlanConflict('Only a draft or sent quotation can be marked as sent.');
            }
            if ($quote->status === 'draft' && ! $view['current_source']) {
                throw new PlanConflict(self::STALE_SOURCE);
            }
            if ($view['expired']) {
                throw new PlanConflict('This quotation has expired. Revise its validity before sending.');
            }
            if ($quote->status === 'draft') {
                $this->releaseToClient($quote, $actor);
                $nextRevision = (int) $quote->revision + 1;
                $this->query()->where('id', $quote->id)->update([
                    'status' => 'sent',
                    'sent_at' => $quote->sent_at ?? now(),
                    'revision' => $nextRevision,
                    'updated_at' => now(),
                ]);
                $this->supersedePriorOnSend((int) $quote->id, $actor->id);
                $this->event($quote->id, 'marked_sent', $actor->id, ['channel' => $data['channel'] ?? 'manual']);
                $response = ['quotation' => $quote->public_id, 'status' => 'sent', 'revision' => $nextRevision];
            } else {
                $response = ['quotation' => $quote->public_id, 'status' => 'sent', 'revision' => (int) $quote->revision];
            }
            $this->finish($claim, $response);

            return $response;
        }, 3);
    }

    public function event(int $quote, string $kind, ?int $actor, array $details = []): void
    {
        $this->events($quote)->insert(['tenant_id' => $this->context->id(), 'quotation_id' => $quote, 'kind' => $kind,
            'user_id' => $actor, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    public function assertCanSendOrSupersede(object $quote, ?User $actor): void
    {
        $seen = [(int) $quote->id => true];
        $parentId = $quote->previous_id !== null ? (int) $quote->previous_id : null;
        while ($parentId !== null && ! isset($seen[$parentId])) {
            $seen[$parentId] = true;
            $ancestor = $this->query()->where('id', $parentId)->first(['id', 'previous_id', 'status', 'is_final']);
            if ($ancestor === null) {
                break;
            }
            if ($ancestor->status !== 'superseded') {
                if ($this->isLinkedToConversion((int) $ancestor->id)) {
                    throw new PlanConflict('Cannot supersede a quotation linked to a converted client/project.');
                }
                if ($ancestor->status === 'accepted' || (bool) $ancestor->is_final) {
                    if ($actor === null || ! Gate::forUser($actor)->allows(Permission::FinalizeQuotation->value)) {
                        throw new PlanConflict('Only a user authorized to finalize quotations can supersede an accepted quotation.');
                    }
                }
            }
            $parentId = $ancestor->previous_id !== null ? (int) $ancestor->previous_id : null;
        }
    }

    public function supersedePriorOnSend(int $quoteId, ?int $actorId = null): void
    {
        $current = $this->query()->where('id', $quoteId)->first(['id', 'public_id', 'template_id', 'lead_id', 'previous_id', 'source_revision']);
        if ($current === null) {
            return;
        }

        $seen = [(int) $current->id => true];
        $parentId = $current->previous_id !== null ? (int) $current->previous_id : null;
        while ($parentId !== null && ! isset($seen[$parentId])) {
            $seen[$parentId] = true;
            $ancestor = $this->query()->where('id', $parentId)->lockForUpdate()->first(['id', 'previous_id', 'status', 'is_final', 'revision']);
            if ($ancestor === null) {
                break;
            }
            if ($ancestor->status !== 'superseded') {
                if ($this->isLinkedToConversion((int) $ancestor->id)) {
                    throw new PlanConflict('Cannot supersede a quotation linked to a converted client/project.');
                }
                if ($ancestor->status === 'accepted' || (bool) $ancestor->is_final) {
                    $freshActor = $actorId !== null ? User::whereKey($actorId)->where('status', 'active')->first() : null;
                    if ($freshActor === null || ! Gate::forUser($freshActor)->allows(Permission::FinalizeQuotation->value)) {
                        throw new PlanConflict('Only a user authorized to finalize quotations can supersede an accepted quotation.');
                    }
                }
                $supPayload = [
                    'status' => 'superseded',
                    'is_final' => false,
                    'revision' => (int) $ancestor->revision + 1,
                    'updated_at' => now(),
                ];
                if (self::usesPhysicalDerivedColumns()) {
                    $supPayload['final_lead_id'] = null;
                }
                $this->query()->where('id', $ancestor->id)->update($supPayload);
                $this->event((int) $ancestor->id, 'superseded', $actorId, ['replacement' => $current->public_id]);
            }
            $parentId = $ancestor->previous_id !== null ? (int) $ancestor->previous_id : null;
        }

        self::invalidate($this->context->id(), (int) $current->template_id, (int) $current->source_revision);

        // A client who has received a quotation is a qualified lead.
        if ($current->lead_id !== null) {
            app(LeadDirectory::class)->advanceTo((int) $current->lead_id, 'qualified', $actorId);
        }
    }

    private function isLinkedToConversion(int $quotationId): bool
    {
        $tenantId = $this->context->id();

        return DB::table('projects')
            ->where('tenant_id', $tenantId)
            ->where('quotation_id', $quotationId)
            ->exists()
            || DB::table('lead_conversions')
                ->where('tenant_id', $tenantId)
                ->where('quotation_id', $quotationId)
                ->exists();
    }

    public static function invalidate(int $tenant, int $scope, int $revision): void
    {
        $invPayload = ['status' => 'superseded', 'is_final' => false, 'revision' => DB::raw('revision + 1'), 'updated_at' => now()];
        if (self::usesPhysicalDerivedColumns()) {
            $invPayload['final_lead_id'] = null;
        }
        DB::table('boq_quotations')->where('tenant_id', $tenant)->where('template_id', $scope)->where('source_revision', '<', $revision)
            ->where('is_final', false)->whereNotIn('status', ['accepted', 'superseded'])
            ->update($invPayload);
    }

    private static function usesPhysicalDerivedColumns(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $extra = (string) DB::table('information_schema.COLUMNS')
                ->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', 'boq_quotations')
                ->where('COLUMN_NAME', 'grand_total_minor')
                ->value('EXTRA');
            $cached = ! str_contains(strtolower($extra), 'generated');
        } catch (\Throwable) {
            $cached = false;
        }

        return $cached;
    }

    public function fingerprint(array $snapshot): string
    {
        return hash('sha256', json_encode($this->canonical($snapshot), JSON_THROW_ON_ERROR));
    }

    private function lock(User $actor): object
    {
        $tenant = app(BoqAccess::class)->lock();
        $current = User::whereKey($actor->id)->where('status', 'active')->firstOrFail();
        Gate::forUser($current)->authorize('create', BoqCategory::class);

        return $tenant;
    }

    private function claim(string $operation, array $target, array $data): array
    {
        $data['request_key'] = strtolower($data['request_key']);
        $key = hash('sha256', 'quotation:'.$data['request_key']);
        $payload = $this->fingerprint([$operation, $target, $data]);
        $prior = DB::table('boq_template_requests')->where('tenant_id', $this->context->id())->where('key_hash', $key)->first();
        if ($prior !== null && ! hash_equals($prior->payload_hash, $payload)) {
            throw new PlanConflict('This quotation request key was used with different data.');
        }

        return ['key' => $key, 'payload' => $payload, 'response' => $prior === null ? null : json_decode($prior->response, true, flags: JSON_THROW_ON_ERROR)];
    }

    private function finish(array $claim, array $response): void
    {
        DB::table('boq_template_requests')->insert(['tenant_id' => $this->context->id(), 'key_hash' => $claim['key'], 'payload_hash' => $claim['payload'],
            'response' => json_encode($response, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    private function canonical(array $values): array
    {
        if (! array_is_list($values)) {
            ksort($values);
        }
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->canonical($value);
            }
        }

        return $values;
    }

    private function publicLines(array $lines): array
    {
        $result = [];
        foreach ($lines as $line) {
            if (! $line['included']) {
                continue;
            }
            $calculation = $line['result'];
            $result[] = ['room' => $line['room'], 'name' => $line['name'], 'specification' => AiRateMark::strip($line['specification'])]
                + (! empty($line['image']) ? ['image' => $line['image']] : [])
                + ['quantity' => $calculation['billable_quantity'], 'unit' => $calculation['unit_snapshot']['code'],
                    'amounts' => array_intersect_key($calculation, array_flip(['unit_selling_rate_minor', 'subtotal_minor', 'discount_minor', 'taxable_minor', 'tax_minor', 'total_minor']))];
        }

        return $result;
    }
}
