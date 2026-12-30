<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\TeamCalls;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** "Log call" of the BOQ team and the site visit team, from the call icon beside their own clients. */
final class TeamCallController
{
    /** The pages the panel opens from: the visits, or anything of the BOQ team. */
    private const PLACES = ['visits', 'boq'];

    public function __construct(private LeadDirectory $leads, private TeamCalls $calls) {}

    public function show(Request $request, string $lead): View
    {
        $from = $request->validate(['from' => ['nullable', Rule::in(self::PLACES)]])['from'] ?? 'boq';
        [$record, $kind] = $this->client($request, $lead, $from);

        return view('workspace.team-calls.form', [
            'lead' => $record,
            'kind' => $kind,
            'from' => $from,
            'calls' => $this->calls->recent($record, $kind),
        ]);
    }

    public function store(Request $request, string $lead): RedirectResponse
    {
        $from = $request->validate(['from' => ['required', Rule::in(self::PLACES)]])['from'];
        [$record, $kind] = $this->client($request, $lead, $from);
        $input = $request->validate([
            'answer' => ['required', 'in:picked,not_picked'],
            'picked_status' => ['required_if:answer,picked', 'nullable', Rule::in(TeamCalls::PICKED[$kind])],
            'not_picked_status' => ['required_if:answer,not_picked', 'nullable', Rule::in(TeamCalls::NOT_PICKED)],
            'remark' => ['nullable', 'string', 'max:2000'],
            'request_key' => ['required', 'uuid'],
        ], [
            'picked_status.required_if' => 'Choose how the call went.',
            'not_picked_status.required_if' => 'Choose why the call was not picked up.',
        ]);
        $picked = $input['answer'] === 'picked';
        $this->calls->log($record, (int) $request->user()->id, $kind, $picked, $input[$picked ? 'picked_status' : 'not_picked_status'], $input['remark'] ?? null, $input['request_key']);

        return redirect()->back(fallback: route('workspace.home'))->with('status', 'Call with '.$record->name.' saved.');
    }

    /** @return array{object, string} the client and the team the member calls for; 404 for anybody else's client */
    private function client(Request $request, string $lead, string $from): array
    {
        $member = $request->attributes->get('membership');
        abort_unless($this->calls->has($member), 403, 'Only the BOQ team and the site visit team log calls here.');
        $record = $this->leads->find($lead);

        return [$record, $this->calls->kindFor($member, $record, $from) ?? abort(404)];
    }
}
