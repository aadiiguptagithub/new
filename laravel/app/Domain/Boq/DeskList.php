<?php

namespace App\Domain\Boq;

use App\Domain\Crm\BoqRequests;
use App\Domain\Tenancy\TenantContext;
use App\Support\FriendlyUrl;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The lists of BOQ Builder and Quotations: one line for each lead, narrowed by the same filters, with the working BOQ and the
 * quotation that speaks for the lead. The queries take leads with BoqDesk::describe() on them.
 */
final class DeskList
{
    public const NOBODY = 'none';

    /** A lead that Sales put on the list without a request. */
    public const DIRECT = 'direct';

    public function __construct(private TenantContext $context, private BoqDesk $desk) {}

    /** @return array<string, list<mixed>> what the filters of both lists accept */
    public static function rules(): array
    {
        $person = ['nullable', 'string', 'regex:/\A('.self::NOBODY.'|[0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{26})\z/'];

        return ['maker' => $person, 'owner' => $person, 'via' => ['nullable', Rule::in([self::DIRECT, ...array_keys(BoqRequests::VIA_LABELS)])],
            'opened' => ['nullable', Rule::in(['yes', 'no'])], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']];
    }

    /** @param  array<string, mixed>  $filters */
    public function narrow(Builder $leads, array $filters, string $search): Builder
    {
        $filters = array_filter($filters, filled(...));
        $tenantId = $this->context->id();
        $request = static fn (Builder $asked): Builder => $asked->selectRaw('1')->from('lead_boq_requests as asked')->whereColumn('asked.lead_id', 'leads.id')
            ->where('asked.tenant_id', $tenantId)->where('asked.state', 'open');

        return $leads
            ->when($search !== '', function (Builder $rows) use ($search): void {
                $term = '%'.addcslashes($search, '\\%_').'%';
                $rows->where(fn (Builder $matches) => $matches->whereLike('leads.name', $term)->orWhereLike('leads.phone', $term)->orWhereLike('leads.email', $term));
            })
            ->when($filters['maker'] ?? null, fn (Builder $rows, string $maker) => $maker === self::NOBODY ? $rows->whereNull('given.maker_id') : $rows->where('maker.public_id', $maker))
            ->when($filters['owner'] ?? null, fn (Builder $rows, string $owner) => $owner === self::NOBODY ? $rows->whereNull('leads.assignee_id') : $rows
                ->whereIn('leads.assignee_id', DB::table('memberships')->where('tenant_id', $tenantId)->where('public_id', $owner)->select('id')))
            ->when($filters['via'] ?? null, fn (Builder $rows, string $via) => $via === self::DIRECT ? $rows->whereNotExists($request)
                : $rows->whereExists(fn (Builder $asked) => $request($asked)->where('asked.confirmed_via', $via)));
    }

    /** What one line shows: the lead with its contact, who handles it ("holder_name"), and all that BoqDesk::stage() reads. */
    public function lines(Builder $leads): Builder
    {
        return $this->desk->describe($leads->select(['leads.id', 'leads.public_id', 'leads.url_reference', 'leads.name', 'leads.phone', 'leads.email', 'leads.assignee_id',
            'leads.intake->whatsapp as whatsapp', 'leads.boq_transferred_at']))->selectSub($this->desk->boqCount(), 'boq_count')
            ->leftJoin('memberships as holder', fn (JoinClause $join) => $join->on('holder.id', '=', 'leads.assignee_id')->on('holder.tenant_id', '=', 'leads.tenant_id'))
            ->leftJoin('users as holder_account', 'holder_account.id', '=', 'holder.user_id')->addSelect('holder_account.name as holder_name');
    }

    /** Joins the quotation that speaks for the lead, as "shown", to sort and filter by it. */
    public function withQuotation(Builder $leads): Builder
    {
        $current = BoqQuotations::currentFirst(DB::table('boq_quotations as quote')->whereColumn('quote.lead_id', 'leads.id')
            ->where('quote.tenant_id', $this->context->id())->where('quote.status', '<>', 'superseded'), 'quote')->limit(1)->select('quote.id');

        return $leads->leftJoin('boq_quotations as shown', fn (JoinClause $join) => $join->on('shown.tenant_id', '=', 'leads.tenant_id')->where('shown.id', '=', $current));
    }

    /** Keeps the leads whose quotation (withQuotation) the client has opened, or has but never opened. */
    public static function opened(Builder $rows, ?string $opened): Builder
    {
        $delivery = static fn (Builder $sent): Builder => $sent->selectRaw('1')->from('boq_quotation_deliveries as sent')->whereColumn('sent.quotation_id', 'shown.id')
            ->whereColumn('sent.tenant_id', 'shown.tenant_id')->where('sent.open_count', '>', 0);

        return match ($opened) {
            'yes' => $rows->whereExists($delivery),
            'no' => $rows->whereNotNull('shown.sent_at')->whereNotExists($delivery),
            default => $rows,
        };
    }

    /**
     * The choices of the filters: the members who can build BOQs, and those who handle a lead of this list.
     *
     * @return array{maker: array<string, string>, owner: array<string, string>}
     */
    public function people(Builder $leads): array
    {
        $holders = DB::table('memberships as member')->join('users as account', 'account.id', '=', 'member.user_id')->where('member.tenant_id', $this->context->id())
            ->whereIn('member.id', $leads->select('leads.assignee_id'))->orderBy('account.name')->limit(200)->pluck('account.name', 'member.public_id');

        return ['maker' => [self::NOBODY => 'Not assigned'] + $this->desk->makers()->pluck('name', 'public_id')->all(), 'owner' => [self::NOBODY => 'Unassigned'] + $holders->all()];
    }

    /**
     * Adds to every line its address ("ref"), its working BOQ ("boq": name, revision, ref), the quotation that speaks for the lead ("quote") with how
     * often the client opened it, and how many quotations were made ("quotes").
     *
     * @param  Collection<int, \stdClass>  $leads
     */
    public function fill(Collection $leads): void
    {
        $tenantId = $this->context->id();
        $ids = $leads->pluck('id');
        $boqs = DB::table('boq_templates')->where('tenant_id', $tenantId)->where('kind', 'scope')->where('status', 'active')->whereIn('lead_id', $ids)
            ->orderBy('id')->get(['lead_id', 'public_id', 'url_reference', 'name', 'revision'])->keyBy('lead_id');
        $quotes = BoqQuotations::currentFirst(DB::table('boq_quotations as quote')->where('quote.tenant_id', $tenantId)->whereIn('quote.lead_id', $ids), 'quote')
            ->get(['quote.id', 'quote.lead_id', 'quote.public_id', 'quote.number', 'quote.edition', 'quote.status', 'quote.grand_total_minor', 'quote.sent_at', 'quote.created_at'])->groupBy('lead_id');
        $current = $quotes->map(static fn (Collection $made): ?object => $made->firstWhere('status', '<>', 'superseded'));
        $opens = DB::table('boq_quotation_deliveries')->where('tenant_id', $tenantId)->whereIn('quotation_id', $current->filter()->pluck('id'))->groupBy('quotation_id')
            ->selectRaw('quotation_id, COALESCE(SUM(open_count), 0) as times, MAX(last_opened_at) as last_at')->get()->keyBy('quotation_id');
        foreach ($leads as $lead) {
            $boq = $boqs->get($lead->id);
            $quote = $current->get($lead->id);
            $lead->ref = $lead->url_reference ?? $lead->public_id;
            $lead->quotes = $quotes->get($lead->id)?->count() ?? 0;
            $lead->boq = $boq === null ? null : (object) ['name' => $boq->name, 'revision' => (int) $boq->revision, 'ref' => FriendlyUrl::ref($boq->url_reference, $boq->public_id, $lead->name, $boq->name)];
            $lead->quote = $quote === null ? null : (object) ['number' => $quote->number, 'edition' => (int) $quote->edition, 'ref' => FriendlyUrl::quote($quote->public_id, $quote->number),
                'total' => $quote->grand_total_minor === null ? null : (int) $quote->grand_total_minor, 'sent_at' => $quote->sent_at, 'created_at' => $quote->created_at,
                'opens' => (int) ($opens->get($quote->id)->times ?? 0), 'opened_at' => $opens->get($quote->id)->last_at ?? null];
        }
    }
}
