@use('App\Domain\Boq\QuotationTemplates')
@use('App\Domain\Entitlements\PlanPrice')
@php
    $snapshot = $quote['snapshot'];
    $selectedTpl = QuotationTemplates::normalize($templateKey ?? null);
    $allTemplates = $quoteTemplates ?? QuotationTemplates::all();
    $statusLabel = ucfirst(str_replace('_', ' ', $quote['status']));
    $statusTone = match ($quote['status']) {
        'accepted' => 'success',
        'sent' => 'neutral',
        'rejected', 'superseded' => 'warning',
        default => 'neutral',
    };
    $quoteTotalFormatted = '₹'.PlanPrice::formatIndian((int) $snapshot['totals']['grand_total_minor']);
    $email = $snapshot['recipient']['email'] ?? null;
    $phone = $snapshot['recipient']['phone'] ?? null;
    $shareWebLink = session('quotation_share_url') ?: ($activeShareUrl ?? null);
    $expired = $quote['expired'] && in_array($quote['status'], ['draft', 'send_queued', 'sent'], true);
    // A draft goes to the client only once approved; whoever runs the BOQ desk approves by sending.
    $cleared = $quote['status'] !== 'draft' || $quote['review']['state'] === 'approved' || $runsDesk;
    $canShare = $canEdit && $cleared && ! $expired && ! ($leadArchived && $quote['status'] === 'draft') && in_array($quote['status'], ['draft', 'sent', 'accepted'], true);
    $hasNewerQuotation = ($latestQuotation ?? null) !== null && $latestQuotation->public_id !== $quote['quotation'];
    $opens = (int) ($totalOpens ?? 0);
    $friendlyQuote = \App\Support\FriendlyUrl::quote($quote['quotation'], $quote['number']);
    $friendlyLatestQuote = $hasNewerQuotation ? \App\Support\FriendlyUrl::quote($latestQuotation->public_id, $latestQuotation->number) : null;
    $friendlySourceBoq = \App\Support\FriendlyUrl::ref($quote['scope_reference'] ?? null, $quote['scope'], $snapshot['recipient']['name'] ?? null, $snapshot['title'] ?? null);
    $reviseBoqUrl = route('workspace.boq.show', ['scope' => $friendlySourceBoq, 'revise_quote' => $friendlyQuote]);
    $directPdfUrl = route('workspace.quotations.pdf-direct', $friendlyQuote);
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Quotation '.$quote['number'], 'description' => 'Saved project document. Commercial values are preserved.'])
    @slot('pageActions')
        <a class="button" href="{{ route('workspace.quotations.index', ['lead' => 'none']) }}"><x-icon name="back" />All quotations</a>
        @if($hasNewerQuotation)
            <a class="button" href="{{ route('workspace.quotations.show', $friendlyLatestQuote) }}"><x-icon name="forward" />Latest: {{ $latestQuotation->number }}</a>
        @endif
    @endslot

    <section class="card sales-quotation-actions" aria-label="Quotation actions">
        <div class="quotation-action-group">
            <div
                class="quotation-template-select-wrap"
                data-quote-template-picker
                @if($canEdit ?? false)
                    data-template-endpoint="{{ route('workspace.quotations.template', $quote['quotation']) }}"
                    data-csrf-token="{{ csrf_token() }}"
                @endif
            >
                <label class="quotation-template-label" for="quotation-template-select">
                    <x-icon name="palette" />
                    <span>PDF design</span>
                </label>
                <select id="quotation-template-select" class="quotation-template-select" data-quote-template-select aria-label="PDF and Web Link design">
                    @foreach($allTemplates as $tplKey => $tplMeta)
                        <option value="{{ $tplKey }}" @selected($selectedTpl === $tplKey)>{{ $tplMeta['name'] }}</option>
                    @endforeach
                </select>
            </div>
            {{-- The colour follows the workspace theme; the pictures are uploaded on the same page. --}}
            @can(\App\Domain\Identity\Permission::ManageCompany->value)
                <a class="button" href="{{ route('workspace.appearance.edit') }}#quotation_banner"><x-icon name="image" />Banner &amp; signature</a>
            @endcan
            @if($canShare && $quote['status'] === 'draft' && $quote['current_source'])
                <form method="post" action="{{ route('workspace.quotations.mark-sent', $quote['quotation']) }}" data-submit-once>
                    @csrf
                    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="channel" value="whatsapp">
                    <x-button primary type="submit"><x-icon name="check" />Mark as sent</x-button>
                </form>
            @endif
            @if($canDecide && $quote['status'] === 'sent')
                @unless($expired || $leadArchived)
                    <x-button primary type="button" data-dialog-open="accept-quotation"><x-icon name="check" />Mark final / accepted</x-button>
                @endunless
                <x-button type="button" data-dialog-open="reject-quotation">Record rejection</x-button>
            @endif
            @if($conversion)
                <a class="button button-primary" href="{{ route('workspace.conversions.show', \App\Support\FriendlyUrl::id($conversion->public_id, $snapshot['recipient']['name'] ?? null)) }}">Open conversion</a>
            @elseif($quote['status'] === 'accepted' && $quote['is_final'])
                @can('create', \App\Domain\Crm\Models\LeadConversion::class)
                    <a class="button button-primary" href="{{ route('workspace.conversions.create.friendly', $friendlyQuote) }}">Convert to client &amp; project</a>
                @endcan
            @endif
            @if($canDecide && $canReopen)
                <form method="post" action="{{ route('workspace.quotations.mutate', [$quote['quotation'], 'reopen']) }}" data-submit-once>
                    @csrf
                    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="revision" value="{{ $quote['revision'] }}">
                    <x-button primary type="submit" title="The client wants this earlier version after all">Reopen this version</x-button>
                </form>
            @endif
        </div>
        <div class="quotation-action-group">
            @if($canEdit)
                <a class="button" href="{{ $reviseBoqUrl }}"><x-icon name="edit" />Revise quotation (Edit BOQ)</a>
            @else
                <a class="button" href="{{ route('workspace.boq.show', $friendlySourceBoq) }}"><x-icon name="layers" />View BOQ</a>
            @endif
        </div>
    </section>

    @if($expired)
        <div class="notice quotation-status-banner">
            <div>
                <strong>Quotation expired</strong>
                <p>Revise the validity date before sending or recording acceptance.</p>
            </div>
        </div>
    @elseif($quote['status'] === 'superseded')
        <div class="notice quotation-status-banner">
            <div>
                <strong>Superseded quotation</strong>
                <p>This version remains historical. Client web links are shared from the latest active quotation revision.</p>
            </div>
            @if($hasNewerQuotation)
                <a class="button button-primary" href="{{ route('workspace.quotations.show', $friendlyLatestQuote) }}">Open latest ({{ $latestQuotation->number }})</a>
            @endif
        </div>
    @elseif(! $quote['current_source'])
        <div class="notice quotation-status-banner">
            <div>
                <strong>BOQ draft updated · Quotation V{{ $quote['edition'] }} is still active</strong>
                <p>Your working BOQ has edits that are not in this quotation. This quotation and its client web link stay active until the next version is approved and sent to the client. The client's decision is recorded on this quotation exactly as it was sent.</p>
            </div>
            @if($canEdit)
                <a class="button button-primary" href="{{ $reviseBoqUrl }}"><x-icon name="edit" />Continue BOQ &amp; prepare next version</a>
            @endif
        </div>
    @endif

    @if($errors->any())<div class="notice" role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif

    @include('workspace.quotations.review-card')

    <div class="sales-quotation-preview">
        <aside class="card sales-quotation-facts" aria-labelledby="quotation-facts-title">
            <div class="quotation-facts-head">
                <span class="quotation-facts-source">Source BOQ: V{{ $sourceRevision }}</span>
                <x-badge :tone="$statusTone">{{ $statusLabel }}</x-badge>
            </div>
            <h2 id="quotation-facts-title">Quotation summary</h2>

            <div class="quotation-kpi-pair">
                <div class="quotation-kpi-box">
                    <small class="quotation-kpi-label">Grand total</small>
                    <strong>{{ $quoteTotalFormatted }}</strong>
                </div>
                <div class="quotation-kpi-box">
                    <small class="quotation-kpi-label">Web link opens</small>
                    <strong>{{ $opens }} {{ \Illuminate\Support\Str::plural('open', $opens) }}</strong>
                    @if($lastOpenedAt ?? null)
                        <span class="quotation-kpi-sub">{{ \App\Support\DisplayTime::format($lastOpenedAt, 'd M, g:i a', true) }}</span>
                    @else
                        <span class="quotation-kpi-sub">Not opened yet</span>
                    @endif
                </div>
            </div>

            <dl class="quotation-facts-list">
                <div><dt>Client</dt><dd>{{ $snapshot['recipient']['name'] }}</dd></div>
                <div><dt>Quotation #</dt><dd>{{ $quote['number'] }} · V{{ $quote['edition'] }}</dd></div>
                <div><dt>Issued on</dt><dd>{{ \Carbon\CarbonImmutable::parse($snapshot['date'])->format('d M Y') }}</dd></div>
            </dl>

            <section class="quotation-weblink-card stack" aria-label="Client web link">
                <div class="quotation-weblink-head">
                    <strong><x-icon name="link" />Client web link</strong>
                    <x-badge :tone="$shareWebLink ? 'success' : 'neutral'">{{ $shareWebLink ? 'Active' : (($pdfOnly ?? false) ? 'Not in plan' : ($canShare ? 'Ready' : 'Inactive')) }}</x-badge>
                </div>

                @if($shareWebLink)
                    <x-input id="quotation-web-link" name="quotation_web_link" label="Trackable web link" :value="$shareWebLink" readonly />
                    <div class="row quotation-facts-actions">
                        <a class="button button-primary" href="{{ str_contains($shareWebLink, '#') ? str_replace('#', '?preview=1#', $shareWebLink) : $shareWebLink }}" target="_blank" rel="noopener noreferrer" title="Opens the client's page without counting it as a client view"><x-icon name="eye" />Open web link</a>
                        <x-button type="button" :data-copy-text="$shareWebLink"><x-icon name="copy" />Copy link</x-button>
                    </div>
                @elseif($pdfOnly ?? false)
                    <p class="quotation-facts-help">Your current plan sends quotations as a PDF only. <a href="{{ route('workspace.account.billing') }}">Upgrade your plan</a> to share a trackable client web link.</p>
                @elseif($canShare)
                    <p class="quotation-facts-help">Create a private web link to open in browser or track client views.</p>
                    <form method="post" action="{{ route('workspace.quotations.delivery', [$quote['quotation'], 'link']) }}" data-submit-once>
                        @csrf
                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                        <input type="hidden" name="revision" value="{{ $quote['revision'] }}">
                        <x-button type="submit"><x-icon name="link" />Create &amp; Enable Web Link</x-button>
                    </form>
                @endif
            </section>

            <section class="quotation-share-stack stack" aria-label="Share and download quotation">
                <strong class="quotation-share-heading">Share &amp; Download</strong>
                <div class="quotation-share-buttons">
                    @if($mayExport)
                        <a class="button button-primary quotation-share-btn" href="{{ $directPdfUrl }}" data-no-soft-nav><x-icon name="download" />Download PDF</a>
                    @else
                        <p class="quotation-facts-help" data-quotation-export-locked>The PDF and the send buttons open once this draft is approved.</p>
                    @endif
                    @if($canShare)
                        <x-button type="button" class="quotation-share-btn" data-dialog-open="share-email-drawer"><x-icon name="mail" />Send via Email</x-button>
                        @if($canWhatsapp ?? true)
                            <x-button type="button" class="quotation-share-btn client-whatsapp" data-dialog-open="share-whatsapp-drawer"><x-icon name="whatsapp" />Send on WhatsApp</x-button>
                        @else
                            <a class="button quotation-share-btn" href="{{ route('workspace.account.billing') }}" title="Sending on WhatsApp is not part of your current plan"><x-icon name="whatsapp" />WhatsApp — upgrade plan</a>
                        @endif
                    @endif
                </div>
            </section>
        </aside>

        @include('workspace.quotations.workspace-preview')
    </div>

    <div class="sales-detail-columns">
        <x-card id="quote-delivery" title="Delivery & open tracking" description="Every shared web link and downloaded PDF is recorded here with live client open counts." class="client-directory">
            @if($deliveries->isEmpty())
                <div class="quote-delivery-empty">
                    <div class="quote-delivery-empty-icon" aria-hidden="true"><x-icon name="file" /></div>
                    <div class="quote-delivery-empty-copy">
                        <strong>No deliveries recorded yet</strong>
                        <p class="muted">{{ $canShare ? 'Use Download PDF, Send via Email, or Send on WhatsApp in the summary panel above.' : ($quote['status'] === 'draft' ? 'Nothing has gone to the client yet. A draft is sent once it is approved.' : 'Nothing was recorded for this quotation.') }}</p>
                    </div>
                </div>
            @else
                <div class="table-scroll">
                    <table>
                        <thead><tr><th>Channel / created</th><th>Status</th><th>Client opens</th><th>Actions</th></tr></thead>
                        <tbody>
                            @foreach($deliveries as $delivery)
                                <tr>
                                    <th scope="row">
                                        <strong>{{ strtoupper($delivery->mode) }}</strong>
                                        <small>{{ \App\Support\DisplayTime::format($delivery->created_at, 'd M Y, g:i a', true) }}</small>
                                    </th>
                                    <td>
                                        <x-badge :tone="$delivery->revoked_at ? 'warning' : ($delivery->status === 'accepted' || $delivery->status === 'ready' ? 'success' : 'neutral')">{{ $delivery->revoked_at ? 'Revoked' : ucfirst(str_replace('_', ' ', $delivery->status)) }}</x-badge>
                                        @if($delivery->failure_code)<small>{{ str_replace('_', ' ', $delivery->failure_code) }}</small>@endif
                                    </td>
                                    <td>
                                        @if(in_array($delivery->mode, ['email', 'link'], true))
                                            <strong>{{ (int) ($delivery->open_count ?? 0) }}</strong>
                                            @if($delivery->last_opened_at)<small>{{ \App\Support\DisplayTime::format($delivery->last_opened_at, 'd M, g:i a', true) }}</small>@endif
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td>
                                        <div class="row">
                                            @if($delivery->pdf_hash && $mayExport)<a class="button" href="{{ route('workspace.quotations.download', [$friendlyQuote, \App\Support\FriendlyUrl::id($delivery->public_id, $quote['number'])]) }}" data-no-soft-nav><x-icon name="download" />PDF</a>@endif
                                            @if($canEdit && in_array($delivery->mode, ['email', 'link'], true) && !$delivery->revoked_at)
                                                <form method="post" action="{{ route('workspace.quotations.revoke', [$quote['quotation'], $delivery->public_id]) }}" data-submit-once>@csrf<x-button>Revoke</x-button></form>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>

        <x-card title="Quotation history" description="Audit log of every status change, share, and client decision.">
            @if($quote['rejection_reason'])
                <div class="notice"><strong>Rejection note:</strong> {{ $quote['rejection_reason'] }}</div>
            @endif
            <ol class="quotation-history-list">
                @foreach($history as $entry)
                    <li>
                        <strong>{{ ucfirst(str_replace('_', ' ', $entry->kind)) }}</strong>
                        <time>{{ \App\Support\DisplayTime::format($entry->created_at, 'd M Y · g:i a', true) }}</time>
                    </li>
                @endforeach
            </ol>
        </x-card>
    </div>

    @if($canShare)
        <x-drawer id="share-email-drawer" title="Send quotation via Email" :description="($pdfOnly ?? false) ? 'The A4 PDF is attached to the email. Email is sent only when you click Send Email.' : 'Choose whether to send the trackable Web Link, A4 PDF attachment, or both. Email is sent only when you click Send Email.'" class="sales-form-drawer">
            <form id="share-email-form" class="stack" method="post" action="{{ route('workspace.quotations.share', $quote['quotation']) }}" data-submit-once>
                @csrf
                <input type="hidden" name="channel" value="email">
                <x-input name="recipient_email" type="email" label="Client email address *" :value="old('recipient_email', $email ?? '')" required maxlength="254" placeholder="client@example.com" />

                <fieldset class="quotation-format-fieldset">
                    <legend>What to include in email *</legend>
                    <div class="quotation-format-options">
                        @unless($pdfOnly ?? false)
                        <label class="quotation-format-choice">
                            <input type="radio" name="include" value="both" checked>
                            <span class="quotation-format-copy"><strong class="quotation-format-title">Both (Web link + PDF)</strong><small class="muted">Attaches A4 PDF and includes live-tracked online web link</small></span>
                        </label>
                        <label class="quotation-format-choice">
                            <input type="radio" name="include" value="weblink">
                            <span class="quotation-format-copy"><strong class="quotation-format-title">Web link only</strong><small class="muted">Sends trackable online quotation link (tracks every client open)</small></span>
                        </label>
                        @endunless
                        <label class="quotation-format-choice">
                            <input type="radio" name="include" value="pdf" @checked($pdfOnly ?? false)>
                            <span class="quotation-format-copy"><strong class="quotation-format-title">PDF attachment only</strong><small class="muted">Attaches A4 PDF in the selected design without a web link</small></span>
                        </label>
                    </div>
                </fieldset>

                <label class="field" for="share-email-message">Message to client (optional)
                    <textarea id="share-email-message" name="message" rows="3" maxlength="1200" placeholder="Hi {{ $snapshot['recipient']['name'] }}, please find your interior quotation for {{ $snapshot['title'] }}.">Hi {{ $snapshot['recipient']['name'] }}, please find your interior quotation for {{ $snapshot['title'] }}.</textarea>
                </label>
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary type="submit" form="share-email-form"><x-icon name="mail" />Send Email</x-button>
            </x-slot:footer>
        </x-drawer>

        <x-drawer id="share-whatsapp-drawer" title="Send quotation on WhatsApp" description="Opens WhatsApp chat with your prepared proposal. The quotation is marked as sent as soon as the chat opens." class="sales-form-drawer">
            <form id="share-whatsapp-form" class="stack" method="post" action="{{ route('workspace.quotations.share', $quote['quotation']) }}" data-whatsapp-share-form>
                @csrf
                <input type="hidden" name="channel" value="whatsapp">
                <x-input name="phone" type="tel" label="Client WhatsApp number" :value="old('phone', $phone ?? '')" maxlength="32" placeholder="+91 98765 43210" />

                <fieldset class="quotation-format-fieldset">
                    <legend>What to send on WhatsApp *</legend>
                    <div class="quotation-format-options">
                        @unless($pdfOnly ?? false)
                        <label class="quotation-format-choice">
                            <input type="radio" name="include" value="both" checked>
                            <span class="quotation-format-copy"><strong class="quotation-format-title">Both (Web link + PDF)</strong><small class="muted">Includes live-tracked Web Link + direct PDF download &amp; saves PDF file</small></span>
                        </label>
                        <label class="quotation-format-choice">
                            <input type="radio" name="include" value="weblink">
                            <span class="quotation-format-copy"><strong class="quotation-format-title">Web link only</strong><small class="muted">Sends trackable online quotation Web Link (tracks client opens)</small></span>
                        </label>
                        @endunless
                        <label class="quotation-format-choice">
                            <input type="radio" name="include" value="pdf" @checked($pdfOnly ?? false)>
                            <span class="quotation-format-copy"><strong class="quotation-format-title">PDF only</strong><small class="muted">Downloads A4 PDF to attach &amp; includes direct signed PDF link</small></span>
                        </label>
                    </div>
                </fieldset>

                <label class="field" for="share-whatsapp-message">Message to client (optional)
                    <textarea id="share-whatsapp-message" name="message" rows="3" maxlength="1200" placeholder="Hi {{ $snapshot['recipient']['name'] }}, sharing your interior quotation below.">Hi {{ $snapshot['recipient']['name'] }}, sharing your interior quotation for {{ $snapshot['title'] }}.</textarea>
                </label>
                <p class="muted" role="status" data-whatsapp-share-status hidden></p>
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary type="submit" form="share-whatsapp-form" data-whatsapp-share-submit><x-icon name="whatsapp" />Send on WhatsApp</x-button>
            </x-slot:footer>
        </x-drawer>

    @endif

    @if($canDecide && $quote['status'] === 'sent')
        @foreach(['accept' => 'Confirm final acceptance', 'reject' => 'Record rejection'] as $operation => $title)<x-drawer :id="$operation.'-quotation'" :title="$title" :initial-open="$openDecision === $operation && $canDecide && $quote['status'] === 'sent'"><form class="stack" method="post" action="{{ route('workspace.quotations.mutate', [$quote['quotation'], $operation]) }}">@csrf<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="revision" value="{{ $quote['revision'] }}">@if($operation === 'reject')<x-input name="reason" label="Reason / client remark" maxlength="500" required />@else<p>Record the client's explicit acceptance of this exact sent quotation. You can convert the lead into a client &amp; project next.</p>@endif<x-button primary>{{ $title }}</x-button></form></x-drawer>@endforeach
    @endif
@endcomponent
