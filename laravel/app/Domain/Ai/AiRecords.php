<?php

namespace App\Domain\Ai;

use App\Domain\Boq\BoqLeadScope;
use App\Domain\Crm\ClientScope;
use App\Domain\Crm\LeadIntake;
use App\Domain\Crm\LeadSource;
use App\Domain\Crm\LeadVisitReport;
use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Support\DisplayTime;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The records of a studio as the assistant reads them: which ones the signed-in member may see (the same rule as on
 * the pages), and what each of them says at this moment. The same words are used to find a record later.
 */
final class AiRecords
{
    /** Kind of record => its number in the index. */
    public const KINDS = ['lead' => 1, 'visit' => 2, 'boq' => 3, 'quote' => 4, 'item' => 5, 'client' => 6, 'project' => 7];

    /** Kinds of record => table and the rows of it that count. */
    private const TABLES = [
        'lead' => ['leads', []], 'visit' => ['lead_tasks', ['kind' => 'site_visit']], 'boq' => ['boq_templates', ['kind' => 'scope']], 'quote' => ['boq_quotations', []],
        'item' => ['boq_catalogue_items', ['status' => 'active']], 'client' => ['clients', []], 'project' => ['projects', []],
    ];

    /** Entries of a lead's timeline that somebody wrote as a text. */
    private const REMARKS = ['lead.conversation', 'lead.call', 'lead.completed', 'lead.boq_transfer'];

    /** What a lead was asked about at the first contact, without the technical marks of the web page. */
    private const INTAKE = ['service', 'property_type', 'property_area', 'budget', 'city', 'company'];

    public function __construct(private TenantContext $context, private BoqLeadScope $makers, private ClientScope $clients, private SiteVisitWorkflow $visits) {}

    /** The records of one kind that exist in this studio and are not archived. */
    public static function existing(int $tenantId, string $kind): Builder
    {
        [$table, $only] = self::TABLES[$kind];
        $records = DB::table($table.' as record')->where('record.tenant_id', $tenantId);
        foreach ($only as $column => $value) {
            $records->where('record.'.$column, $value);
        }
        if ($kind === 'lead') {
            $records->whereNull('record.archived_at');
        } elseif ($kind === 'visit') {
            $records->whereExists(fn (Builder $lead) => $lead->selectRaw('1')->from('leads as of_lead')->whereColumn('of_lead.id', 'record.lead_id')
                ->whereColumn('of_lead.tenant_id', 'record.tenant_id')->whereNull('of_lead.archived_at'));
        }

        return $records;
    }

    /** The records of one kind the signed-in member may read, as on the pages; null when it is none at all. */
    public function visible(string $kind): ?Builder
    {
        $member = request()->attributes->get('membership');
        $memberId = (int) ($member->membership_id ?? 0);
        $tenantId = $this->context->id();
        $sells = Gate::allows(Permission::EditLeads->value);
        $all = Gate::allows(Permission::ViewAllLeads->value);
        $boq = Gate::allows(Permission::EditBoq->value);
        if ($member === null || $memberId <= 0) {
            return null;
        }
        $records = self::existing($tenantId, $kind);
        $own = fn (Builder $lead): Builder => $lead->select('mine.id')->from('leads as mine')->where('mine.tenant_id', $tenantId)
            ->when(! $all, fn (Builder $rows) => $rows->where('mine.assignee_id', $memberId));

        return match ($kind) {
            'lead' => ! $sells ? null : $records->when(! $all, fn (Builder $rows) => $rows->where('record.assignee_id', $memberId)),
            'item' => $boq ? $records : null,
            // As always with the assistant: BOQs and quotations are for the people who make them.
            'boq', 'quote' => $boq ? $this->makers->limit($records, 'record.lead_id') : null,
            'client' => ClientScope::canRead() ? $this->rows($this->clients->limitClients($records, 'record.id')) : null,
            'project' => ClientScope::canRead() ? $this->rows($this->clients->limitProjects($records, 'record.lead_id')) : null,
            'visit' => $this->visibleVisits($records, $member, $memberId, $own, $sells, $boq),
            default => null,
        };
    }

