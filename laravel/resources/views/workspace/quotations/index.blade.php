@use('App\Domain\Entitlements\PlanPrice')
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Quotations',
    'description' => 'Quotations for '.$lead->name.' · no client or project is created until conversion.',
    'boqContext' => $boqContext ?? null,
])
    @slot('pageActions')
        @php
            $friendlySource = $source ? \App\Support\FriendlyUrl::ref($source->url_reference ?? null, $source->public_id, $lead->name, $source->name) : null;
        @endphp
        <a class="button" href="{{ route('workspace.quotations.index', ['lead' => 'none']) }}"><x-icon name="back" />All quotations</a>
        <a class="button button-primary" href="{{ $friendlySource ? route('workspace.boq.show', $friendlySource) : route('workspace.boq.index') }}"><x-icon name="layers" />Open BOQ</a>
    @endslot

    @if($source && ($sourceVersions ?? collect())->contains('quotable', true))
        @php
            $newestVersion = $sourceVersions->first();
            $latestVersion = $sourceVersions->firstWhere('quotable', true);
            $latestQuote = ($versionQuotes ?? collect())->get($latestVersion->scope_revision);
            $latestQuoteUrl = $latestQuote ? route('workspace.quotations.show', \App\Support\FriendlyUrl::quote($latestQuote->public_id, $latestQuote->number)) : '';
            $latestNote = 'BOQ V'.$latestVersion->scope_revision.' · '.($latestVersion->reason ?: $source->name).' · '.\App\Support\DisplayTime::format($latestVersion->created_at, 'd M Y, h:i a').'. Quotation uses only this saved version, not the live working draft.';
        @endphp
        <section class="card quotation-version-panel" data-quote-version-panel>
            <form method="post" action="{{ route('workspace.quotations.store') }}" class="quotation-version-bar">
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <label class="field quotation-version-select">
                    <span>Select BOQ version</span>
                    <select name="version" data-quote-version-select>
                        @foreach($sourceVersions as $ver)
                            @php
                                $verQuote = ($versionQuotes ?? collect())->get($ver->scope_revision);
                                $verQuoteUrl = $verQuote ? route('workspace.quotations.show', \App\Support\FriendlyUrl::quote($verQuote->public_id, $verQuote->number)) : '';
                                $verNote = 'BOQ V'.$ver->scope_revision.' · '.($ver->reason ?: $source->name).' · '.\App\Support\DisplayTime::format($ver->created_at, 'd M Y, h:i a').'. Quotation uses only this saved version, not the live working draft.';
                                $verTotal = '₹'.PlanPrice::formatIndian((int) $ver->total_minor);
                            @endphp
                            <option
                                value="{{ $ver->public_id }}"
                                @selected($ver->public_id === $latestVersion->public_id)
                                @disabled(! $ver->quotable)
                                data-items="{{ (int) $ver->item_count }}"
                                data-total="{{ $verTotal }}"
                                data-note="{{ $verNote }}"
                                data-quote-url="{{ $verQuoteUrl }}"
                            >BOQ V{{ $ver->scope_revision }} · {{ $verTotal }}{{ $loop->first ? ' (Latest)' : '' }}{{ $ver->quotable ? '' : ' — no quotation, older than the working BOQ' }}</option>
                        @endforeach
                    </select>
                </label>
                <div class="quotation-version-stat">
                    <small class="muted">Saved items</small>
                    <strong data-quote-version-items>{{ (int) $latestVersion->item_count }}</strong>
                </div>
                <div class="quotation-version-stat">
                    <small class="muted">Quotation value</small>
                    <strong data-quote-version-total>₹{{ PlanPrice::formatIndian((int) $latestVersion->total_minor) }}</strong>
                </div>
                <div class="quotation-version-cta">
                    @if($latestQuoteUrl)
                        <a class="button button-primary" data-quote-preview-link href="{{ $latestQuoteUrl }}">Preview quotation</a>
                    @else
                        <a class="button button-primary" data-quote-preview-link href="{{ route('workspace.boq.show', $friendlySource) }}" hidden>Preview quotation</a>
                    @endif
                    @if($canCreate ?? false)
                        <button type="submit" class="button button-primary" data-quote-prepare-btn @if($latestQuoteUrl) hidden @endif>Preview quotation</button>
                    @endif
                </div>
            </form>
            <p class="quotation-version-note muted" data-quote-version-note>{{ $latestNote }}</p>
            @unless($newestVersion->is_current)
                <p class="quotation-version-note muted">The working BOQ has changed since BOQ V{{ $newestVersion->scope_revision }} was saved. To quote the current figures, <a href="{{ route('workspace.boq.show', $friendlySource) }}">open the BOQ and save a new version</a>.</p>
            @endunless
        </section>
    @elseif($source)
        <section class="card sales-source-panel">
            <div class="sales-identity">
                <span class="sales-avatar"><x-icon name="layers" /></span>
                <div><small class="muted">Source BOQ</small><strong>{{ $source->name }}</strong><small class="muted">{{ $lead->name }}</small></div>
            </div>
            <div class="row">
                <x-badge tone="neutral">Working revision {{ $source->revision }}</x-badge>
                @if($lastVersion)<x-badge tone="success">Published BOQ V{{ $lastVersion }}</x-badge>@endif
                @if($preview)
                    <a class="button button-primary" href="{{ route('workspace.quotations.show', $preview) }}"><x-icon name="file" />Preview quotation</a>
                @else
                    <a class="button button-primary" href="{{ route('workspace.boq.show', $friendlySource) }}">Open BOQ &amp; publish version</a>
                @endif
            </div>
        </section>
    @else
        <section class="card sales-source-panel">
            <div class="sales-identity">
                <span class="sales-avatar"><x-icon name="layers" /></span>
                <div><small class="muted">Selected lead</small><strong>{{ $lead->name }}</strong><small class="muted">No BOQ workspace has been started for this lead yet.</small></div>
            </div>
            @if($canCreate ?? false)
                <form method="post" action="{{ route('workspace.boq.open-lead') }}" data-submit-once>
                    @csrf
                    <input type="hidden" name="lead" value="{{ $lead->url_reference ?? $lead->public_id }}">
                    <x-button primary type="submit"><x-icon name="forward" />Transfer lead &amp; start BOQ</x-button>
                </form>
            @endif
        </section>
    @endif

    <x-kpi-cards :items="[
        ['label' => 'Working BOQ', 'value' => ($workingTotalMinor ?? null) !== null ? '₹'.PlanPrice::formatIndian((int) $workingTotalMinor) : ($source ? 'V'.$source->revision : '—'), 'note' => $source ? $lead->name.' · Rev '.$source->revision : ($lastVersion ? 'Published BOQ V'.$lastVersion : 'No BOQ started'), 'icon' => 'layers'],
        ['label' => 'Final quotation', 'value' => $finalNumber ?? '—', 'note' => $finalNumber ? 'Client approval recorded' : 'Awaiting approval', 'icon' => 'check'],
        ['label' => 'Saved quotations', 'value' => $savedCount, 'note' => 'For '.$lead->name, 'icon' => 'file'],
        ['label' => 'Sent to the client', 'value' => $sentCount, 'note' => $sentCount === 0 ? 'Nothing sent yet' : 'Of the saved quotations', 'icon' => 'send'],
    ]" />

    <section class="card client-directory sales-directory sales-quote-list">
        <div class="table-scroll" role="region" aria-label="Quotations" tabindex="0">
            <table>
                <thead><tr><th>Quotation</th><th>Date</th><th>Total</th><th>Status</th><th>Client opens</th><th>Actions</th></tr></thead>
                <tbody>
                    @forelse($quotes as $quote)
                        @php
                            $friendlyQuote = \App\Support\FriendlyUrl::quote($quote->public_id, $quote->number);
                            $url = route('workspace.quotations.show', $friendlyQuote);
                        @endphp
                        <tr>
                            <th scope="row">
                                <a href="{{ $url }}">{{ $quote->number }}</a>
                                <small>{{ $quote->title ?? 'Interior works quotation' }}@if($quote->recipient) · {{ $quote->recipient }}@endif · V{{ $quote->edition }}</small>
                                @if(isset($quote->source_revision))<small class="quotation-source-tag">Source: BOQ V{{ $quote->source_revision }}</small>@endif
                            </th>
                            <td data-label="Date">{{ \App\Support\DisplayTime::format($quote->created_at, 'd M Y') }}</td>
                            <td data-label="Total"><strong>{{ $quote->total_minor === null ? '—' : '₹'.PlanPrice::formatIndian((int) $quote->total_minor) }}</strong></td>
                            <td data-label="Status"><x-badge :tone="$quote->status === 'accepted' ? 'success' : ($quote->status === 'rejected' ? 'warning' : 'neutral')">{{ ucfirst(str_replace('_', ' ', $quote->status)) }}</x-badge></td>
                            <td data-label="Client opens">
                                <strong>{{ (int) ($quote->open_count ?? 0) }} {{ \Illuminate\Support\Str::plural('open', (int) ($quote->open_count ?? 0)) }}</strong>
                                @if(! empty($quote->last_opened_at))
                                    <small>{{ \Illuminate\Support\Carbon::parse($quote->last_opened_at, 'UTC')->setTimezone('Asia/Kolkata')->format('d M, g:i a') }} IST</small>
                                @endif
                            </td>
                            <td class="quote-row-actions-cell"><div class="row quote-row-actions">
                                <a class="button" href="{{ $url }}"><x-icon name="eye" />View / PDF</a>
                                @if(($canCreate ?? false) && $friendlySource && $quote->status !== 'superseded')
                                    <a class="button" href="{{ route('workspace.boq.show', ['scope' => $friendlySource, 'revise_quote' => $friendlyQuote]) }}"><x-icon name="edit" />Revise (Edit BOQ)</a>
                                @endif
                                @if($quote->status === 'sent' && $canDecide)
                                    <a class="button button-primary" href="{{ route('workspace.quotations.decision', [$friendlyQuote, 'accept']) }}">Mark final</a>
                                    <a class="button" href="{{ route('workspace.quotations.decision', [$friendlyQuote, 'reject']) }}">Reject</a>
                                @endif
                            </div></td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><x-empty-state title="No quotations for {{ $lead->name }} yet">Publish a BOQ version in BOQ Builder, then prepare its quotation.</x-empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="table-footer">{{ $quotes->links() }}</footer>
    </section>
@endcomponent
