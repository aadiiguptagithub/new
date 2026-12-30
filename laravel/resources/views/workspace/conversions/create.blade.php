@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Confirm client & project', 'description' => 'Convert the accepted quotation into linked client and project records.'])
    <x-card title="{{ $quote['number'] }} · {{ $lead->name }}" description="The enquiry, requirements, BOQ versions and quotation history will stay linked.">
        <form class="stack" method="post" action="{{ route('workspace.conversions.store', $quote['quotation']) }}" data-submit-once>
            @csrf
            <input type="hidden" name="request_key" value="{{ Illuminate\Support\Str::uuid() }}">
            <input type="hidden" name="revision" value="{{ $quote['revision'] }}">
            <input type="hidden" name="lead_revision" value="{{ $lead->revision }}">
            <x-input name="project_name" label="Project name" :value="old('project_name', mb_substr($quote['snapshot']['title'], 0, 120))" maxlength="120" required />
            @php($linkedClient = $linkedClient ?? null)
            <label class="field">Client<select name="client">@if($linkedClient)<option value="{{ $linkedClient->public_id }}" @selected(old('client', $linkedClient->public_id) === $linkedClient->public_id)>{{ $linkedClient->name }} (existing client of this enquiry)</option>@else<option value="">Create client from this enquiry</option>@endif @foreach($clients as $client)@continue($linkedClient && $client->public_id === $linkedClient->public_id)<option value="{{ $client->public_id }}" @selected(old('client') === $client->public_id)>{{ $client->name }}</option>@endforeach</select></label>
            @error('client')<p class="field-error">{{ $message }}</p>@enderror
            @if($linkedClient)
                <p class="muted">This is a repeat enquiry of {{ $linkedClient->name }}. The new project is added under the same client; no second client is created.</p>
            @else
                <p class="muted">A new client uses the enquiry's name and contact details. Linking an existing client keeps that client's profile unchanged.</p>
            @endif
            <div class="row"><x-button primary>Confirm conversion</x-button><a class="button" href="{{ route('workspace.quotations.show', $quote['quotation']) }}">Cancel</a></div>
        </form>
        <details><summary>Find an existing client</summary><form class="row" method="get"><x-input name="search" label="Client name starts with" maxlength="80" :value="request('search')" /><x-button>Search clients</x-button></form><p class="muted">Up to 100 matching company clients are shown.</p></details>
    </x-card>
@endcomponent
