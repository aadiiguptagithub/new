<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqLeadScope;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\QuotationBranding;
use App\Domain\Boq\QuotationRemarks;
use App\Domain\Boq\QuotationTemplates;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * A lead's quotation as whoever handles the lead sees it: the document the client received, read-only,
 * and the client's answer to record on it. Drafts stay with the BOQ team and are not shown here.
 */
final class LeadQuotationController extends Controller
{
    public function __construct(private LeadDirectory $leads, private BoqQuotations $quotations) {}

    public function show(Request $request, string $lead, string $quote): View
    {
        [$record, $row] = $this->resolve($request, $lead, $quote);
        $view = $this->quotations->present($row);
        $opens = DB::table('boq_quotation_deliveries')->where('tenant_id', $row->tenant_id)->where('quotation_id', $row->id)
            ->selectRaw('COALESCE(SUM(open_count), 0) AS opens, MAX(last_opened_at) AS last_opened_at')->first();

        return view('workspace.leads.quotation', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'lead' => $record,
            'quote' => $view,
            'snapshot' => $view['snapshot'],
            'templateKey' => QuotationTemplates::normalize($row->template ?? null),
            'opens' => (int) $opens->opens,
            'lastOpenedAt' => $opens->last_opened_at,
            'canDecide' => $this->quotations->mayDecide($request->user(), (int) $record->id),
            'canReopen' => $this->quotations->canReopen($row),
            'leadArchived' => $record->archived_at !== null,
            'decidedBy' => $row->decided_by === null ? null : DB::table('users')->where('id', $row->decided_by)->value('name'),
            'remarks' => app(QuotationRemarks::class)->of((int) $row->id),
            'versions' => $this->quotations->sentToClient((int) $record->id),
            'canOpenBoqSide' => Gate::allows('viewAny', BoqCategory::class) && app(BoqLeadScope::class)->allowsLead((int) $record->id),
        ] + app(QuotationBranding::class)->of($row));
    }

    public function decide(Request $request, string $lead, string $quote, string $operation): JsonResponse|RedirectResponse
    {
        [$record, $row] = $this->resolve($request, $lead, $quote);
        $data = $request->validate([
            'request_key' => ['required', 'uuid'],
            'revision' => ['required', 'integer', 'min:1'],
            'reason' => $operation === 'reject' ? ['required', 'string', 'max:500'] : ['prohibited'],
            'tenant_id' => ['prohibited'], 'status' => ['prohibited'], 'is_final' => ['prohibited'],
        ]);
        $result = $this->quotations->transition($request->user(), $row->public_id, $operation, $data);
        if ($request->expectsJson() || $request->routeIs('workspace.api.*')) {
            return response()->json($result);
        }

        return redirect()->route('workspace.leads.quotation', [$record->url_reference ?? $record->public_id, $row->public_id])->with('status', match ($operation) {
            'accept' => 'Quotation '.$row->number.' marked final.',
            'reject' => 'Rejection recorded on quotation '.$row->number.'.',
            default => 'Quotation '.$row->number.' is open again. Record the client\'s decision on it.',
        });
    }

    /**
     * The lead, for a member who may work on it, and one of its quotations that went to the client.
     *
     * @return array{0: object, 1: object}
     */
    private function resolve(Request $request, string $lead, string $quote): array
    {
        Gate::authorize(Permission::EditLeads->value);
        $record = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        if (! Gate::allows(Permission::ViewAllLeads->value)) {
            $memberId = (int) ($request->attributes->get('membership')->membership_id ?? 0);
            abort_unless($memberId > 0 && (int) ($record->assignee_id ?? 0) === $memberId, 403, 'You can only access leads assigned to you.');
        }
        $row = FriendlyUrl::where(DB::table('boq_quotations')->where('tenant_id', $this->tenantId())->where('lead_id', $record->id), $quote)
            ->whereNotNull('sent_at')->firstOrFail();

        return [$record, $row];
    }

    private function tenantId(): int
    {
        return (int) request()->attributes->get('membership')->tenant_id;
    }
}