    /**
     * What these records say. With $privacy as the AI may read it; without, every word of it, for the index.
     *
     * @param  list<int>  $ids
     * @return array<int, array{title: string, facts: array<string, string|list<string>>}>
     */
    public function read(int $tenantId, string $kind, array $ids, ?AiPrivacy $privacy = null): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = self::existing($tenantId, $kind)->whereIn('record.id', $ids);
        $found = match ($kind) {
            'lead' => $this->leads($tenantId, $rows, $privacy),
            'visit' => $this->siteVisits($tenantId, $rows, $privacy),
            'boq' => $this->boqs($tenantId, $rows, $privacy),
            'quote' => $this->quotes($rows, $privacy),
            'item' => $this->items($rows),
            'client' => $this->clients($tenantId, $rows, $privacy),
            'project' => $this->projects($rows, $privacy),
            default => [],
        };

        return array_map(fn (array $record): array => ['title' => $record['title'], 'facts' => array_filter($record['facts'], fn (string|array|null $fact): bool => $fact !== null && $fact !== '' && $fact !== [])], $found);
    }

    /**
     * A report is read by whoever assigns visits, by reviewers once it is submitted, by the visitor, and by everybody
     * else who works on the lead once it is approved.
     *
     * @param  \Closure(Builder): Builder  $own
     */
    private function visibleVisits(Builder $records, object $member, int $memberId, \Closure $own, bool $sells, bool $boq): ?Builder
    {
        if ($this->visits->canAssign($member)) {
            return $records;
        }
        $reviews = $this->visits->canReview($member);
        $visits = Gate::allows(Permission::EditSiteVisits->value);
        if (! $reviews && ! $visits && ! $sells && ! $boq) {
            return null;
        }

        return $records->where(function (Builder $rows) use ($reviews, $visits, $memberId, $own, $sells, $boq): void {
            if ($reviews) {
                $rows->orWhereNotNull('record.visit_submitted_at');
            }
            if ($visits) {
                $rows->orWhere('record.assignee_id', $memberId);
            }
            $approved = fn (Builder $visit): Builder => $visit->where('record.state', 'complete')->where('record.visit_review_state', 'approved');
            if ($sells) {
                $rows->orWhere(fn (Builder $visit) => $approved($visit)->whereIn('record.lead_id', $own));
            }
            if ($boq) {
                $rows->orWhere(fn (Builder $visit) => $this->makers->limit($approved($visit)->whereIn('record.lead_id', fn (Builder $lead) => $lead->select('given_lead.id')->from('leads as given_lead')
                    ->where('given_lead.tenant_id', $this->context->id())->whereNotNull('given_lead.boq_transferred_at')), 'record.lead_id'));
            }
        });
    }

    /** @return array<int, array{title: string, facts: array<string, string|list<string>|null>}> */
    private function leads(int $tenantId, Builder $rows, ?AiPrivacy $privacy): array
    {
        $leads = $rows->leftJoin('lead_statuses as status', fn ($join) => $join->on('status.id', '=', 'record.status_id')->on('status.tenant_id', '=', 'record.tenant_id'))
            ->leftJoin('memberships as handler', 'handler.id', '=', 'record.assignee_id')->leftJoin('users as person', 'person.id', '=', 'handler.user_id')
            ->get(['record.id', 'record.name', 'record.phone', 'record.email', 'record.alternate_phones', 'record.alternate_emails', 'record.source', 'record.requirements', 'record.intake', 'record.callback_at',
                'record.closing_notes', 'record.boq_transferred_at', 'record.created_at', 'status.name as status', 'person.name as handler']);
        $ids = $leads->pluck('id')->all();
        // Named, because the database takes all remarks of a large studio instead when it guesses wrong.
        $remarks = $this->latest(DB::table('lead_activity')->forceIndex('lead_activity_tenant_id_lead_id_id_index')->where('tenant_id', $tenantId)->whereIn('lead_id', $ids)->whereIn('kind', self::REMARKS)->where('body', '<>', ''), 6, ['body', 'created_at']);
        $answers = $this->latest(DB::table('lead_form_responses')->where('tenant_id', $tenantId)->whereIn('lead_id', $ids), 2, ['answers', 'version_id']);
        $fields = DB::table('lead_form_versions')->where('tenant_id', $tenantId)->whereIn('id', $answers->flatten(1)->pluck('version_id')->unique())->pluck('fields', 'id');
        $tasks = DB::table('lead_tasks')->where('tenant_id', $tenantId)->whereIn('lead_id', $ids)->where(fn (Builder $task) => $task->where('kind', 'site_visit')->orWhere('state', 'open'))
            ->orderByDesc('starts_at')->get(['lead_id', 'kind', 'state', 'title', 'notes', 'starts_at', 'visit_review_state', 'visit_started_at'])->groupBy('lead_id');

        $records = [];
        foreach ($leads as $lead) {
            $intake = json_decode((string) $lead->intake, true) ?: [];
            $told = [];
            foreach (self::INTAKE as $key) {
                if (is_scalar($intake[$key] ?? null) && (string) $intake[$key] !== '') {
                    $told[LeadIntake::LABELS[$key]] = self::text($intake[$key], 120);
                }
            }
            $contacts = [$lead->phone, $lead->email, ...self::list($lead->alternate_phones), ...self::list($lead->alternate_emails)];
            $work = $tasks->get($lead->id, collect());
            $said = [];
            foreach ($answers->get($lead->id, collect()) as $response) {
                array_push($said, ...$this->answers(json_decode((string) ($fields[$response->version_id] ?? '[]'), true) ?: [], json_decode((string) $response->answers, true) ?: [], $privacy));
            }
            $records[$lead->id] = [
                'title' => $this->title($privacy, (string) $lead->name, [...$contacts, $intake['whatsapp'] ?? null]),
                'facts' => [
                    'Client' => $this->name($privacy, (string) $lead->name),
                    'Contact' => self::lines($contacts, 80, 6),
                    'Status' => self::text($lead->status, 60),
                    'Handled by' => self::text($lead->handler, 80),
                    'Came from' => LeadSource::tryFrom((string) $lead->source)?->label() ?? self::text($lead->source, 24),
                    'Came in' => $this->day($privacy, $lead->created_at),
                    ...$told,
                    'Address' => $privacy === null || $privacy->shared ? self::text($intake['property_address'] ?? null, 200) : null,
                    'Requirement' => $this->said($privacy, $lead->requirements, 400),
                    'Next call' => $this->day($privacy, $lead->callback_at),
                    'Open follow-ups' => $work->where('kind', 'follow_up')->take(3)->map(fn (object $task): string => $this->day($privacy, $task->starts_at, ': ').$this->said($privacy, trim($task->title.' '.$task->notes), 160))->values()->all(),
                    'Site visits' => $privacy === null ? null : $work->where('kind', 'site_visit')->take(3)->map(fn (object $visit): string => DisplayTime::format($visit->starts_at).': '
                        .(LeadVisitReport::isApproved($visit) ? 'Done, the report is approved.' : LeadVisitReport::standing($visit)))->values()->all(),
                    'Given to the BOQ team' => $this->day($privacy, $lead->boq_transferred_at),
                    'Answers of the client' => array_slice($said, 0, 12),
                    'Remarks, newest first' => $remarks->get($lead->id, collect())->map(fn (object $remark): string => $this->day($privacy, $remark->created_at, ': ').$this->said($privacy, $remark->body, 240))->values()->all(),
                    'Closing note' => $this->said($privacy, $lead->closing_notes, 240),
                ],
            ];
        }

        return $records;
    }

    /** @return array<int, array{title: string, facts: array<string, string|list<string>|null>}> */
    private function siteVisits(int $tenantId, Builder $rows, ?AiPrivacy $privacy): array
    {
        $records = [];
        $visits = $rows->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'record.lead_id')->on('lead.tenant_id', '=', 'record.tenant_id'))
            ->leftJoin('memberships as visitor', 'visitor.id', '=', 'record.assignee_id')->leftJoin('users as person', 'person.id', '=', 'visitor.user_id')
            ->get(['record.id', 'record.state', 'record.starts_at', 'record.notes', 'record.location', 'record.visit_review_state', 'record.visit_started_at', 'record.visit_review_remarks', 'record.visit_report', 'lead.name', 'person.name as visitor']);
        foreach ($visits as $visit) {
            $report = json_decode((string) $visit->visit_report, true) ?: [];
            $said = $this->pairs((array) ($report['questions'] ?? []), (array) ($report['answers'] ?? []), $privacy);
            foreach (array_reverse((array) ($report['visitor_questionnaires'] ?? [])) as $form) {
                array_push($said, ...$this->pairs((array) ($form['questions'] ?? []), (array) ($form['answers'] ?? []), $privacy), ...self::lines([$this->said($privacy, $form['remark'] ?? null, 200)], 200));
            }
            $measured = [];
            foreach (array_reverse((array) ($report['visit_measurements'] ?? [])) as $room) {
                $sizes = array_map(fn (mixed $item): string => trim(self::text($item['label'] ?? '', 60).' '.($item['result'] ?? '').' '.($item['result_unit'] ?? '')), array_slice((array) ($room['items'] ?? []), 0, 8));
                $measured[] = $this->said($privacy, ($room['room_title'] ?? 'Room').': '.implode(', ', $sizes), 300);
            }
            $decision = SiteVisitWorkflow::boqDecision($visit);
            $records[$visit->id] = [
                'title' => $this->title($privacy, (string) $visit->name),
                'facts' => [
                    'Client' => $this->name($privacy, (string) $visit->name),
                    'Visit at' => $this->day($privacy, $visit->starts_at),
                    'Visitor' => self::text($visit->visitor, 80),
                    'Where it stands' => $privacy === null ? null : (LeadVisitReport::isApproved($visit) ? 'Done, the report is approved.' : LeadVisitReport::standing($visit)),
                    'Address' => $privacy === null || $privacy->shared ? self::text($visit->location, 200) : null,
                    'Note for the visit' => $this->said($privacy, $visit->notes, 240),
                    'Remarks of the visitor' => self::lines(array_map(fn (mixed $remark): string => $this->said($privacy, $remark, 300), [$report['remarks'] ?? null, ...array_reverse(array_column((array) ($report['visitor_remarks'] ?? []), 'body'))]), 320, 6),
                    'Measurements' => array_slice($measured, 0, 10),
                    'Answers' => array_slice($said, 0, 16),
                    'Does the client want a BOQ' => $decision === null ? null : SiteVisitWorkflow::BOQ_ANSWERS[$decision['answer']].(($decision['reason'] ?? null) === null ? '' : ' ('.$this->said($privacy, $decision['reason'], 160).')'),
                    'Remark of the reviewer' => $this->said($privacy, $visit->visit_review_remarks, 240),
                ],
            ];
        }

        return $records;
    }

    /** @return array<int, array{title: string, facts: array<string, string|list<string>|null>}> */
    private function boqs(int $tenantId, Builder $rows, ?AiPrivacy $privacy): array
    {
        $boqs = $rows->leftJoin('leads as lead', fn ($join) => $join->on('lead.id', '=', 'record.lead_id')->on('lead.tenant_id', '=', 'record.tenant_id'))
            ->get(['record.id', 'record.name', 'record.status', 'record.budget_minor', 'record.description', 'record.property_type', 'record.updated_at', 'lead.name as client']);
        $ids = $boqs->pluck('id')->all();
        $rooms = DB::table('boq_template_groups')->where('tenant_id', $tenantId)->whereIn('template_id', $ids)->orderBy('position')->get(['template_id', 'name'])->groupBy('template_id');
        $lines = DB::table('boq_template_lines as line')
            ->join('boq_catalogue_item_versions as rate', fn ($join) => $join->on('rate.id', '=', 'line.catalogue_version_id')->on('rate.tenant_id', '=', 'line.tenant_id'))
            ->where('line.tenant_id', $tenantId)->whereIn('line.template_id', $ids)->whereNull('line.archived_at')->where('line.included', true)->orderBy('line.position')
            ->get(['line.template_id', 'line.quantity', 'rate.name'])->groupBy('template_id');
        $records = [];
        foreach ($boqs as $boq) {
            $client = $boq->client === null ? null : $this->name($privacy, (string) $boq->client);
            $records[$boq->id] = [
                'title' => trim(self::text($boq->name, 140).' '.($privacy === null ? $boq->client : '')),
                'facts' => [
                    'BOQ' => $this->said($privacy, $boq->name, 140),
                    'Client' => $client,
                    'Status' => self::text($boq->status, 30),
                    'Property' => self::text($boq->property_type, 100),
                    'Target budget' => (int) $boq->budget_minor > 0 ? '₹'.PlanPrice::formatIndian((int) $boq->budget_minor) : null,
                    'Changed' => $this->day($privacy, $boq->updated_at),
                    'Rooms' => self::lines($rooms->get($boq->id, collect())->pluck('name')->unique()->all(), 80, 16),
                    'Items' => $lines->get($boq->id, collect())->take(20)->map(fn (object $line): string => self::text($line->name, 100).', quantity '.self::number($line->quantity))->values()->all(),
                    'Description' => $this->said($privacy, $boq->description, 240),
                ],
            ];
        }

        return $records;
    }

    /** @return array<int, array{title: string, facts: array<string, string|list<string>|null>}> */
    private function quotes(Builder $rows, ?AiPrivacy $privacy): array
    {
        $quotes = $rows->leftJoin('leads as lead', fn ($join) => $join->on('lead.id', '=', 'record.lead_id')->on('lead.tenant_id', '=', 'record.tenant_id'))
            ->get(['record.id', 'record.number', 'record.edition', 'record.status', 'record.is_final', 'record.grand_total_minor', 'record.sent_at', 'record.rejection_reason', 'record.created_at', 'record.snapshot', 'lead.name as client']);
        $records = [];
        foreach ($quotes as $quote) {
            $snapshot = json_decode((string) $quote->snapshot, true) ?: [];
            $client = (string) ($quote->client ?? $snapshot['recipient']['name'] ?? $snapshot['client']['name'] ?? '');
            $lines = [];
            foreach (array_slice((array) ($snapshot['lines'] ?? []), 0, 15) as $line) {
                $total = (int) ($line['amounts']['total_minor'] ?? 0);
                $lines[] = self::text($line['name'] ?? '', 100).', '.self::number($line['quantity'] ?? '').' '.self::text($line['unit'] ?? '', 12).($total > 0 ? ', ₹'.PlanPrice::formatIndian($total) : '');
            }
            $records[$quote->id] = [
                'title' => $this->title($privacy, $client, [$quote->number]),
                'facts' => [
                    'Quotation' => $quote->number.' V'.(int) $quote->edition,
                    'Client' => $client === '' ? null : $this->name($privacy, $client),
                    'Status' => self::text($quote->status, 20).((bool) $quote->is_final ? ' (final)' : ''),
                    'Total' => '₹'.PlanPrice::formatIndian((int) $quote->grand_total_minor),
                    'Made' => $this->day($privacy, $quote->created_at),
                    'Sent' => $privacy !== null && $quote->sent_at === null ? 'Not sent yet' : $this->day($privacy, $quote->sent_at),
                    'Items' => $lines,
                    'Why it was rejected' => $this->said($privacy, $quote->rejection_reason, 240),
                ],
            ];
        }

        return $records;
    }

    /** @return array<int, array{title: string, facts: array<string, string|list<string>|null>}> */
    private function items(Builder $rows): array
    {
        return $rows->join('boq_catalogue_item_versions as rate', fn ($join) => $join->on('rate.id', '=', 'record.current_version_id')->on('rate.tenant_id', '=', 'record.tenant_id'))
            ->leftJoin('boq_categories as category', fn ($join) => $join->on('category.id', '=', 'record.category_id')->on('category.tenant_id', '=', 'record.tenant_id'))
            ->leftJoin('boq_categories as part', fn ($join) => $join->on('part.id', '=', 'record.subcategory_id')->on('part.tenant_id', '=', 'record.tenant_id'))
            ->leftJoin('boq_units as unit', fn ($join) => $join->on('unit.id', '=', 'rate.unit_id')->on('unit.tenant_id', '=', 'rate.tenant_id'))
            ->get(['record.id', 'record.code', 'rate.name', 'rate.specification', 'rate.material_rate_minor', 'rate.labour_rate_minor', 'category.name as category', 'part.name as part', 'unit.code as unit'])
            ->keyBy('id')->map(fn (object $item): array => [
                'title' => self::text($item->name.' '.$item->code, 200),
                'facts' => [
                    'Rate item' => self::text($item->name, 140),
                    'Code' => self::text($item->code, 40),
                    'Category' => self::text(implode(' / ', array_filter([$item->category, $item->part])), 160),
                    'Rate' => '₹'.PlanPrice::formatIndian((int) $item->material_rate_minor + (int) $item->labour_rate_minor).' per '.($item->unit ?? 'unit')
                        .' (material ₹'.PlanPrice::formatIndian((int) $item->material_rate_minor).', labour ₹'.PlanPrice::formatIndian((int) $item->labour_rate_minor).')',
                    'Specification' => self::text($item->specification, 300),
                ],
            ])->all();
    }

    /** @return array<int, array{title: string, facts: array<string, string|list<string>|null>}> */
    private function clients(int $tenantId, Builder $rows, ?AiPrivacy $privacy): array
    {
        $clients = $rows->get(['record.id', 'record.name', 'record.phone', 'record.email', 'record.city', 'record.address', 'record.created_at']);
        $projects = DB::table('projects')->where('tenant_id', $tenantId)->whereIn('client_id', $clients->pluck('id'))->orderByDesc('id')->get(['client_id', 'name', 'status', 'lead_id'])->groupBy('client_id');
        $records = [];
        foreach ($clients as $client) {
            $records[$client->id] = [
                'title' => $this->title($privacy, (string) $client->name, [$client->phone, $client->email]),
                'facts' => [
                    'Client' => $this->name($privacy, (string) $client->name),
                    'Contact' => self::lines([$client->phone, $client->email], 80),
                    'City' => self::text($client->city, 80),
                    'Address' => $privacy === null || $privacy->shared ? self::text($client->address, 200) : null,
                    'Client since' => $this->day($privacy, $client->created_at),
                    'Projects' => $projects->get($client->id, collect())->filter(fn (object $project): bool => $privacy === null || $this->clients->allowsLead($project->lead_id === null ? null : (int) $project->lead_id))
                        ->take(5)->map(fn (object $project): string => $this->said($privacy, $project->name.' ('.$project->status.')', 160))->values()->all(),
                ],
            ];
        }

        return $records;
    }

    /** @return array<int, array{title: string, facts: array<string, string|list<string>|null>}> */
    private function projects(Builder $rows, ?AiPrivacy $privacy): array
    {
        $records = [];
        $projects = $rows->leftJoin('clients as client', fn ($join) => $join->on('client.id', '=', 'record.client_id')->on('client.tenant_id', '=', 'record.tenant_id'))
            ->leftJoin('boq_quotations as quote', fn ($join) => $join->on('quote.id', '=', 'record.quotation_id')->on('quote.tenant_id', '=', 'record.tenant_id'))
            ->get(['record.id', 'record.name', 'record.status', 'record.city', 'record.address', 'record.project_type', 'record.property_type', 'record.created_at', 'client.name as client', 'quote.number']);
        foreach ($projects as $project) {
            $client = $project->client === null ? null : $this->name($privacy, (string) $project->client);
            $records[$project->id] = [
                'title' => trim(self::text($project->name, 120).' '.($privacy === null ? $project->client : '')),
                'facts' => [
                    'Project' => $this->said($privacy, $project->name, 120),
                    'Client' => $client,
                    'Status' => self::text($project->status, 30),
                    'Type' => self::text(implode(', ', array_filter([$project->project_type, $project->property_type])), 160),
                    'City' => self::text($project->city, 80),
                    'Address' => $privacy === null || $privacy->shared ? self::text($project->address, 200) : null,
                    'Quotation' => $privacy === null || Gate::allows(Permission::EditBoq->value) ? self::text($project->number, 40) : null,
                    'Started' => $this->day($privacy, $project->created_at),
                ],
            ];
        }

        return $records;
    }

    /**
     * The newest rows of each lead.
     *
     * @param  list<string>  $columns
     * @return Collection<int, Collection<int, \stdClass>> by lead
     */
    private function latest(Builder $rows, int $each, array $columns): Collection
    {
        $rows->select(['lead_id', ...$columns])->selectRaw('ROW_NUMBER() OVER (PARTITION BY lead_id ORDER BY id DESC) AS place');

        return DB::query()->fromSub($rows, 'entry')->where('place', '<=', $each)->orderBy('place')->get()->groupBy('lead_id');
    }

    /**
     * The answers of a filled form with their questions.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $answers
     * @return list<string>
     */
    private function answers(array $fields, array $answers, ?AiPrivacy $privacy): array
    {
        return $this->pairs(array_column($fields, 'label'), array_map(fn (array $field): mixed => $answers[$field['key'] ?? ''] ?? '', array_filter($fields, fn (array $field): bool => isset($field['label']))), $privacy);
    }

    /**
     * @param  array<int, mixed>  $questions
     * @param  array<int, mixed>  $answers
     * @return list<string>
     */
    private function pairs(array $questions, array $answers, ?AiPrivacy $privacy): array
    {
        $answers = array_values($answers);
        $pairs = [];
        foreach (array_values($questions) as $place => $question) {
            $answer = $answers[$place] ?? '';
            $answer = self::text(is_array($answer) ? implode(', ', array_filter($answer, is_scalar(...))) : $answer, 200);
            if ($answer !== '') {
                // The question itself is on every filled form: it finds nothing.
                $pairs[] = $privacy === null ? $answer : self::text($question, 120).' '.$privacy->mask($privacy->answer((string) $question, $answer), byPerson: true);
            }
        }

        return $pairs;
    }

    /** What a record is called: these words count most when it is looked for. */
    private function title(?AiPrivacy $privacy, string $name, array $more = []): string
    {
        return $privacy === null ? implode(' ', array_filter([$name, ...$more], is_string(...))) : '';
    }

    /** A date is read, never searched: every record has some. */
    private function day(?AiPrivacy $privacy, ?string $at, string $after = ''): string
    {
        return $privacy === null || $at === null ? '' : DisplayTime::format($at).$after;
    }

    /** A text somebody wrote: the first name alone also means the client in it. */
    private function said(?AiPrivacy $privacy, mixed $text, int $max): string
    {
        $text = self::text($text, $max);

        return $privacy === null ? $text : $privacy->mask($text, byPerson: true);
    }

    private function name(?AiPrivacy $privacy, string $name): string
    {
        return $privacy === null ? $name : $privacy->name($name);
    }

    /** @return list<string> */
    private static function lines(array $texts, int $max, int $most = 10): array
    {
        return array_slice(array_values(array_filter(array_map(fn (mixed $text): string => self::text($text, $max), $texts), fn (string $text): bool => $text !== '')), 0, $most);
    }

    private static function text(mixed $text, int $max): string
    {
        return is_scalar($text) ? AiText::clean((string) $text, $max) : '';
    }

    private static function number(mixed $number): string
    {
        return is_numeric($number) ? rtrim(rtrim(number_format((float) $number, 3, '.', ''), '0'), '.') : '';
    }

    /** @return list<mixed> */
    private static function list(?string $json): array
    {
        $list = json_decode((string) $json, true);

        return is_array($list) ? array_values(array_filter($list, is_string(...))) : [];
    }

    private function rows(mixed $query): Builder
    {
        \assert($query instanceof Builder);

        return $query;
    }
}
