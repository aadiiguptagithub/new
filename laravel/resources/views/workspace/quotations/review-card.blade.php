@use('App\Domain\Boq\BoqQuotations')
@use('App\Support\DisplayTime')
@use('Illuminate\Support\Str')
{{-- The review a draft passes before it may go to the client, and what the client wrote back afterwards. --}}
@php
    $reviewState = $quote['review']['state'];
    $isDraft = $quote['status'] === 'draft';
    $requestedBy = $reviewPeople[$reviewRecord->review_requested_by] ?? null;
    $reviewedBy = $reviewPeople[$reviewRecord->reviewed_by] ?? null;
    $reviewOpen = $isDraft && $quote['current_source'] && ! $leadArchived;
@endphp
@if($isDraft || $reviewState !== null)
    <section class="card quotation-review" aria-labelledby="quotation-review-title" data-quotation-review="{{ $reviewState ?? 'none' }}">
        <div class="quotation-review-head">
            <h2 id="quotation-review-title">Approval</h2>
            <x-badge :tone="match ($reviewState) { 'approved' => 'success', 'returned' => 'danger', 'pending' => 'warning', default => 'neutral' }">{{ BoqQuotations::REVIEW_LABELS[$reviewState] ?? 'Not sent for review' }}</x-badge>
        </div>
        <p class="quotation-review-line">
            @switch($reviewState)
                @case('pending')
                    Sent for review{{ $requestedBy ? ' by '.$requestedBy : '' }} on {{ DisplayTime::format($quote['review']['requested_at'], 'd M Y, g:i a', true) }}.
                    {{ $runsDesk ? 'Check the quotation below, then approve it or send it back.' : 'It can go to the client once the BOQ Lead approves it.' }}
                    @break
                @case('approved')
                    Approved{{ $reviewedBy ? ' by '.$reviewedBy : '' }} on {{ DisplayTime::format($quote['review']['reviewed_at'], 'd M Y, g:i a', true) }}.
                    @if($isDraft) It can now be sent to the client. @endif
                    @break
                @case('returned')
                    Sent back{{ $reviewedBy ? ' by '.$reviewedBy : '' }} on {{ DisplayTime::format($quote['review']['reviewed_at'], 'd M Y, g:i a', true) }}. Fix the BOQ and prepare the quotation again, or send this one for review once more.
                    @break
                @default
                    {{ $runsDesk ? 'You can approve this draft, or send it to the client yourself: sending approves it.' : 'A quotation goes to the client only after the BOQ Lead approves it. Send this draft for review when it is ready.' }}
            @endswitch
        </p>
        @if(filled($quote['review']['remark']))
            <blockquote class="quotation-review-remark" data-quotation-review-remark>
                <strong>{{ $reviewState === 'returned' ? 'What has to change' : 'Reviewer\'s note' }}</strong>
                <span>{{ $quote['review']['remark'] }}</span>
            </blockquote>
        @endif
        @if($isDraft && ! $quote['current_source'])
            <p class="quotation-review-line quotation-review-stale">The BOQ was edited after this draft was prepared. Prepare the quotation again from the BOQ; the new draft is the one to review.</p>
        @elseif($isDraft && $leadArchived)
            <p class="quotation-review-line quotation-review-stale">{{ BoqQuotations::ARCHIVED_LEAD }}</p>
        @endif
        @if($reviewOpen)
            <div class="row quotation-review-actions">
                @if($canEdit && ! $runsDesk && in_array($reviewState, [null, 'returned'], true))
                    <form method="post" action="{{ route('workspace.quotations.review', [$quote['quotation'], 'request']) }}" data-submit-once>
                        @csrf
                        <input type="hidden" name="request_key" value="{{ Str::uuid() }}">
                        <input type="hidden" name="revision" value="{{ $quote['revision'] }}">
                        <x-button primary type="submit"><x-icon name="check" />{{ $reviewState === 'returned' ? 'Send for review again' : 'Send for review' }}</x-button>
                    </form>
                @endif
                @if($runsDesk && $reviewState !== 'approved')
                    <form method="post" action="{{ route('workspace.quotations.review', [$quote['quotation'], 'approve']) }}" data-submit-once>
                        @csrf
                        <input type="hidden" name="request_key" value="{{ Str::uuid() }}">
                        <input type="hidden" name="revision" value="{{ $quote['revision'] }}">
                        <x-button primary type="submit"><x-icon name="check" />Approve quotation</x-button>
                    </form>
                @endif
                @if($runsDesk && in_array($reviewState, ['pending', 'approved', null], true))
                    <x-button type="button" data-dialog-open="return-quotation">Send back with a remark</x-button>
                @endif
            </div>
        @endif
    </section>
@endif

@if($remarks->isNotEmpty())
    <section class="card quotation-remarks" aria-labelledby="quotation-remarks-title" data-quotation-remarks-card>
        <div class="quotation-review-head">
            <h2 id="quotation-remarks-title">Client remarks</h2>
            <span class="ld-count-chip">{{ $remarks->count() }}</span>
        </div>
        <p class="quotation-review-line">Written by the client on the private link of this quotation. Answer them in the next version.</p>
        <ol class="quotation-remark-list">
            @foreach($remarks as $remark)
                <li class="quotation-remark-item">
                    <p class="quotation-remark-body">{{ $remark->body }}</p>
                    <small class="quotation-remark-meta">{{ $remark->author_name ?: ($snapshot['recipient']['name'] ?? 'Client') }} · {{ DisplayTime::format($remark->created_at, 'd M Y, g:i a', true) }}</small>
                </li>
            @endforeach
        </ol>
    </section>
@endif

@if($reviewOpen && $runsDesk)
    <x-drawer id="return-quotation" title="Send back to the BOQ Maker" description="Say what has to change before this quotation can go to the client." :initial-open="$errors->has('remark')">
        <form class="stack" method="post" action="{{ route('workspace.quotations.review', [$quote['quotation'], 'return']) }}" data-submit-once>
            @csrf
            <input type="hidden" name="request_key" value="{{ Str::uuid() }}">
            <input type="hidden" name="revision" value="{{ $quote['revision'] }}">
            <label class="field" for="return-quotation-remark">What has to change *
                <textarea id="return-quotation-remark" name="remark" rows="4" maxlength="1000" required placeholder="e.g. Wardrobe rate is too low, add the false ceiling of the second bedroom">{{ old('remark') }}</textarea>
            </label>
            @error('remark')<p class="field-error">{{ $message }}</p>@enderror
            <x-button primary type="submit">Send back</x-button>
        </form>
    </x-drawer>
@endif
