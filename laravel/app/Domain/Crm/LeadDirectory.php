<?php

namespace App\Domain\Crm;

use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Integrations\ConversionOutbox;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\ChatOwner;
use App\Support\FriendlyUrl;
use App\Support\ListPage;
use App\Support\PhoneDigits;
use App\Support\WorkScheduleClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class LeadDirectory
{
    /** @var array<int, array<int, string>> the stage of each lead status, by studio */
    private array $stages = [];

    public function __construct(private TenantContext $context) {}

    public static function normalizePhone(?string $phone): ?string
    {
        if (! is_string($phone) || trim($phone) === '') {
            return null;
        }
        $digits = PhoneDigits::key($phone);

        return $digits === '' ? null : substr($digits, 0, 20);
    }

    /**
     * How the number of one person may be stored: leads saved before 29 December 2026 kept the 0 or 00 of "0091" and "091".
     *
     * @return list<string>
     */
    public static function phoneSpellings(string $normPhone): array
    {
        return strlen($normPhone) === 10 ? [$normPhone, '0091'.$normPhone, '091'.$normPhone] : [$normPhone, '00'.$normPhone];
    }

    /** Contact details a public form can offer for an existing lead without changing it. */
    public const OFFERED_CONTACT_LABELS = ['name' => 'Name', 'phone' => 'Phone', 'email' => 'Email', 'whatsapp' => 'WhatsApp number'];

    private const REQUIREMENTS_MAX = 16000;

    /** The same lead asked again: its salesperson gets one email in this time, however often the form is sent. */
    private const REPEAT_EMAIL_MINUTES = 60;

    /** The leads whose call was snoozed, and those with a late follow-up: read once for the studio, not for each lead. */
    private const CALLBACK_SNOOZED = "lead.id IN (
        SELECT snoozed.lead_id FROM lead_tasks snoozed
        INNER JOIN leads AS called ON called.id = snoozed.lead_id AND called.callback_at = snoozed.starts_at
        WHERE snoozed.tenant_id = ? AND snoozed.kind = 'follow_up' AND snoozed.state = 'open' AND snoozed.snoozed_until > ?
    )";

    /** When the lead last came in: the second sort key of the lead list. */
    private const LAST_SEEN = 'COALESCE(lead.last_submitted_at, lead.created_at)';

    private const OVERDUE_FOLLOW_UP = "lead.id IN (
        SELECT fu.lead_id FROM lead_tasks fu
        WHERE fu.tenant_id = ? AND fu.kind = 'follow_up' AND fu.state = 'open' AND fu.starts_at < ?
          AND (fu.snoozed_until IS NULL OR fu.snoozed_until <= ?)
    )";

    /**
     * Whether a lead has a call or follow-up of an earlier day waiting that nobody snoozed.
     *
     * @return array{string, list<mixed>} the condition on "lead" and its bindings
     */
    public static function overdue(int $tenantId): array
    {
        $clock = WorkScheduleClock::current();

        return ['((lead.callback_at < ? AND NOT '.self::CALLBACK_SNOOZED.') OR '.self::OVERDUE_FOLLOW_UP.')',
            [$clock->today, $tenantId, $clock->now, $tenantId, $clock->today, $clock->now]];
    }

    /**
     * Ids of the lead statuses of a stage. Compared with the status a lead carries they need no join, so an
     * index holds the whole answer.
     *
     * @return list<int>
     */
    public function statusIds(string $stage): array
    {
        $stages = $this->stages[$this->context->id()] ??= $this->statuses()->pluck('stage', 'id')->all();

        return array_keys($stages, $stage, true);
    }

    public function list(array $filter, ?int $currentMemberId = null, bool $includeArchived = false): Builder
    {
        $rows = $this->leads()->leftJoin('lead_statuses as status', function ($join) {
            $join->on('status.id', '=', 'lead.status_id')->on('status.tenant_id', '=', 'lead.tenant_id');
        })->leftJoin('memberships as assigned_member', function ($join) {
            $join->on('assigned_member.id', '=', 'lead.assignee_id')->on('assigned_member.tenant_id', '=', 'lead.tenant_id');
        })->leftJoin('users as assigned_user', 'assigned_user.id', '=', 'assigned_member.user_id')->select([
            'lead.public_id', 'lead.url_reference', 'lead.name', 'lead.email', 'lead.phone', 'lead.source',
            'lead.submission_count', 'lead.alternate_emails', 'lead.alternate_phones', 'lead.last_submitted_at',
            'lead.callback_at', 'lead.archived_at',
            'lead.distribution_rule_id', 'lead.distribution_queued_at', 'lead.assigned_at', 'lead.completed_at', 'lead.handling_seconds',
            'lead.revision', 'lead.updated_at', 'lead.assignee_id', 'status.public_id as status_public_id', 'status.name as status', 'status.stage',
            'assigned_member.public_id as assignee_public_id', 'assigned_user.name as assignee_name',
        ]);
        if (isset($filter['search'])) {
            $escaped = strtr($filter['search'], ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
            $term = $escaped.'%';
            $anyTerm = '%'.$escaped.'%';
            $normSearchPhone = self::normalizePhone($filter['search']);
            $rows->where(function (Builder $query) use ($term, $anyTerm, $normSearchPhone): void {
                $query->where('lead.name', 'like', $anyTerm)
                    ->orWhere('lead.email', 'like', $anyTerm)
                    ->orWhere('lead.phone', 'like', $term)
                    ->orWhere('lead.alternate_emails', 'like', $anyTerm)
                    ->orWhere('lead.alternate_phones', 'like', $anyTerm)
                    // Only what was captured (city, company, campaign...): the field names of the intake
                    // record ("source_platform", "page_id"...) are not something a person searches for.
                    ->orWhereRaw("JSON_SEARCH(lead.intake, 'one', ?) IS NOT NULL", [$anyTerm]);
                if ($normSearchPhone !== null && strlen($normSearchPhone) >= 5) {
                    $query->orWhere('lead.phone_normalized', 'like', $normSearchPhone.'%');
                }
            });
        }
        if (isset($filter['status'])) {
            $rows->where('lead.status_id', $this->statuses()->where('public_id', $filter['status'])->value('id') ?? 0);
        }
        if (isset($filter['assignee'])) {
            if ($filter['assignee'] === 'unassigned') {
                $rows->whereNull('lead.assignee_id');
            } else {
                $rows->where('assigned_member.public_id', $filter['assignee']);
            }
        }
        if (isset($filter['traffic'])) {
            $rows->whereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(lead.intake, '$.traffic')), 'unknown') = ?", [$filter['traffic']]);
        }
        if (isset($filter['website_page'])) {
            $rows->where('lead.intake->website_page', 'like', addcslashes($filter['website_page'], '%_\\').'%');
        }
        LeadDirectoryFilters::apply($rows, $filter, $this->context->id(), $this->statusIds(...));
        if (($filter['view'] ?? 'all') === 'archived') {
            $rows->whereNotNull('lead.archived_at');
        } elseif (! $includeArchived) {
            $rows->whereNull('lead.archived_at');
        }
        if (isset($filter['view']) && ! in_array($filter['view'], ['all', 'archived'], true)) {
            match ($filter['view']) {
                'active' => $rows->whereNotIn('lead.status_id', $this->statusIds('closed')),
                'my' => $currentMemberId !== null
                    ? $rows->where('lead.assignee_id', $currentMemberId)
                    : $rows->whereRaw('1 = 0'),
                'unassigned' => $rows->whereNull('lead.assignee_id')->whereNotIn('lead.status_id', $this->statusIds('closed')),
                'visit_scheduled' => $rows->whereExists(
                    DB::table('lead_tasks as sv')
                        ->whereColumn('sv.tenant_id', 'lead.tenant_id')
                        ->whereColumn('sv.lead_id', 'lead.id')
                        ->where('sv.kind', 'site_visit')
                        ->where('sv.state', 'open')
                ),
                'overdue' => $rows->whereNotIn('lead.status_id', $this->statusIds('closed'))->whereRaw(...self::overdue($this->context->id())),
                'proposal_sent' => $rows->whereExists(
                    DB::table('boq_quotations as bq')
                        ->whereColumn('bq.tenant_id', 'lead.tenant_id')
                        ->whereColumn('bq.lead_id', 'lead.id')
                        ->whereIn('bq.status', ['sent', 'accepted'])
                ),
                'closed' => $rows->whereIn('lead.status_id', $this->statusIds('closed')),
                default => null,
            };
        }
        $this->applyAttribution($rows, $filter);

        return $rows->orderByRaw('lead.callback_at IS NULL, lead.callback_at ASC')
            ->orderByRaw(self::LAST_SEEN.' DESC')
            ->orderByDesc('lead.id');
    }

    /**
     * The leads right before and right after this one in a listing of list(), read in one query from the place the
     * lead has in that order. The lead itself may have left the listing: its place in the order still counts.
     *
     * @return array{previous: ?object, next: ?object}
     */
    public function neighbours(Builder $listing, object $lead): array
    {
        $seen = $lead->last_submitted_at ?? $lead->created_at;
        $side = function (string $name) use ($lead, $seen): Builder {
            [$later, $earlier, $up, $down] = $name === 'next' ? ['>', '<', 'asc', 'desc'] : ['<', '>', 'desc', 'asc'];

            return DB::table('listing as lead')
                ->where(fn (Builder $place) => $place
                    ->where(fn (Builder $sameCallback) => $sameCallback
                        ->where('lead.callback_at', $lead->callback_at)
                        ->whereRaw('('.self::LAST_SEEN.' '.$earlier.' ? OR ('.self::LAST_SEEN.' = ? AND lead.id '.$earlier.' ?))', [$seen, $seen, $lead->id]))
                    ->when($lead->callback_at !== null, fn (Builder $other) => $other->orWhere('lead.callback_at', $later, $lead->callback_at))
                    // Leads without a callback stand after all the others.
                    ->when(($lead->callback_at !== null) === ($name === 'next'), fn (Builder $other) => $other->whereNull('lead.callback_at', 'or', $name !== 'next')))
                ->orderByRaw('lead.callback_at IS NULL '.$up.', lead.callback_at '.$up)
                ->orderByRaw(self::LAST_SEEN.' '.$down)
                ->orderBy('lead.id', $down)
                ->limit(1)
                ->select('lead.id')
                ->selectRaw('? as side', [$name]);
        };
        // Both sides look at one and the same reading of the listing: a search takes long enough once. The limit,
        // more than any studio has, is what makes the database read it only once.
        $listed = ListPage::light($listing)->select(['lead.id', 'lead.callback_at', 'lead.last_submitted_at', 'lead.created_at'])->reorder()->limit(100_000_000);
        $beside = DB::query()->fromSub($side('next')->unionAll($side('previous')), 'beside')->join('leads as lead', 'lead.id', '=', 'beside.id')
            ->select(['lead.public_id', 'lead.url_reference', 'lead.name', 'beside.side']);
        $found = collect(DB::select('WITH listing AS ('.$listed->toSql().') '.$beside->toSql(), [...$listed->getBindings(), ...$beside->getBindings()]))->keyBy('side');

        return ['previous' => $found->get('previous'), 'next' => $found->get('next')];
    }

    public function attributionOptions(array $filter, ?int $scopedMemberId = null): array
    {
        $source = isset($filter['source']) ? LeadSource::from($filter['source']) : null;
        if ($source === null) {
            return [];
        }
        $selected = ['source' => $source->value];
        $options = [];
        foreach (LeadSource::ATTRIBUTION as $field) {
            if (! $source->supports($field)) {
                continue;
            }
            $query = $this->leads()->whereNotNull('lead.'.$field);
            if ($scopedMemberId !== null) {
                $query->where('lead.assignee_id', $scopedMemberId);
            }
            $this->applyAttribution($query, $selected);
            $options[$field] = $query->distinct()->orderBy('lead.'.$field)->limit(100)->pluck('lead.'.$field)->all();
            if (isset($filter[$field])) {
                $selected[$field] = $filter[$field];
            }
        }

        return $options;
    }

    public function statuses(): Builder
    {
        return DB::table('lead_statuses')->where('tenant_id', $this->context->id());
    }

    public function createStatus(array $fields): void
    {
        $this->stages = [];
        DB::transaction(function () use ($fields): void {
            $this->lockTenant();
            $this->defaultStatus();
            if ($this->statuses()->count() >= 100 || $this->statuses()->where('name', $fields['name'])->exists()) {
                throw new PlanConflict('That status already exists or this workspace has reached its status limit.');
            }
            $id = (string) Str::ulid();
            $this->statuses()->insert([
                'public_id' => $id, 'tenant_id' => $this->context->id(), 'code' => $id, 'name' => $fields['name'],
                'stage' => $fields['stage'], 'position' => (int) ($this->statuses()->max('position') ?? 0) + 10,
            ]);
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  array<string, mixed>  $routingFields
     * @param  ?CarbonImmutable  $submittedAt  when the person asked, for an enquiry that is brought in later
     */
    public function record(array $details, string $requestKey, ?int $actor, bool $deduplicate = false, array $routingFields = [], ?int $restrictMergeToMemberId = null, ?int $clientId = null, bool $publicSubmission = false, ?CarbonImmutable $submittedAt = null): object
    {
        $details = array_intersect_key($details, array_flip(['name', 'email', 'phone', 'source',
            'callback_at', 'requirements', 'intake', 'assignee_id', ...LeadSource::ATTRIBUTION]));
        $key = hash('sha256', $requestKey);
        ksort($details);
        $fingerprint = hash('sha256', json_encode($details, JSON_THROW_ON_ERROR));

        $pendingNotify = null;
        $pendingQueue = [];
        $tenantId = $this->context->id();

        $lead = DB::transaction(function () use ($details, $key, $fingerprint, $actor, $deduplicate, $routingFields, $restrictMergeToMemberId, $clientId, $tenantId, $publicSubmission, $submittedAt, &$pendingNotify, &$pendingQueue): object {
            $this->lockTenant();
            $existing = $this->leads()->where('lead.request_key', $key)->first();
            if ($existing !== null) {
                if (! hash_equals($existing->request_fingerprint, $fingerprint)) {
                    throw new PlanConflict('This request key is already in use for a different enquiry.');
                }

                return $existing;
            }

            $priorActivity = DB::table('lead_activity')
                ->where('tenant_id', $tenantId)
                ->where('request_key', $key)
                ->first();
            if ($priorActivity !== null) {
                if (! hash_equals((string) $priorActivity->request_fingerprint, $fingerprint)) {
                    throw new PlanConflict('This request key is already in use for a different enquiry.');
                }

                return $this->leads()->where('lead.id', $priorActivity->lead_id)->firstOrFail();
            }

            $normPhone = self::normalizePhone($details['phone'] ?? null);
            $normEmail = isset($details['email']) && trim((string) $details['email']) !== ''
                ? Str::lower(trim((string) $details['email']))
                : null;

            $returning = null;
            if ($deduplicate && ($normPhone !== null || $normEmail !== null)) {
                $matched = $this->findDuplicateMatch($normPhone, $normEmail);
                // A client who asks again starts a new lead: an old lost or archived one is not brought back for it.
                if ($matched !== null && $this->isFinished($matched) && ($returning = $this->returningClient($clientId, $normPhone, $normEmail)) !== null) {
                    $matched = null;
                }
                if ($matched !== null) {
                    if ($restrictMergeToMemberId !== null && (int) ($matched->assignee_id ?? 0) !== $restrictMergeToMemberId) {
                        throw new PlanConflict('A lead with this contact already exists in the workspace. Contact your manager to view or reassign it.');
                    }

                    return $this->mergeDuplicateSubmission($matched, $details, $normPhone, $normEmail, $key, $fingerprint, $actor, $publicSubmission, $submittedAt);
                }
            }

            // A contact whose earlier enquiry was converted is a returning client: this enquiry
            // becomes its own lead, linked to that client, with its own BOQ and quotation.
            $returning ??= $this->returningClient($clientId, $deduplicate ? $normPhone : null, $deduplicate ? $normEmail : null);
            // The deal may be won while its project is not made yet: then there is no client to link, only the won lead.
            $wonBefore = $returning === null && $deduplicate ? $this->wonLead($normPhone, $normEmail) : null;
            $handler = $returning->assignee_id ?? $wonBefore->assignee_id ?? null;
            if ($handler !== null && (! array_key_exists('assignee_id', $details) || $details['assignee_id'] === null)) {
                $details['assignee_id'] = $handler;
            }

            if ($actor !== null) {
                LeadAllowance::ensureOneMore($tenantId);
            }

            $status = $this->defaultStatus();
            $publicId = (string) Str::ulid();
            $now = now();

            $distributor = app(LeadDistributor::class);
            $autoResolution = null;
            $distributionRuleId = null;
            $distributionQueuedAt = null;
            $assignedAt = null;

            if (! array_key_exists('assignee_id', $details) || $details['assignee_id'] === null) {
                $autoResolution = $distributor->resolveForNewLead($tenantId, $details, $routingFields);
                if ($autoResolution['matched']) {
                    $distributionRuleId = $autoResolution['rule_id'];
                    if ($autoResolution['assignee_id'] !== null) {
                        $details['assignee_id'] = $autoResolution['assignee_id'];
                        $assignedAt = $now;
                    } elseif ($autoResolution['queued']) {
                        $distributionQueuedAt = $now;
                    }
                }
            } else {
                $assignedAt = $now;
            }

            $id = DB::table('leads')->insertGetId($details + [
                'tenant_id' => $tenantId,
                'public_id' => $publicId,
                'client_id' => $returning?->client_id,
                'status_id' => $status->id,
                'distribution_rule_id' => $distributionRuleId,
                'distribution_queued_at' => $distributionQueuedAt,
                'assigned_at' => $assignedAt,
                'phone_normalized' => $normPhone,
                'submission_count' => 1,
                'last_submitted_at' => $submittedAt ?? $now,
                'request_key' => $key,
                'request_fingerprint' => $fingerprint,
                'created_at' => $submittedAt ?? $now,
                'updated_at' => $now,
            ]);
            FriendlyUrl::claim('leads', $id, $details['name'] ?? null);
            $lead = $this->leads()->where('lead.id', $id)->firstOrFail();
            $this->activity($lead, $actor, 'lead.created', details: ['status' => $status->name]);
            // Told once everything is saved: the answer about ad data consent is stored after the lead.
            DB::afterCommit(static fn () => self::reportNewLead($tenantId, $id, $status, $submittedAt));

            if ($returning !== null) {
                $this->activity($lead, $actor, 'lead.returning_client', details: [
                    'client' => $returning->public_id,
                    'client_name' => $returning->name,
                ]);
            } elseif ($wonBefore !== null) {
                $this->activity($lead, $actor, 'lead.returning_client', details: [
                    'earlier_lead' => $wonBefore->public_id,
                    'client_name' => $wonBefore->name,
                ]);
            }

            if ($autoResolution !== null && $autoResolution['matched']) {
                $distributor->recordLog($tenantId, $id, $autoResolution);
                if ($autoResolution['assignee_id'] !== null) {
                    $assigneeName = (string) (DB::table('memberships as m')
                        ->join('users as u', 'u.id', '=', 'm.user_id')
                        ->where('m.id', $autoResolution['assignee_id'])
                        ->value('u.name') ?? 'Team member');
                    $this->activity($lead, null, 'lead.auto_assigned', details: [
                        'rule' => $autoResolution['rule_name'],
                        'method' => $autoResolution['method'],
                        'assignee' => $assigneeName,
                    ]);
                    if (! empty($autoResolution['send_email'])) {
                        $pendingNotify = $autoResolution;
                    }
                } elseif ($autoResolution['queued']) {
                    $this->activity($lead, null, 'lead.distribution_queued', details: [
                        'rule' => $autoResolution['rule_name'],
                        'method' => $autoResolution['method'],
                    ]);
                    // The line moves oldest first: a free rep takes the longest-waiting lead,
                    // which may or may not be this one.
                    $pendingQueue = $distributor->drainFifoQueues($tenantId);
                    if ($pendingQueue !== []) {
                        $lead = $this->leads()->where('lead.id', $id)->firstOrFail();
                    }
                }
            }

            return $lead;
        }, 3);

        if ($pendingQueue !== []) {
            DB::afterCommit(static function () use ($tenantId, $pendingQueue): void {
                foreach ($pendingQueue as $dispatch) {
                    app(LeadDistributor::class)->notifyAssignedMember($tenantId, $dispatch['lead'], $dispatch['resolution']);
                }
            });
        }

        if ($pendingNotify !== null) {
            DB::afterCommit(static function () use ($tenantId, $lead, $pendingNotify): void {
                app(LeadDistributor::class)->notifyAssignedMember($tenantId, $lead, $pendingNotify);
            });
        }

        return $lead;
    }

    /**
     * The client a new enquiry belongs to: the one named by the caller, otherwise the client of
     * the most recent converted enquiry from the same phone or email.
     */
    private function returningClient(?int $clientId, ?string $normPhone, ?string $normEmail): ?object
    {
        $tenantId = $this->context->id();
        $assigneeId = null;
        if ($clientId === null && ($normPhone !== null || $normEmail !== null)) {
            $converted = $this->leads()
                ->join('lead_conversions as conversion', fn ($join) => $join->on('conversion.lead_id', '=', 'lead.id')
                    ->on('conversion.tenant_id', '=', 'lead.tenant_id'))
                ->where(function (Builder $contact) use ($normPhone, $normEmail): void {
                    if ($normPhone !== null) {
                        $contact->orWhereIn('lead.phone_normalized', self::phoneSpellings($normPhone));
                    }
                    if ($normEmail !== null) {
                        $contact->orWhere('lead.email', $normEmail);
                    }
                })
                ->orderByDesc('conversion.id')
                ->first(['conversion.client_id', 'lead.assignee_id']);
            if ($converted !== null) {
                $clientId = (int) $converted->client_id;
                $assigneeId = $converted->assignee_id !== null ? (int) $converted->assignee_id : null;
            } else {
                $clientId = DB::table('clients')->where('tenant_id', $tenantId)
                    ->where(function (Builder $q) use ($normPhone, $normEmail): void {
                        if ($normEmail !== null) {
                            $q->orWhereRaw('LOWER(email) = ?', [$normEmail]);
                        }
                        if ($normPhone !== null) {
                            $q->orWhere('phone', 'like', '%'.addcslashes($normPhone, '%_\\').'%');
                        }
                    })
                    ->orderBy('id')->limit(15)->get(['id', 'email', 'phone'])
                    ->first(fn (object $candidate): bool => ($normEmail !== null && is_string($candidate->email) && Str::lower($candidate->email) === $normEmail)
                        || ($normPhone !== null && self::normalizePhone($candidate->phone ?? null) === $normPhone))?->id;
            }
        }
        if ($clientId === null) {
            return null;
        }
        $client = DB::table('clients')->where('tenant_id', $tenantId)->where('id', $clientId)->first(['id', 'public_id', 'name']);
        if ($client === null) {
            return null;
        }
        if ($assigneeId === null) {
            $assigneeId = DB::table('lead_conversions as conversion')
                ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'conversion.lead_id')->on('lead.tenant_id', '=', 'conversion.tenant_id'))
                ->where('conversion.tenant_id', $tenantId)->where('conversion.client_id', $client->id)
                ->orderByDesc('conversion.id')->value('lead.assignee_id');
        }

        return (object) [
            'client_id' => (int) $client->id, 'public_id' => $client->public_id, 'name' => $client->name,
            'assignee_id' => $this->activeMember($assigneeId === null ? null : (int) $assigneeId),
        ];
    }

    private function activeMember(?int $memberId): ?int
    {
        return $memberId !== null && DB::table('memberships')->where('tenant_id', $this->context->id())
            ->where('id', $memberId)->where('status', 'active')->exists() ? $memberId : null;
    }

    /** Lost, or put into the archive: nobody works on this lead any more. */
    private function isFinished(object $lead): bool
    {
        return $lead->archived_at !== null || $this->statuses()->where('id', $lead->status_id)->value('stage') === 'closed';
    }

    /** The newest lead of this contact that was set to "Won" by hand, with the salesperson who won it. */
    private function wonLead(?string $normPhone, ?string $normEmail): ?object
    {
        $won = collect([
            $normPhone === null ? null : fn (Builder $lead) => $lead->whereIn('lead.phone_normalized', self::phoneSpellings($normPhone)),
            $normEmail === null ? null : fn (Builder $lead) => $lead->where('lead.email', $normEmail),
        ])->filter()->map(fn (\Closure $contact): ?object => $this->leads()->where($contact)
            ->whereExists(fn (Builder $status) => $this->wonStatus($status))
            ->orderByDesc('lead.id')->first(['lead.id', 'lead.public_id', 'lead.name', 'lead.assignee_id']))->filter()->first();
        if ($won !== null) {
            $won->assignee_id = $this->activeMember($won->assignee_id === null ? null : (int) $won->assignee_id);
        }

        return $won;
    }

    /** The status of the lead in the outer query, when it says that the deal was won. */
    private function wonStatus(Builder $status): Builder
    {
        return $status->selectRaw('1')->from('lead_statuses as won')
            ->whereColumn('won.tenant_id', 'lead.tenant_id')->whereColumn('won.id', 'lead.status_id')
            ->where('won.stage', 'closed')->whereRaw(ConvertLead::wonSql('won'));
    }

    private function findDuplicateMatch(?string $normPhone, ?string $normEmail): ?object
    {
        $matching = fn (\Closure $contact): Collection => $this->leads()
            // A converted enquiry is finished business: a new submission starts a new lead instead.
            ->whereNotExists(fn (Builder $converted) => $converted->selectRaw('1')->from('lead_conversions as done')
                ->whereColumn('done.tenant_id', 'lead.tenant_id')->whereColumn('done.lead_id', 'lead.id'))
            // So is a won one whose project is not made yet: it must never go back to the open leads by itself.
            ->whereNotExists(fn (Builder $status) => $this->wonStatus($status))
            ->where($contact)
            ->orderByRaw('lead.archived_at IS NOT NULL ASC, lead.id ASC')
            ->limit(15)
            ->lockForUpdate()
            ->get();
        // One question per index: a single one with OR reads, and locks, every lead of the studio. Only a lead
        // that came in more than once has further phones and emails.
        $candidates = collect([
            $normPhone === null ? null : fn (Builder $lead) => $lead->whereIn('lead.phone_normalized', self::phoneSpellings($normPhone)),
            $normEmail === null ? null : fn (Builder $lead) => $lead->where('lead.email', $normEmail),
            fn (Builder $lead) => $lead->where('lead.submission_count', '>', 1)->where(function (Builder $further) use ($normPhone, $normEmail): void {
                $further->whereRaw('1 = 0');
                if ($normPhone !== null) {
                    $further->orWhere('lead.alternate_phones', 'like', '%'.addcslashes($normPhone, '%_\\').'%');
                }
                if ($normEmail !== null) {
                    $further->orWhereRaw('JSON_CONTAINS(COALESCE(lead.alternate_emails, JSON_ARRAY()), ?)', [json_encode($normEmail, JSON_THROW_ON_ERROR)]);
                }
            }),
        ])->filter()->flatMap($matching)->unique('id')
            ->sortBy(fn (object $lead): array => [$lead->archived_at !== null, $lead->id])->take(15);

        $closed = $candidates->count() < 2 ? collect() : $this->statuses()->where('stage', 'closed')->pluck('id')->flip();

        // An open lead before an archived one; then the lead's own phone, a further phone, its own email, a further
        // email. A phone belongs to one person more surely than an email that a family or an office shares. Of two
        // leads that fit equally well, the one that is still worked on.
        return $candidates
            ->map(static fn (object $lead): array => [$lead, self::contactMatch($lead, $normPhone, $normEmail)])
            ->filter(static fn (array $found): bool => $found[1] !== null)
            ->sortBy(static fn (array $found): array => [$found[0]->archived_at !== null, $found[1], $closed->has($found[0]->status_id), $found[0]->id])
            ->first()[0] ?? null;
    }

    /** How surely a contact is this lead's: 0 its phone, 1 a further phone, 2 its email, 3 a further email, null not at all. */
    private static function contactMatch(object $lead, ?string $normPhone, ?string $normEmail): ?int
    {
        $further = static fn (?string $stored): array => array_filter(json_decode($stored ?? '[]', true) ?: [], 'is_string');
        if ($normPhone !== null) {
            if ($lead->phone_normalized === $normPhone || self::normalizePhone($lead->phone ?? null) === $normPhone) {
                return 0;
            }
            if (in_array($normPhone, array_map(self::normalizePhone(...), $further($lead->alternate_phones ?? null)), true)) {
                return 1;
            }
        }
        if ($normEmail !== null) {
            if (is_string($lead->email) && Str::lower($lead->email) === $normEmail) {
                return 2;
            }
            if (in_array($normEmail, array_map(Str::lower(...), $further($lead->alternate_emails ?? null)), true)) {
                return 3;
            }
        }

        return null;
    }

    /** The name a submission gives, when it is somebody else's than the one on the lead. "Ravi" and "ravi kumar" are one person. */
    private static function otherName(string $onLead, mixed $given): ?string
    {
        $given = is_string($given) ? Str::squish($given) : '';
        $words = static fn (string $name): array => preg_split('/[^\pL\pM\pN]+/u', Str::lower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $theirs = $words($given);
        $ours = $words($onLead);

        return $theirs === [] || array_diff($theirs, $ours) === [] || ($ours !== [] && array_diff($ours, $theirs) === []) ? null : mb_substr($given, 0, 120);
    }

    /**
     * Other people who enquired with this lead's phone or email: a husband and wife, two people of one office.
     *
     * @return list<string>
     */
    public function otherNames(object $lead): array
    {
        if ((int) ($lead->submission_count ?? 1) < 2) {
            return [];
        }

        return $this->history($lead)->where('kind', 'lead.resubmitted')->orderByDesc('id')->limit(50)->pluck('details')
            ->map(static fn (?string $details): mixed => json_decode($details ?? '{}', true)['contact_offered']['name'] ?? null)
            ->filter(static fn (mixed $name): bool => is_string($name) && $name !== '')
            ->unique(static fn (string $name): string => Str::lower($name))->take(5)->values()->all();
    }

    private function mergeDuplicateSubmission(
        object $matched,
        array $details,
        ?string $normPhone,
        ?string $normEmail,
        string $key,
        string $fingerprint,
        ?int $actor,
        bool $publicSubmission = false,
        ?CarbonImmutable $submittedAt = null,
    ): object {
        $now = now();
        $newCount = max(1, (int) ($matched->submission_count ?? 1)) + 1;
        $updates = [
            'submission_count' => $newCount,
            'last_submitted_at' => max((string) $matched->last_submitted_at, ($submittedAt ?? $now)->toDateTimeString()),
            'revision' => (int) $matched->revision + 1,
            'updated_at' => $now,
        ];

        $addedAltEmail = null;
        if ($normEmail !== null) {
            $primaryEmail = is_string($matched->email) && trim($matched->email) !== '' ? Str::lower(trim($matched->email)) : null;
            // Anyone can type a customer's phone number into a public form, so an address offered
            // there is kept as an alternate for staff to review, never as the main contact.
            if ($primaryEmail === null && ! $publicSubmission) {
                $updates['email'] = $normEmail;
            } elseif ($primaryEmail !== $normEmail) {
                $altEmails = array_values(array_filter(
                    json_decode((string) ($matched->alternate_emails ?? '[]'), true) ?: [],
                    fn ($v): bool => is_string($v) && $v !== ''
                ));
                $lowerAlts = array_map(fn (string $e): string => Str::lower($e), $altEmails);
                if (! in_array($normEmail, $lowerAlts, true)) {
                    array_unshift($altEmails, $normEmail);
                    $updates['alternate_emails'] = json_encode($altEmails, JSON_THROW_ON_ERROR);
                    $addedAltEmail = $normEmail;
                }
            }
        }

        $addedAltPhone = null;
        $incomingRawPhone = isset($details['phone']) && is_string($details['phone']) ? trim($details['phone']) : '';
        if ($normPhone !== null && $incomingRawPhone !== '') {
            $primaryNormPhone = $matched->phone_normalized ?: self::normalizePhone($matched->phone ?? null);
            if ($primaryNormPhone === null && ! $publicSubmission) {
                $updates['phone'] = $incomingRawPhone;
                $updates['phone_normalized'] = $normPhone;
            } elseif ($primaryNormPhone !== $normPhone) {
                $altPhones = array_values(array_filter(
                    json_decode((string) ($matched->alternate_phones ?? '[]'), true) ?: [],
                    fn ($v): bool => is_string($v) && $v !== ''
                ));
                $normAlts = array_map(fn (string $p): ?string => self::normalizePhone($p), $altPhones);
                if (! in_array($normPhone, $normAlts, true)) {
                    array_unshift($altPhones, $incomingRawPhone);
                    $updates['alternate_phones'] = json_encode($altPhones, JSON_THROW_ON_ERROR);
                    $addedAltPhone = $incomingRawPhone;
                }
            }
        }

        $wasArchived = ! empty($matched->archived_at);
        $matchedStage = (string) ($this->statuses()->where('id', $matched->status_id)->value('stage') ?? '');
        if ($wasArchived) {
            $updates['archived_at'] = null;
        }
        if ($wasArchived || $matchedStage === 'closed') {
            $reopenStatus = $this->statuses()->where('stage', 'active')->orderBy('position')->first()
                ?? $this->defaultStatus();
            $updates['status_id'] = $reopenStatus->id;
            $updates = $this->reopenedHandling($matched, $now) + $updates;
        }
        $reRouteForLog = null;
        if (! empty($matched->assignee_id)) {
            $assigneeActive = DB::table('memberships as m')
                ->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.tenant_id', $this->context->id())
                ->where('m.id', $matched->assignee_id)
                ->where('m.status', 'active')
                ->where('u.status', 'active')
                ->exists();
            if (! $assigneeActive) {
                $updates['assignee_id'] = null;
                $updates['assigned_at'] = null;
                $reRoute = app(LeadDistributor::class)->resolveForNewLead($this->context->id(), $details);
                if ($reRoute['matched']) {
                    $reRouteForLog = $reRoute;
                    $updates['distribution_rule_id'] = $reRoute['rule_id'];
                    if ($reRoute['assignee_id'] !== null) {
                        $updates['assignee_id'] = $reRoute['assignee_id'];
                        $updates['assigned_at'] = $now;
                        $updates['distribution_queued_at'] = null;
                    } elseif ($reRoute['queued']) {
                        $updates['distribution_queued_at'] = $now;
                    }
                }
            }
        }
        $incomingReq = isset($details['requirements']) && is_string($details['requirements']) ? trim($details['requirements']) : '';
        $existingReq = isset($matched->requirements) && is_string($matched->requirements) ? trim($matched->requirements) : '';
        if ($incomingReq !== '') {
            if ($existingReq === '') {
                $updates['requirements'] = mb_substr($incomingReq, 0, self::REQUIREMENTS_MAX);
            } elseif (mb_strtolower($existingReq) !== mb_strtolower($incomingReq) && ! str_starts_with($existingReq, $incomingReq)) {
                $prevTs = $matched->last_submitted_at ?? $matched->created_at ?? null;
                $prevLabel = ! empty($prevTs)
                    ? CarbonImmutable::parse((string) $prevTs, 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a')
                    : 'earlier';
                $joined = $incomingReq."\n\n--- Previous ({$prevLabel}) ---\n".$existingReq;
                // A form sent again and again must not push out what the client asked for first. The new text is
                // on the lead's timeline in any case.
                if (! $publicSubmission || mb_strlen($joined) <= self::REQUIREMENTS_MAX) {
                    $updates['requirements'] = mb_substr($joined, 0, self::REQUIREMENTS_MAX);
                }
            }
        }
        $matchedSource = LeadSource::tryFrom((string) ($matched->source ?? ''));
        foreach (LeadSource::ATTRIBUTION as $attrCol) {
            if (empty($matched->{$attrCol}) && ! empty($details[$attrCol]) && ($matchedSource === null || $matchedSource->supports($attrCol))) {
                $updates[$attrCol] = $details[$attrCol];
            }
        }
        $incomingIntakeArr = [];
        $offeredWhatsapp = null;
        $offeredIntake = [];
        if (! empty($details['intake']) && is_string($details['intake'])) {
            $incomingIntakeArr = json_decode($details['intake'], true) ?: [];
            // What is on file follows the same rule as the phone and email above: a public form fills in
            // what is missing and can offer something else, but only staff can change it on the lead.
            $mergedIntake = LeadIntake::merge($matched->intake ?? null, $details['intake'], $publicSubmission ? LeadIntake::settledFields($matched->intake ?? null) : []);
            if ($mergedIntake !== null) {
                $updates['intake'] = $mergedIntake;
            }
            if ($publicSubmission) {
                $offeredWhatsapp = $this->whatsappNotOnFile($matched, $incomingIntakeArr['whatsapp'] ?? null);
                $offeredIntake = LeadIntake::offered($matched->intake ?? null, $details['intake']);
            }
        }

        $this->leads()->where('lead.id', $matched->id)->update($updates);

        $meta = array_filter([
            'submission_count' => $newCount,
            'source' => $details['source'] ?? null,
            'source_platform' => $incomingIntakeArr['source_platform'] ?? null,
            'form_name' => $incomingIntakeArr['form_name'] ?? null,
            'site_domain' => $incomingIntakeArr['site_domain'] ?? null,
            'page_url' => $incomingIntakeArr['website_page'] ?? null,
            'landing_page' => $incomingIntakeArr['landing_page'] ?? null,
            'referrer' => $incomingIntakeArr['referrer'] ?? null,
            'utm_source' => $incomingIntakeArr['utm_source'] ?? null,
            'utm_medium' => $incomingIntakeArr['utm_medium'] ?? null,
            'utm_campaign' => $incomingIntakeArr['utm_campaign'] ?? null,
            'alternate_email_saved' => $addedAltEmail,
            'alternate_phone_saved' => $addedAltPhone,
        ], fn ($v): bool => $v !== null && $v !== '');
        // Shown on the lead's timeline so a team member can decide whether to use them.
        $offered = array_filter(['name' => self::otherName((string) $matched->name, $details['name'] ?? null)]
            + ($publicSubmission ? ['phone' => $addedAltPhone, 'email' => $addedAltEmail, 'whatsapp' => $offeredWhatsapp] : []));
        if ($offered !== []) {
            $meta['contact_offered'] = $offered;
        }
        if ($offeredIntake !== []) {
            $meta['intake_offered'] = $offeredIntake;
        }
        $toldLately = $this->history($matched)->where('kind', 'lead.resubmitted')->where('created_at', '>', now()->subMinutes(self::REPEAT_EMAIL_MINUTES))->exists();

        $this->history($matched)->insert([
            'tenant_id' => $this->context->id(),
            'lead_id' => $matched->id,
            'user_id' => $actor,
            'kind' => 'lead.resubmitted',
            'body' => ! empty($details['requirements']) ? (string) $details['requirements'] : null,
            'details' => json_encode($meta, JSON_THROW_ON_ERROR),
            'request_key' => $key,
            'request_fingerprint' => $fingerprint,
            'created_at' => $now,
        ]);

        $merged = $this->leads()->where('lead.id', $matched->id)->firstOrFail();
        $this->linkToOwnClient($merged, $normPhone, $normEmail, $actor);
        // A new owner gets the email about a new lead below. One email in a while is enough, and none for an old form.
        if ($publicSubmission && ! $toldLately && empty($reRouteForLog['assignee_id']) && ! $submittedAt?->lessThan(now()->subDay())) {
            $tenantId = $this->context->id();
            DB::afterCommit(static fn () => app(LeadDistributor::class)->notifyRepeatEnquiry($tenantId, $merged));
        }
        if ($reRouteForLog !== null) {
            $tenantIdForMerge = $this->context->id();
            app(LeadDistributor::class)->recordLog($tenantIdForMerge, (int) $matched->id, $reRouteForLog);
            if ($reRouteForLog['assignee_id'] !== null) {
                $assigneeName = (string) (DB::table('memberships as m')
                    ->join('users as u', 'u.id', '=', 'm.user_id')
                    ->where('m.id', $reRouteForLog['assignee_id'])
                    ->value('u.name') ?? 'Team member');
                $this->activity($merged, null, 'lead.auto_assigned', details: [
                    'rule' => $reRouteForLog['rule_name'],
                    'method' => $reRouteForLog['method'],
                    'assignee' => $assigneeName,
                ]);
                if (! empty($reRouteForLog['send_email'])) {
                    DB::afterCommit(static function () use ($tenantIdForMerge, $merged, $reRouteForLog): void {
                        app(LeadDistributor::class)->notifyAssignedMember($tenantIdForMerge, $merged, $reRouteForLog);
                    });
                }
            } elseif ($reRouteForLog['queued']) {
                $this->activity($merged, null, 'lead.distribution_queued', details: [
                    'rule' => $reRouteForLog['rule_name'],
                    'method' => $reRouteForLog['method'],
                ]);
            }
        }
        $merged->was_deduplicated = true;

        return $merged;
    }

    /**
     * An open lead of somebody who is a client by now belongs to that client, so its project is not put under
     * a second one. A link that a team member has taken off stays off.
     */
    private function linkToOwnClient(object $lead, ?string $normPhone, ?string $normEmail, ?int $actor): void
    {
        if ($lead->client_id !== null || $this->detachedClient($lead) !== null) {
            return;
        }
        $client = $this->returningClient(null, $normPhone, $normEmail);
        if ($client === null) {
            return;
        }
        $this->leads()->where('lead.id', $lead->id)->update(['client_id' => $client->client_id]);
        $lead->client_id = $client->client_id;
        $this->activity($lead, $actor, 'lead.returning_client', details: ['client' => $client->public_id, 'client_name' => $client->name]);
    }

    /**
     * Takes a lead off the client it was linked to by a shared phone or email, before a project is made from it.
     * From then on it is a new person's lead: a conversion makes a new client.
     */
    public function detachClient(string $publicId, int $actor): void
    {
        DB::transaction(function () use ($publicId, $actor): void {
            $lead = $this->clientLinkOf($publicId);
            $client = DB::table('clients')->where('tenant_id', $this->context->id())->where('id', $lead->client_id)->first(['public_id', 'name']);
            if ($client === null) {
                throw new PlanConflict('This lead is not linked to a client.');
            }
            $this->leads()->where('lead.id', $lead->id)->update(['client_id' => null, 'revision' => (int) $lead->revision + 1, 'updated_at' => now()]);
            $this->activity($lead, $actor, 'lead.client_unlinked', details: ['client' => $client->public_id, 'client_name' => $client->name]);
        }, 3);
    }

    /** Puts back the link that was last taken off this lead. */
    public function reattachClient(string $publicId, int $actor): void
    {
        DB::transaction(function () use ($publicId, $actor): void {
            $lead = $this->clientLinkOf($publicId);
            $client = $this->detachedClient($lead);
            if ($client === null) {
                throw new PlanConflict('There is no client to link this lead back to.');
            }
            $this->leads()->where('lead.id', $lead->id)->update(['client_id' => $client->id, 'revision' => (int) $lead->revision + 1, 'updated_at' => now()]);
            $this->activity($lead, $actor, 'lead.returning_client', details: ['client' => $client->public_id, 'client_name' => $client->name]);
        }, 3);
    }

    /** The client this lead was last taken off, while it has none. */
    public function detachedClient(object $lead): ?object
    {
        if (($lead->client_id ?? null) !== null) {
            return null;
        }
        $details = $this->history($lead)->where('kind', 'lead.client_unlinked')->orderByDesc('id')->value('details');
        $publicId = is_string($details) ? (json_decode($details, true)['client'] ?? null) : null;

        return is_string($publicId)
            ? DB::table('clients')->where('tenant_id', $this->context->id())->where('public_id', $publicId)->first(['id', 'public_id', 'name'])
            : null;
    }

    private function clientLinkOf(string $publicId): object
    {
        $lead = $this->find($publicId, lock: true);
        if (DB::table('lead_conversions')->where('tenant_id', $this->context->id())->where('lead_id', $lead->id)->exists()) {
            throw new PlanConflict('A project has already been made from this lead, so its client can no longer be changed.');
        }

        return $lead;
    }

    /** The WhatsApp number a submission gives, when it is not the one already stored on the lead. */
    private function whatsappNotOnFile(object $lead, mixed $given): ?string
    {
        if (! is_string($given) || self::normalizePhone($given) === null) {
            return null;
        }
        $intake = json_decode((string) ($lead->intake ?? ''), true);
        $stored = is_array($intake) && is_string($intake['whatsapp'] ?? null) ? $intake['whatsapp'] : null;

        return self::normalizePhone($stored) === self::normalizePhone($given) ? null : $given;
    }

    public function find(string $publicId, bool $lock = false): object
    {
        $lead = FriendlyUrl::where($this->leads(), $publicId, 'lead');
        if ($lock) {
            $lead->lockForUpdate();
        }

        return $lead->firstOrFail();
    }

    public function findByUrlReference(string $reference): object
    {
        $direct = $this->leads()->where('lead.url_reference', $reference)->first();
        if ($direct !== null) {
            return $direct;
        }

        return FriendlyUrl::where($this->leads(), $reference, 'lead')->firstOrFail();
    }

    /**
     * A short mark that changes whenever a lead of the list comes, goes or is changed. Every open leads page asks
     * for it again and again, so it reads the newest entries of an index and only counts the rest.
     */
    public function changeMark(?int $onlyMemberId): string
    {
        $leads = fn (): Builder => $this->leads()->when($onlyMemberId !== null, fn (Builder $own) => $own->where('lead.assignee_id', $onlyMemberId));
        $latest = $leads()->max('lead.updated_at');
        // Two changes within the same second differ in the revisions of the leads changed in it.
        $mark = $leads()->where('lead.updated_at', $latest)->selectRaw('COUNT(*) AS changed, COALESCE(SUM(lead.revision), 0) AS revisions, COALESCE(MAX(lead.id), 0) AS newest')
            ->selectSub($leads()->selectRaw('COUNT(*)'), 'total')->first();

        return implode(':', [$latest, $mark->changed, $mark->revisions, $mark->newest, $mark->total]);
    }

    public function dashboardTotals(?int $currentMemberId = null, bool $scopeToMember = false): object
    {
        $clock = WorkScheduleClock::current();
        $memberId = (int) ($currentMemberId ?? 0);
        $tenantId = $this->context->id();
        $leads = fn (): Builder => $this->leads()->when($scopeToMember, fn (Builder $own) => $own->where('lead.assignee_id', $memberId));
        // These two start from the few open visits and sent quotations, not from every lead.
        $with = fn (string $table): Builder => $leads()->whereNull('lead.archived_at')
            ->whereIn('lead.id', DB::table($table)->where('tenant_id', $tenantId)
                ->when($table === 'lead_tasks', fn (Builder $visits) => $visits->where('kind', 'site_visit')->where('state', 'open'),
                    fn (Builder $quotes) => $quotes->whereIn('status', ['sent', 'accepted']))->select('lead_id'))
            ->selectRaw('COUNT(*)');
        $closed = 'lead.status_id IN ('.(implode(',', $this->statusIds('closed')) ?: '0').')';
        $new = 'lead.status_id IN ('.(implode(',', $this->statusIds('new')) ?: '0').')';
        [$overdue, $overdueBindings] = self::overdue($tenantId);
        $callbackSnoozed = self::CALLBACK_SNOOZED;

        return $leads()->whereNull('lead.archived_at')->selectRaw("
            COUNT(*) AS total,
            COALESCE(SUM($new), 0) AS new_count,
            COALESCE(SUM(NOT $closed), 0) AS active_count,
            COALESCE(SUM($closed), 0) AS closed_count,
            COALESCE(SUM(CASE WHEN ? > 0 AND lead.assignee_id = ? THEN 1 ELSE 0 END), 0) AS my_count,
            COALESCE(SUM(lead.assignee_id IS NULL AND NOT $closed), 0) AS unassigned_count,
            COALESCE(SUM(lead.callback_at <= ? AND NOT $closed AND NOT ($callbackSnoozed)), 0) AS callback_due,
            COALESCE(SUM(NOT $closed AND $overdue), 0) AS overdue_count
        ", [$memberId, $memberId, $clock->now, $tenantId, $clock->now, ...$overdueBindings])
            ->selectSub($leads()->whereNotNull('lead.archived_at')->selectRaw('COUNT(*)'), 'archived_count')
            ->selectSub($with('lead_tasks'), 'visit_scheduled_count')
            // Without a LIMIT: with one MySQL looks the snoozed calls up again for every lead.
            ->selectSub($with('boq_quotations'), 'proposal_sent_count')->get()->firstOrFail();
    }

    public function change(string $publicId, array $fields, int $actor): void
    {
        $pendingDispatch = null;
        $tenantId = $this->context->id();

        DB::transaction(function () use ($publicId, $fields, $actor, $tenantId, &$pendingDispatch): void {
            $lead = $this->find($publicId, lock: true);
            $this->checkRevision($lead, (int) $fields['revision']);
            $status = $this->statuses()->where('public_id', $fields['status'])->firstOrFail();
            $prior = $this->statuses()->where('id', $lead->status_id)->firstOrFail();
            if (($prior->stage !== 'new' && $status->stage === 'new') || ($prior->stage === 'closed' && $status->stage === 'qualified')) {
                throw new PlanConflict('Select an active status before moving this lead to that stage.');
            }
            $now = now();
            $updates = [
                'status_id' => $status->id, 'callback_at' => $fields['callback_at'] ?? null,
                'revision' => $lead->revision + 1, 'updated_at' => $now,
            ];
            if ($prior->stage === 'closed' && $status->stage !== 'closed') {
                $updates = $this->reopenedHandling($lead, $now) + $updates;
            }
            $previousAssigneeId = ! empty($lead->assignee_id) ? (int) $lead->assignee_id : null;
            $effectiveAssigneeId = $previousAssigneeId;
            if (array_key_exists('assignee_id', $fields)) {
                $updates['assignee_id'] = $fields['assignee_id'];
                $effectiveAssigneeId = ! empty($fields['assignee_id']) ? (int) $fields['assignee_id'] : null;
                if ((int) ($fields['assignee_id'] ?? 0) !== (int) ($lead->assignee_id ?? 0)) {
                    $updates['assigned_at'] = $fields['assignee_id'] !== null ? $now : null;
                    $updates['distribution_queued_at'] = null;
                }
            }
            $this->leads()->where('lead.id', $lead->id)->update($updates);
            $this->handOverOpenWork($lead, $previousAssigneeId, $effectiveAssigneeId, $actor);
            $this->activity($lead, $actor, 'lead.pipeline', details: ['previous_status' => $prior->name, 'status' => $status->name,
                'callback_at' => $fields['callback_at'] ?? null]);
            if ($effectiveAssigneeId !== $previousAssigneeId) {
                // The entry the owner picker writes too: the timeline names the new handler, and their bell says who gave them the lead.
                $this->activity($lead, $actor, 'lead.assigned', details: ['assignee' => $effectiveAssigneeId === null ? 'Unassigned'
                    : (string) DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                        ->where('m.tenant_id', $tenantId)->where('m.id', $effectiveAssigneeId)->value('u.name')]);
            }
            if ((int) $prior->id !== (int) $status->id) {
                app(ConversionOutbox::class)->recordStageTransition(
                    (int) $lead->id,
                    (string) $status->name,
                    (string) $status->stage,
                    (string) $status->public_id,
                );
                if ($status->stage === 'closed' && $prior->stage !== 'closed') {
                    $this->cancelOpenWork($lead, $actor);
                    $updatedLead = clone $lead;
                    $updatedLead->assignee_id = $previousAssigneeId ?? $effectiveAssigneeId;
                    $pendingDispatch = app(LeadDistributor::class)->onLeadStageClosed($tenantId, $updatedLead);
                }
            }
            if ($pendingDispatch === null && $previousAssigneeId !== null && $effectiveAssigneeId !== $previousAssigneeId && $prior->stage !== 'closed') {
                $pendingDispatch = app(LeadDistributor::class)->dispatchNextQueuedLeadForMember($tenantId, $previousAssigneeId);
            }
        }, 3);

        if ($pendingDispatch !== null) {
            DB::afterCommit(static function () use ($tenantId, $pendingDispatch): void {
                app(LeadDistributor::class)->notifyAssignedMember($tenantId, $pendingDispatch['lead'], $pendingDispatch['resolution']);
            });
        }
    }

    public function assign(string $publicId, ?int $membershipId, ?string $assigneeName, int $actor): object
    {
        $pendingDispatch = null;
        $tenantId = $this->context->id();

        $updated = DB::transaction(function () use ($publicId, $membershipId, $assigneeName, $actor, $tenantId, &$pendingDispatch): object {
            $this->lockTenant();
            $lead = $this->find($publicId, lock: true);
            $previousAssigneeId = ! empty($lead->assignee_id) ? (int) $lead->assignee_id : null;
            $now = now();
            $this->leads()->where('lead.id', $lead->id)->update([
                'assignee_id' => $membershipId,
                'assigned_at' => $membershipId !== null ? $now : null,
                'distribution_queued_at' => null,
                'revision' => $lead->revision + 1,
                'updated_at' => $now,
            ]);
            $this->activity($lead, $actor, 'lead.assigned', details: [
                'assignee' => $assigneeName ?? 'Unassigned',
            ]);
            $this->handOverOpenWork($lead, $previousAssigneeId, $membershipId, $actor);
            if ($previousAssigneeId !== null && $previousAssigneeId !== $membershipId) {
                $pendingDispatch = app(LeadDistributor::class)->dispatchNextQueuedLeadForMember($tenantId, $previousAssigneeId);
            }

            return $this->find($publicId);
        }, 3);

        if ($pendingDispatch !== null) {
            DB::afterCommit(static function () use ($tenantId, $pendingDispatch): void {
                app(LeadDistributor::class)->notifyAssignedMember($tenantId, $pendingDispatch['lead'], $pendingDispatch['resolution']);
            });
        }

        return $updated;
    }

    public function history(object $lead): Builder
    {
        return DB::table('lead_activity')->where('tenant_id', $this->context->id())->where('lead_id', $lead->id);
    }

    public function activity(object $lead, ?int $actor, string $kind, ?string $body = null, array $details = []): void
    {
        $this->history($lead)->insert([
            'tenant_id' => $this->context->id(), 'lead_id' => $lead->id, 'user_id' => $actor, 'kind' => $kind, 'body' => $body,
            'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
        // Every way of giving a lead to somebody writes one of these two, after the lead itself; $lead still names the handler before.
        if (in_array($kind, ['lead.assigned', 'lead.auto_assigned'], true)) {
            ChatOwner::followLead($this->context->id(), (int) $lead->id, ($lead->assignee_id ?? null) === null ? null : (int) $lead->assignee_id);
        }
    }

    public function checkRevision(object $lead, int $revision): void
    {
        if ((int) $lead->revision !== $revision) {
            throw new PlanConflict('The lead changed. Reload it before saving.');
        }
    }

    /**
     * Open follow-ups move with the lead to its new owner, so nothing is left on the list of someone
     * who can no longer open the lead. A site visit stays with whoever goes on site.
     */
    private function handOverOpenWork(object $lead, ?int $fromMemberId, ?int $toMemberId, int $actor): void
    {
        if ($fromMemberId === null || $toMemberId === null || $fromMemberId === $toMemberId) {
            return;
        }
        $now = now();
        $open = fn (): Builder => DB::table('lead_tasks')->where('tenant_id', $this->context->id())
            ->where('lead_id', $lead->id)->where('state', 'open');
        // A visit someone else is doing for the old owner is now done for the new owner.
        $open()->where('on_behalf_of_id', $fromMemberId)->where('assignee_id', $toMemberId)
            ->update(['on_behalf_of_id' => null, 'updated_at' => $now]);
        $open()->where('on_behalf_of_id', $fromMemberId)->where('assignee_id', '<>', $fromMemberId)
            ->update(['on_behalf_of_id' => $toMemberId, 'updated_at' => $now]);
        // A visit the old owner goes on themselves (the Owner) is still theirs, now done for the new owner.
        $open()->where('kind', 'site_visit')->where('assignee_id', $fromMemberId)
            ->update(['on_behalf_of_id' => $toMemberId, 'updated_at' => $now]);
        $moved = $open()->where('kind', '<>', 'site_visit')->where('assignee_id', $fromMemberId)
            ->update(['assignee_id' => $toMemberId, 'on_behalf_of_id' => null, 'updated_at' => $now]);
        if ($moved > 0) {
            $this->activity($lead, $actor, 'task.handed_over', details: ['count' => $moved, 'reason' => 'lead_reassigned']);
        }
    }

    /**
     * When a co-worker is suspended or removed, open work they were doing on other people's leads
     * goes back to each lead's owner. Work on their own leads follows the lead when it is reassigned.
     */
    public function returnWorkOfMember(int $membershipId): int
    {
        // Visits are released first: a lead's owner works leads and does not go on site.
        return $this->releaseVisitsOf($membershipId) + DB::table('lead_tasks as task')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'task.lead_id')->on('lead.tenant_id', '=', 'task.tenant_id'))
            ->join('memberships as owner', fn ($join) => $join->on('owner.id', '=', 'lead.assignee_id')->on('owner.tenant_id', '=', 'lead.tenant_id'))
            ->join('users as owner_user', 'owner_user.id', '=', 'owner.user_id')
            ->where('task.tenant_id', $this->context->id())
            ->where('task.assignee_id', $membershipId)
            ->where('task.state', 'open')
            ->where('lead.assignee_id', '<>', $membershipId)
            ->where('owner.status', 'active')
            ->where('owner_user.status', 'active')
            ->update([
                'task.assignee_id' => DB::raw('lead.assignee_id'),
                'task.on_behalf_of_id' => null,
                'task.updated_at' => now(),
            ]);
    }

    /**
     * Open site visits of someone who can no longer go on site return to the Unassigned list, where
     * the Site Visitor Lead picks a new visitor.
     */
    public function releaseVisitsOf(int $membershipId): int
    {
        return DB::table('lead_tasks')->where('tenant_id', $this->context->id())
            ->where('kind', 'site_visit')->where('state', 'open')->where('assignee_id', $membershipId)
            ->update([
                'assignee_id' => null, 'on_behalf_of_id' => null,
                'reassign_requested_by_id' => null, 'reassign_requested_to_id' => null, 'reassign_request_reason' => null,
                'reassign_request_state' => null, 'reassign_requested_at' => null,
                'updated_at' => now(),
            ]);
    }

    /**
     * A reopened lead keeps the time already spent on it. The clock restarts now and both spells are
     * added together when the lead is closed again.
     *
     * @return array<string, mixed>
     */
    private function reopenedHandling(object $lead, \DateTimeInterface $now): array
    {
        return ['completed_at' => null] + (($lead->completed_at ?? null) !== null ? ['handling_resumed_at' => $now] : []);
    }

    /** Closes the lead's open work. A visit that is already under way is left for the visitor to submit. */
    public function cancelOpenWork(object $lead, int $actor): void
    {
        $now = now();
        $cancelled = DB::table('lead_tasks')->where('tenant_id', $this->context->id())
            ->where('lead_id', $lead->id)->where('state', 'open')
            ->where(fn (Builder $work) => $work->where('kind', '<>', 'site_visit')->orWhereNull('visit_started_at'))
            ->update(['state' => 'cancelled', 'finished_at' => $now, 'updated_at' => $now]);
        $this->leads()->where('lead.id', $lead->id)->update(['callback_at' => null]);
        if ($cancelled > 0) {
            $this->activity($lead, $actor, 'task.cancelled', details: ['count' => $cancelled, 'reason' => 'lead_closed']);
        }
    }

    public function setArchived(string $publicId, bool $archive, int $actor): object
    {
        $pendingDispatch = null;
        $tenantId = $this->context->id();

        $updated = DB::transaction(function () use ($publicId, $archive, $actor, $tenantId, &$pendingDispatch): object {
            $this->lockTenant();
            $lead = $this->find($publicId, lock: true);
            $wasArchived = $lead->archived_at !== null;
            if ($wasArchived === $archive) {
                return $lead;
            }
            if (! $archive && ! app(LeadDistributor::class)->canRestoreAssignment($tenantId, $lead)) {
                throw new PlanConflict('The assigned team member has reached their active lead limit. Free a slot before restoring this lead.');
            }
            $this->leads()->where('lead.id', $lead->id)->update([
                'archived_at' => $archive ? now() : null,
                'revision' => (int) $lead->revision + 1,
                'updated_at' => now(),
            ]);
            $this->activity($lead, $actor, $archive ? 'lead.archived' : 'lead.restored');
            if ($archive && ! empty($lead->assignee_id)) {
                $pendingDispatch = app(LeadDistributor::class)->dispatchNextQueuedLeadForMember($tenantId, (int) $lead->assignee_id);
            }

            return $this->find($publicId);
        }, 3);

        if ($pendingDispatch !== null) {
            DB::afterCommit(static function () use ($tenantId, $pendingDispatch): void {
                app(LeadDistributor::class)->notifyAssignedMember($tenantId, $pendingDispatch['lead'], $pendingDispatch['resolution']);
            });
        }

        return $updated;
    }

    public function hasBoq(int $leadId): bool
    {
        $tenantId = $this->context->id();

        return DB::table('boq_templates')->where('tenant_id', $tenantId)->where('lead_id', $leadId)->exists()
            || DB::table('boq_quotations')->where('tenant_id', $tenantId)->where('lead_id', $leadId)->exists()
            || DB::table('projects')->where('tenant_id', $tenantId)->where('lead_id', $leadId)->exists()
            || DB::table('lead_conversions')->where('tenant_id', $tenantId)->where('lead_id', $leadId)->exists();
    }

    public function deleteWithoutBoq(string $publicId): void
    {
        $pendingDispatch = null;
        $tenantId = $this->context->id();

        DB::transaction(function () use ($publicId, $tenantId, &$pendingDispatch): void {
            $this->lockTenant();
            $lead = $this->find($publicId, lock: true);

            if ($this->hasBoq((int) $lead->id)) {
                throw new PlanConflict('This lead already has a BOQ, quotation, or project and cannot be deleted. Archive it instead.');
            }

            // P-01: Release storage quota and schedule disk cleanup after commit for any site visit attachments
            $attachments = DB::table('lead_task_attachments')
                ->where('tenant_id', $tenantId)
                ->where('lead_id', $lead->id)
                ->get(['public_id', 'stored_path']);
            $hasSubscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->exists();
            $pathsToDelete = [];
            if ($attachments->isNotEmpty()) {
                $quota = app(ManageQuota::class);
                foreach ($attachments as $att) {
                    if ($hasSubscription) {
                        $quota->release(QuotaResource::Storage, 'visit-attachment:'.$att->public_id);
                    }
                    if (is_string($att->stored_path) && $att->stored_path !== '') {
                        $pathsToDelete[] = $att->stored_path;
                    }
                }
            }

            DB::table('lead_task_attachments')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->delete();
            DB::table('lead_tasks')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->delete();
            DB::table('lead_activity')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->delete();
            DB::table('lead_questionnaire_shares')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->delete();
            DB::table('lead_form_responses')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->delete();
            DB::table('integration_webhook_receipts')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->update(['lead_id' => null]);
            DB::table('call_logs')->where('tenant_id', $tenantId)->where('lead_id', $lead->id)->update(['lead_id' => null]);

            // P-10: Cancel queued conversion events so deleted leads are never exported to Meta/Google Ads
            DB::table('integration_conversion_deliveries')
                ->where('tenant_id', $tenantId)
                ->where('lead_id', $lead->id)
                ->where('status', 'waiting')
                ->update([
                    'status' => 'skipped',
                    'diagnostics' => 'Lead permanently deleted before delivery.',
                    'lead_id' => null,
                    'updated_at' => now(),
                ]);
            DB::table('integration_conversion_deliveries')
                ->where('tenant_id', $tenantId)
                ->where('lead_id', $lead->id)
                ->update(['lead_id' => null]);

            $previousAssigneeId = ! empty($lead->assignee_id) ? (int) $lead->assignee_id : null;
            DB::table('leads')->where('tenant_id', $tenantId)->where('id', $lead->id)->delete();

            if ($previousAssigneeId !== null) {
                $pendingDispatch = app(LeadDistributor::class)->dispatchNextQueuedLeadForMember($tenantId, $previousAssigneeId);
            }

            VisitFileCleanup::schedule($tenantId, $pathsToDelete);

        }, 3);

        if ($pendingDispatch !== null) {
            DB::afterCommit(static function () use ($tenantId, $pendingDispatch): void {
                app(LeadDistributor::class)->notifyAssignedMember($tenantId, $pendingDispatch['lead'], $pendingDispatch['resolution']);
            });
        }
    }

    public function quickStatus(string $publicId, string $statusPublicId, int $actor): object
    {
        $pendingDispatch = null;
        $tenantId = $this->context->id();

        $updated = DB::transaction(function () use ($publicId, $statusPublicId, $actor, $tenantId, &$pendingDispatch): object {
            $this->lockTenant();
            $lead = $this->find($publicId, lock: true);
            $status = $this->statuses()->where('public_id', $statusPublicId)->firstOrFail();
            $prior = $this->statuses()->where('id', $lead->status_id)->firstOrFail();
            if ((int) $prior->id === (int) $status->id) {
                return $lead;
            }
            if (($prior->stage !== 'new' && $status->stage === 'new') || ($prior->stage === 'closed' && $status->stage === 'qualified')) {
                throw new PlanConflict('Select an active status before moving this lead to that stage.');
            }
            $quickUpdates = [
                'status_id' => $status->id,
                'revision' => (int) $lead->revision + 1,
                'updated_at' => now(),
            ];
            if ($prior->stage === 'closed' && $status->stage !== 'closed') {
                $quickUpdates = $this->reopenedHandling($lead, now()) + $quickUpdates;
            }
            $this->leads()->where('lead.id', $lead->id)->update($quickUpdates);
            $this->activity($lead, $actor, 'lead.pipeline', details: [
                'previous_status' => $prior->name,
                'status' => $status->name,
            ]);
            app(ConversionOutbox::class)->recordStageTransition(
                (int) $lead->id,
                (string) $status->name,
                (string) $status->stage,
                (string) $status->public_id,
            );
            if ($status->stage === 'closed' && $prior->stage !== 'closed') {
                $this->cancelOpenWork($lead, $actor);
                $pendingDispatch = app(LeadDistributor::class)->onLeadStageClosed($tenantId, $lead);
            }

            return $this->find($publicId);
        }, 3);

        if ($pendingDispatch !== null) {
            DB::afterCommit(static function () use ($tenantId, $pendingDispatch): void {
                app(LeadDistributor::class)->notifyAssignedMember($tenantId, $pendingDispatch['lead'], $pendingDispatch['resolution']);
            });
        }

        return $updated;
    }

    /** The built-in open stages in order. Work on a lead only ever moves it forward along these. */
    private const AUTO_STAGES = ['new', 'contacted', 'site_visit_scheduled', 'site_visit_completed', 'qualified'];

    /**
     * Move a lead to the stage its latest work proves: a connected call, a booked or finished site
     * visit, a sent quotation. It never moves a lead back, never touches a closed or archived lead,
     * and leaves a studio's own status alone because somebody picked that by hand.
     */
    public function advanceTo(int $leadId, string $code, ?int $actor): void
    {
        $target = array_search($code, self::AUTO_STAGES, true);
        DB::transaction(function () use ($leadId, $code, $actor, $target): void {
            $lead = $this->leads()->where('lead.id', $leadId)->lockForUpdate()->first();
            if ($lead === null || $lead->archived_at !== null) {
                return;
            }
            $prior = $this->statuses()->where('id', $lead->status_id)->first();
            $current = $prior === null ? false : array_search($prior->code, self::AUTO_STAGES, true);
            $status = $this->statuses()->where('code', $code)->where('stage', '<>', 'closed')->first();
            if ($prior === null || $current === false || $status === null || $current >= $target) {
                return;
            }
            $this->leads()->where('lead.id', $lead->id)->update([
                'status_id' => $status->id, 'revision' => (int) $lead->revision + 1, 'updated_at' => now(),
            ]);
            $this->activity($lead, $actor, 'lead.pipeline', details: [
                'previous_status' => $prior->name, 'status' => $status->name, 'automatic' => true,
            ]);
            app(ConversionOutbox::class)->recordStageTransition((int) $lead->id, (string) $status->name, (string) $status->stage, (string) $status->public_id);
        }, 3);
    }

    /**
     * A cancelled visit takes the lead back from "Site Visit Scheduled" to "Contacted" when no other
     * visit is booked or done. Only that automatic stage is undone: a later stage, a closed lead or a
     * status somebody picked by hand stays as it is.
     */
    public function undoVisitScheduled(int $leadId, ?int $actor): void
    {
        DB::transaction(function () use ($leadId, $actor): void {
            $lead = $this->leads()->where('lead.id', $leadId)->lockForUpdate()->first();
            if ($lead === null || $lead->archived_at !== null) {
                return;
            }
            $prior = $this->statuses()->where('id', $lead->status_id)->first();
            $status = $this->statuses()->where('code', 'contacted')->where('stage', '<>', 'closed')->first();
            $hasOtherVisit = DB::table('lead_tasks')->where('tenant_id', $this->context->id())->where('lead_id', $lead->id)
                ->where('kind', 'site_visit')->whereIn('state', ['open', 'complete'])->exists();
            if ($prior === null || $prior->code !== 'site_visit_scheduled' || $status === null || $hasOtherVisit) {
                return;
            }
            $this->leads()->where('lead.id', $lead->id)->update([
                'status_id' => $status->id, 'revision' => (int) $lead->revision + 1, 'updated_at' => now(),
            ]);
            $this->activity($lead, $actor, 'lead.pipeline', details: [
                'previous_status' => $prior->name, 'status' => $status->name, 'automatic' => true, 'reason' => 'visit_cancelled',
            ]);
        }, 3);
    }

    public function updateProfile(object $lead, array $fields): void
    {
        if (array_key_exists('phone', $fields)) {
            $fields['phone_normalized'] = self::normalizePhone(is_string($fields['phone']) ? $fields['phone'] : null);
        }
        $this->leads()->where('lead.id', $lead->id)->update($fields + ['revision' => $lead->revision + 1, 'updated_at' => now()]);
    }

    public function note(string $leadId, int $actor, string $kind, ?string $body, array $details, string $key): bool
    {
        return DB::transaction(function () use ($leadId, $actor, $kind, $body, $details, $key): bool {
            $this->lockTenant();
            $lead = $this->find($leadId, lock: true);
            $digest = hash('sha256', strtolower($key));
            $fingerprint = hash('sha256', json_encode([$lead->public_id, $kind, $body, $details], JSON_THROW_ON_ERROR));
            $prior = DB::table('lead_activity')->where('tenant_id', $this->context->id())->where('request_key', $digest)->first();
            if ($prior !== null) {
                if (! hash_equals($prior->request_fingerprint, $fingerprint)) {
                    throw new PlanConflict('This note request key is already in use.');
                }

                return false;
            }
            $this->history($lead)->insert([
                'tenant_id' => $this->context->id(), 'lead_id' => $lead->id, 'user_id' => $actor, 'kind' => $kind, 'body' => $body,
                'details' => json_encode($details, JSON_THROW_ON_ERROR), 'request_key' => $digest, 'request_fingerprint' => $fingerprint, 'created_at' => now(),
            ]);

            return true;
        }, 3);
    }

    public function deleteStatus(string $publicId): void
    {
        DB::transaction(function () use ($publicId): void {
            $this->lockTenant();
            $status = $this->statuses()->where('public_id', $publicId)->lockForUpdate()->firstOrFail();
            if ($this->statuses()->count() <= 1) {
                throw new PlanConflict('At least one pipeline status is required.');
            }
            if ($status->code === 'new') {
                throw new PlanConflict('Every new lead starts in this status, so it cannot be removed.');
            }
            if ($this->leads()->where('lead.status_id', $status->id)->exists()) {
                throw new PlanConflict('Reassign existing leads before removing this status.');
            }
            DB::table('lead_statuses')->where('tenant_id', $this->context->id())->where('id', $status->id)->delete();
            $this->stages = [];
        }, 3);
    }

    private function leads(): Builder
    {
        return DB::table('leads as lead')->where('lead.tenant_id', $this->context->id());
    }

    private function lockTenant(): void
    {
        DB::table('tenants')->where('id', $this->context->id())->where('status', 'active')->lockForUpdate()->firstOrFail();
    }

    /** The ad platforms hear of the first stage too. A form filled in long ago is no news any more: Meta takes seven days. */
    private static function reportNewLead(int $tenantId, int $leadId, object $status, ?CarbonImmutable $submittedAt): void
    {
        if ($submittedAt?->lessThan(now()->subDays(6))) {
            return;
        }
        try {
            app(ConversionOutbox::class)->recordStageTransition($leadId, (string) $status->name, (string) $status->stage, (string) $status->public_id, $tenantId, $submittedAt);
        } catch (Throwable $failure) {
            // The lead is saved; a report about it must never undo that.
            report($failure);
        }
    }

    private function defaultStatus(): object
    {
        $first = $this->statuses()->where('code', 'new')->first();
        if ($first === null) {
            // A studio that already has its own statuses only gets the missing starting status back;
            // the full default list is for a brand-new workspace, so deleted defaults stay deleted.
            $hasOwnStatuses = $this->statuses()->exists();
            $defaults = [
                'new' => ['New', 'new'],
                'contacted' => ['Contacted', 'active'],
                'site_visit_scheduled' => ['Site Visit Scheduled', 'active'],
                'site_visit_completed' => ['Site Visit Completed', 'qualified'],
                'qualified' => ['Qualified', 'qualified'],
                'won' => ['Won', 'closed'],
                'lost' => ['Lost', 'closed'],
            ];
            $position = 10;
            if ($hasOwnStatuses) {
                $defaults = ['new' => $defaults['new']];
                $position = (int) ($this->statuses()->min('position') ?? 10) > 1 ? (int) $this->statuses()->min('position') - 1 : 0;
            }
            foreach ($defaults as $code => [$name, $stage]) {
                DB::table('lead_statuses')->insertOrIgnore([
                    'tenant_id' => $this->context->id(), 'public_id' => (string) Str::ulid(), 'code' => $code,
                    'name' => $name, 'stage' => $stage, 'position' => $position,
                ]);
                $position += 10;
            }
            $this->stages = [];
        }

        return $first ?? $this->statuses()->where('code', 'new')->firstOrFail();
    }

    private function applyAttribution(Builder $query, array $filter): void
    {
        foreach (['source', ...LeadSource::ATTRIBUTION] as $field) {
            if (isset($filter[$field])) {
                $query->where('lead.'.$field, $filter[$field]);
            }
        }
    }
}
