<?php

namespace App\Domain\Crm;

use App\Domain\Boq\BoqAccess;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Crm\Models\Client;
use App\Domain\Crm\Models\LeadConversion;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Integrations\ConversionOutbox;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\FriendlyUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ConvertLead
{
    public const NOT_FINAL = 'Only the final quotation becomes a project. Mark the quotation the client agreed to as final first.';

    public const OTHER_CLIENT = 'This enquiry already belongs to a client. Its project is added under that client.';

    /** A closed status that means the deal was won. $alias is the lead_statuses table or alias in the query. */
    public static function wonSql(string $alias = 'lead_statuses'): string
    {
        return "(LOWER({$alias}.code) IN ('won', 'converted', 'deal_won') OR LOWER({$alias}.name) LIKE '%won%' OR LOWER({$alias}.name) LIKE '%convert%')";
    }

    /** The same rule as wonSql(), for a status row already read. */
    public static function isWon(object $status): bool
    {
        $name = mb_strtolower((string) ($status->name ?? ''));

        return in_array(mb_strtolower((string) ($status->code ?? '')), ['won', 'converted', 'deal_won'], true)
            || str_contains($name, 'won') || str_contains($name, 'convert');
    }

    public function __construct(private TenantContext $context, private BoqQuotations $quotations, private LeadDirectory $leads) {}

    public function forLead(int $lead): ?object
    {
        return DB::table('lead_conversions')->where('tenant_id', $this->context->id())->where('lead_id', $lead)->first();
    }

    public function convert(User $actor, string $quotation, array $data): array
    {
        $pendingDispatch = null;
        $tenantId = $this->context->id();

        $result = DB::transaction(function () use ($actor, $quotation, $data, &$pendingDispatch): array {
            app(BoqAccess::class)->lock();
            $current = User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            DB::table('memberships')->where('tenant_id', $this->context->id())->where('user_id', $current->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            Gate::forUser($current)->authorize('create', LeadConversion::class);
            $initial = $this->quotations->find($quotation);
            $payload = $this->quotations->fingerprint([$initial->public_id, (int) $data['revision'], (int) $data['lead_revision'], $data['project_name'], $data['client'] ?? null]);
            $key = hash('sha256', 'conversion:'.strtolower($data['request_key']));
            $requests = DB::table('boq_template_requests')->where('tenant_id', $this->context->id());
            $request = (clone $requests)->where('key_hash', $key)->first();
            if ($request !== null) {
                if (! hash_equals($request->payload_hash, $payload)) {
                    throw new PlanConflict('This conversion request key was used with different data.');
                }

                return json_decode($request->response, true, flags: JSON_THROW_ON_ERROR);
            }
            $lead = DB::table('leads')->where('tenant_id', $this->context->id())->where('id', $initial->lead_id)->lockForUpdate()->firstOrFail();
            $prior = $this->forLead($lead->id);
            if ($prior !== null) {
                if (! hash_equals($prior->payload_hash, $payload)) {
                    throw new PlanConflict('This lead is already converted. Open its original conversion.');
                }
                $result = json_decode($prior->response, true, flags: JSON_THROW_ON_ERROR);
            } else {
                $quote = $this->quotations->query()->where('id', $initial->id)->lockForUpdate()->firstOrFail();
                $scope = DB::table('boq_templates')->where('tenant_id', $this->context->id())->where('id', $quote->template_id)->lockForUpdate()->firstOrFail();
                $status = DB::table('lead_statuses')->where('tenant_id', $this->context->id())->where('id', $lead->status_id)->first(['name', 'code', 'stage']);
                $closed = $status !== null && $status->stage === 'closed';
                if ($lead->archived_at !== null) {
                    throw new PlanConflict('This lead is archived. Restore it before converting it to a client.');
                }
                if ((int) $scope->lead_id !== (int) $lead->id || $scope->kind !== 'scope') {
                    throw new PlanConflict('This quotation was not made from this lead\'s BOQ, so it cannot become a project.');
                }
                // The project is made from the quotation the client agreed to, exactly as it was sent:
                // a later change in the working BOQ does not stand in the way.
                if ($quote->status !== 'accepted' || ! $quote->is_final || $quote->sent_at === null || $quote->finalized_at === null) {
                    throw new PlanConflict(self::NOT_FINAL);
                }
                // The agreed quotation must still be the one that was saved: a changed copy never becomes a project.
                $this->quotations->verifiedSnapshot($quote);
                if ($closed && ! self::isWon($status)) {
                    throw new PlanConflict('This lead is closed as "'.$status->name.'". Move it to an open or Won status before creating the project.');
                }
                if ((int) $quote->revision !== (int) $data['revision'] || (int) $lead->revision !== (int) $data['lead_revision']) {
                    throw new PlanConflict('This lead or its quotation changed while the form was open. Reload the page and try again.');
                }
                [$result, $pendingDispatch] = $this->create($current, $lead, $quote, $data, $payload, $closed);
            }
            $requests->insert(['tenant_id' => $this->context->id(), 'key_hash' => $key, 'payload_hash' => $payload,
                'response' => json_encode($result, JSON_THROW_ON_ERROR), 'created_at' => now()]);

            return $result;
        }, 3);

        if ($pendingDispatch !== null) {
            app(LeadDistributor::class)->notifyAssignedMember($tenantId, $pendingDispatch['lead'], $pendingDispatch['resolution']);
        }

        return $result;
    }

    /** @return array{0: array<string, mixed>, 1: ?array<string, mixed>} */
    private function create(User $actor, object $lead, object $quote, array $data, string $payload, bool $alreadyClosed = false): array
    {
        $tenantId = $this->context->id();
        app(ManageQuota::class)->reserve(QuotaResource::Projects, 'conversion:'.$lead->public_id);
        $client = isset($data['client']) ? FriendlyUrl::where(Client::query(), $data['client'])->lockForUpdate()->firstOrFail() : null;
        // A repeat enquiry already belongs to a client: the new project goes under that client, and under no other.
        if (($lead->client_id ?? null) !== null) {
            if ($client !== null && (int) $client->getKey() !== (int) $lead->client_id) {
                throw new PlanConflict(self::OTHER_CLIENT);
            }
            $client ??= Client::query()->whereKey($lead->client_id)->lockForUpdate()->first();
        }
        if ($client === null) {
            $clientId = DB::table('clients')->insertGetId(['tenant_id' => $tenantId, 'public_id' => (string) Str::ulid(), 'name' => $lead->name,
                'email' => $lead->email, 'phone' => $lead->phone, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            FriendlyUrl::claim('clients', $clientId, $lead->name);
            $client = Client::query()->whereKey($clientId)->firstOrFail();
        }
        $project = (string) Str::ulid();
        $projectId = DB::table('projects')->insertGetId(['tenant_id' => $tenantId, 'public_id' => $project, 'name' => $data['project_name'],
            'lead_id' => $lead->id, 'client_id' => $client->getKey(), 'quotation_id' => $quote->id, 'status' => 'confirmed',
            'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
        FriendlyUrl::claim('projects', $projectId, $client->getAttribute('name'), $data['project_name']);
        $result = ['conversion' => (string) Str::ulid(), 'client' => $client->getAttribute('public_id'), 'project' => $project, 'lead' => $lead->public_id, 'quotation' => $quote->public_id, 'status' => 'confirmed'];
        DB::table('lead_conversions')->insert(['tenant_id' => $tenantId, 'public_id' => $result['conversion'], 'lead_id' => $lead->id,
            'client_id' => $client->getKey(), 'quotation_id' => $quote->id, 'project_id' => $projectId, 'payload_hash' => $payload, 'quotation_hash' => $quote->snapshot_hash,
            'lead_snapshot' => json_encode(['name' => $lead->name, 'email' => $lead->email, 'phone' => $lead->phone, 'requirements' => $lead->requirements, 'revision' => $lead->revision], JSON_THROW_ON_ERROR),
            'response' => json_encode($result, JSON_THROW_ON_ERROR), 'created_by' => $actor->id, 'created_at' => now()]);

        // P-06: Close the converted lead, set revision, and release its FIFS work-queue slot
        $leadUpdates = [
            'revision' => (int) $lead->revision + 1,
            'updated_at' => now(),
        ];
        $leadUpdates['status_id'] = self::wonStatusId($tenantId);
        $intake = is_string($lead->intake ?? null) ? (json_decode($lead->intake, true) ?: []) : [];
        if (empty($intake['budget']) && isset($quote->grand_total_minor) && (int) $quote->grand_total_minor > 0) {
            $intake['budget'] = '₹'.PlanPrice::formatIndian((int) $quote->grand_total_minor);
            $leadUpdates['intake'] = json_encode($intake, JSON_THROW_ON_ERROR);
        }
        DB::table('leads')->where('tenant_id', $tenantId)->where('id', $lead->id)->update($leadUpdates);
        // A lead closed as Won earlier already gave its place in the work queue back.
        $pendingDispatch = $alreadyClosed ? null : app(LeadDistributor::class)->onLeadStageClosed($tenantId, $lead);

        $this->leads->activity($lead, $actor->id, 'lead.converted', details: $result);
        $this->quotations->event($quote->id, 'converted', $actor->id, $result);
        app(ConversionOutbox::class)->recordStageTransition((int) $lead->id, 'Deal Won', 'converted');

        return [$result, $pendingDispatch];
    }

    /**
     * The closed status a converted lead moves to. A workspace that only has "Lost" as its
     * closed status gets a "Won" status, so a converted lead is never reported as lost.
     */
    public static function wonStatusId(int $tenantId): int
    {
        $statuses = DB::table('lead_statuses')->where('tenant_id', $tenantId);
        $won = (clone $statuses)->where('stage', 'closed')
            ->whereRaw(self::wonSql())
            ->orderBy('position')->value('id');
        if ($won !== null) {
            return (int) $won;
        }

        $code = (clone $statuses)->where('code', 'won')->exists() ? 'won_'.Str::lower(Str::random(6)) : 'won';
        $firstClosed = (clone $statuses)->where('stage', 'closed')->min('position');
        $position = $firstClosed !== null ? max(0, (int) $firstClosed - 5) : (int) (clone $statuses)->max('position') + 10;

        return (int) DB::table('lead_statuses')->insertGetId([
            'tenant_id' => $tenantId, 'public_id' => (string) Str::ulid(), 'code' => $code,
            'name' => 'Won', 'stage' => 'closed', 'position' => $position,
        ]);
    }
}
