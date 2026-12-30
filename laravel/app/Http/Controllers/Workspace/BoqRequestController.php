<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\BoqRequests;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Identity\Permission;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Whoever handles a lead turns BOQ on once the client said yes (the BOQ team gets the lead), or turns it off again. */
final class BoqRequestController extends Controller
{
    public function __construct(private LeadDirectory $leads, private BoqRequests $requests) {}

    public function store(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'confirmed_via' => ['nullable', Rule::in(array_keys(BoqRequests::CONFIRMED_BY))],
            'remark' => ['nullable', 'string', 'max:2000'],
            'tab' => ['nullable', 'in:overview,commercial'],
            'tenant_id' => ['prohibited'],
        ]);
        $record = $this->handledLead($request, $lead);
        $this->requests->send($record->public_id, $request->user()->id, $data, 'lead_page');

        return $this->done($request, $record, $data['tab'] ?? null, 'BOQ is on. The BOQ team has this lead now.');
    }

    public function cancel(Request $request, string $lead): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'tab' => ['nullable', 'in:overview,commercial'],
            'tenant_id' => ['prohibited'],
        ]);
        $record = $this->handledLead($request, $lead);
        $this->requests->cancel($record->public_id, $request->user()->id, $data['reason']);

        return $this->done($request, $record, $data['tab'] ?? null, 'BOQ is off. The lead is out of the BOQ Builder list.');
    }

    /** The lead, for a member who may work on it: their own lead, or any lead for someone who sees all leads. */
    private function handledLead(Request $request, string $lead): object
    {
        Gate::authorize(Permission::EditLeads->value);
        $record = FriendlyUrl::isRawUlid($lead) ? $this->leads->find($lead) : $this->leads->findByUrlReference($lead);
        if (! Gate::allows(Permission::ViewAllLeads->value)) {
            $memberId = (int) ($request->attributes->get('membership')->membership_id ?? 0);
            abort_unless($memberId > 0 && (int) ($record->assignee_id ?? 0) === $memberId, 403, 'You can only access leads assigned to you.');
        }

        return $record;
    }

    private function done(Request $request, object $lead, ?string $tab, string $notice): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['saved' => true]);
        }
        $reference = $lead->url_reference ?? $lead->public_id;

        return redirect()->route($tab === 'commercial' ? 'workspace.leads.commercial' : 'workspace.leads.show', $reference)->with('status', $notice);
    }
}
