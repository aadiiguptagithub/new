{{-- A lead's quotation for whoever handles the lead: the document the client received, read-only, and the
     client's answer to record. Drafts and BOQ editing stay with the BOQ team. --}}
@use('App\Domain\Boq\BoqQuotations')
@use('App\Domain\Entitlements\PlanPrice')
@use('App\Support\DisplayTime')
@use('App\Support\FriendlyUrl')
@use('Illuminate\Support\Str')
@php
    $leadRef = $lead->url_reference ?? $lead->public_id;
    $status = $quote['status'];
    [$statusLabel, $statusTone] = BoqQuotations::CLIENT_STATUS[$status] ?? [ucfirst(str_replace('_', ' ', $status)), 'neutral'];
    $expired = $quote['expired'] && $status === 'sent';
    $total = '₹'.PlanPrice::formatIndian((int) $snapshot['totals']['grand_total_minor']);
    $decidable = $canDecide && $status === 'sent' && ! $leadArchived;
    $phone = preg_replace('/[^0-9+]/', '', (string) ($lead->phone ?? ''));
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Quotation '.$quote['number'],
    'description' => 'What '.$lead->name.' received. Record the client\'s answer here.'])
    @slot('pageActions')
        <a class="button" href="{{ route('workspace.leads.show', $leadRef) }}"><x-icon name="back" />Back to the lead</a>
        @if($phone !== '')
            <a class="button boq-desk-call" href="tel:{{ $phone }}" aria-label="Call {{ $lead->name }}"><x-icon name="phone" />Call client</a>
        @endif
        @if($canOpenBoqSide)
            <a class="button" href="{{ route('workspace.quotations.show', FriendlyUrl::quote($quote['quotation'], $quote['number'])) }}">Open in BOQ &amp; quotations</a>
        @endif
    @endslot

    <section class="card lead-quotation-answer" aria-labelledby="lead-quotation-answer-title" data-lead-quotation="{{ $status }}">
        <div class="quotation-review-head">
            <h2 id="lead-quotation-answer-title">Client's answer</h2>
            <x-badge :tone="$expired ? 'warning' : $statusTone">{{ $expired ? 'Expired' : $statusLabel }}</x-badge>
        </div>
        <dl class="lead-quotation-facts">
            <div><dt>Client</dt><dd>{{ $lead->name }}</dd></div>
            <div><dt>Total</dt><dd>{{ $total }}</dd></div>
            <div><dt>Sent</dt><dd>{{ DisplayTime::format($quote['sent_at'], 'd M Y, g:i a', true) }}</dd></div>
            @if(filled($snapshot['quote_valid_until'] ?? null))
                <div><dt>Valid until</dt><dd>{{ \Illuminate\Support\Carbon::parse($snapshot['quote_valid_until'])->format('d M Y') }}</dd></div>
            @endif
            <div><dt>Opened by the client</dt><dd data-lead-quotation-opens>{{ $opens === 0 ? 'Not opened yet' : $opens.' '.Str::plural('time', $opens).' · last '.DisplayTime::format($lastOpenedAt, 'd M, g:i a', true) }}</dd></div>
            @if($status === 'accepted')
                <div><dt>Marked final</dt><dd>{{ DisplayTime::format($quote['finalized_at'], 'd M Y, g:i a', true) }}@if($decidedBy) · {{ $decidedBy }}@endif</dd></div>
            @elseif($status === 'rejected')
                <div><dt>Reason</dt><dd>{{ $quote['rejection_reason'] ?: 'No reason was written.' }}@if($decidedBy) · {{ $decidedBy }}@endif</dd></div>
            @endif
        </dl>

        <p class="quotation-review-line" data-lead-quotation-note>
            @if($leadArchived)
                This lead is archived. Restore it before recording the client's answer.
            @elseif($expired)
                This quotation is past its validity date, so it cannot be made final. Ask the BOQ team for a new version.
            @elseif($status === 'sent')
                {{ $canDecide ? 'Call the client and record their answer. A change the client asks for goes to the BOQ team as a new version.' : 'The member who handles this lead records the client\'s answer.' }}
            @elseif($status === 'accepted')
                The client agreed to this quotation. The project is created from it at these rates.
            @elseif($status === 'rejected')
                The client turned this quotation down.
            @elseif($status === 'superseded')
                {{ $canDecide && $canReopen ? 'A newer version replaced this one and was turned down. If the client wants this version after all, open it again.' : 'A newer version replaced this one.' }}
            @else
                This quotation is on its way to the client.
            @endif
        </p>

        @if($decidable || ($canDecide && $canReopen && ! $leadArchived))
            <div class="row quotation-review-actions">
                @if($decidable)
                    @unless($expired)
                        <x-button primary type="button" data-dialog-open="lead-accept-quotation"><x-icon name="check" />Client said yes · mark final</x-button>
                    @endunless
                    <x-button type="button" data-dialog-open="lead-reject-quotation">Client said no</x-button>
                @elseif($canReopen)
                    <form method="post" action="{{ route('workspace.leads.quotation.decide', [$leadRef, $quote['quotation'], 'reopen']) }}" data-submit-once>
                        @csrf
                        <input type="hidden" name="request_key" value="{{ Str::uuid() }}">
                        <input type="hidden" name="revision" value="{{ $quote['revision'] }}">
                        <x-button type="submit">Open this version again</x-button>
                    </form>
                @endif
            </div>
        @endif
    </section>

    @if($versions->count() > 1)
        <section class="card lead-quotation-versions" aria-labelledby="lead-quotation-versions-title">
            <div class="quotation-review-head">
                <h2 id="lead-quotation-versions-title">Versions sent to this client</h2>
                <span class="ld-count-chip">{{ $versions->count() }}</span>
            </div>
            <ul class="lead-quotation-version-list">
                @foreach($versions as $version)
                    @php [$versionLabel, $versionTone] = BoqQuotations::CLIENT_STATUS[$version->status] ?? [ucfirst($version->status), 'neutral']; @endphp
                    <li @class(['lead-quotation-version', 'is-current' => $version->public_id === $quote['quotation']])>
                        <a href="{{ route('workspace.leads.quotation', [$leadRef, FriendlyUrl::quote($version->public_id, $version->number)]) }}"
                            @if($version->public_id === $quote['quotation']) aria-current="page" @endif><strong>{{ $version->number }}</strong></a>
                        <span>₹{{ PlanPrice::formatIndian((int) $version->grand_total_minor) }}</span>
                        <span class="muted">{{ DisplayTime::format($version->sent_at, 'd M Y', true) }}</span>
                        <x-badge :tone="$versionTone">{{ $versionLabel }}</x-badge>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if($remarks->isNotEmpty())
        <section class="card quotation-remarks" aria-labelledby="lead-quotation-remarks-title" data-quotation-remarks-card>
            <div class="quotation-review-head">
                <h2 id="lead-quotation-remarks-title">Client remarks</h2>
                <span class="ld-count-chip">{{ $remarks->count() }}</span>
            </div>
            <p class="quotation-review-line">Written by the client on the private link of this quotation. The BOQ team answers them in the next version.</p>
            <ol class="quotation-remark-list">
                @foreach($remarks as $remark)
                    <li class="quotation-remark-item">
                        <p class="quotation-remark-body">{{ $remark->body }}</p>
                        <small class="quotation-remark-meta">{{ $remark->author_name ?: $lead->name }} · {{ DisplayTime::format($remark->created_at, 'd M Y, g:i a', true) }}</small>
                    </li>
                @endforeach
            </ol>
        </section>
    @endif

    @include('workspace.quotations.workspace-preview', ['statusLabel' => $statusLabel])

    @if($decidable)
        @unless($expired)
            <x-drawer id="lead-accept-quotation" title="Mark this quotation final" description="Only after the client has clearly said yes to this exact quotation.">
                <form class="stack" method="post" action="{{ route('workspace.leads.quotation.decide', [$leadRef, $quote['quotation'], 'accept']) }}" data-submit-once>
                    @csrf
                    <input type="hidden" name="request_key" value="{{ Str::uuid() }}">
                    <input type="hidden" name="revision" value="{{ $quote['revision'] }}">
                    <p>{{ $lead->name }} agreed to quotation <strong>{{ $quote['number'] }}</strong> for <strong>{{ $total }}</strong>. It becomes the final quotation and the project is created from it.</p>
                    <x-button primary type="submit">Mark final</x-button>
                </form>
            </x-drawer>
        @endunless
        <x-drawer id="lead-reject-quotation" title="Client said no" description="Write what the client said, so the team knows why." :initial-open="$errors->has('reason')">
            <form class="stack" method="post" action="{{ route('workspace.leads.quotation.decide', [$leadRef, $quote['quotation'], 'reject']) }}" data-submit-once>
                @csrf
                <input type="hidden" name="request_key" value="{{ Str::uuid() }}">
                <input type="hidden" name="revision" value="{{ $quote['revision'] }}">
                <label class="field" for="lead-reject-reason">Reason / what the client said *
                    <textarea id="lead-reject-reason" name="reason" rows="3" maxlength="500" required placeholder="e.g. Budget is too high, will decide after Diwali">{{ old('reason') }}</textarea>
                </label>
                @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                <x-button primary type="submit">Record rejection</x-button>
            </form>
        </x-drawer>
    @endif
@endcomponent
