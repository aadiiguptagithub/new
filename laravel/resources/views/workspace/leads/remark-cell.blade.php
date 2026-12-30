@use('App\Support\DisplayTime')
@use('Illuminate\Support\Str')
{{-- The last remark, the newest ones on hover, and a button for the next. "wholeRemark" is given when the card does not hold it. --}}
<td class="ld-remark-cell" data-lead-col="remark">
    <div @class(['ld-visit-tip-wrap' => $recentRemarks !== []])>
        {{-- The card opens below this block, so the add button always stays free. --}}
        <div class="ld-remark-stack">
            @if($lastRemark)
                <p class="ld-remark-snippet"@isset($wholeRemark) title="{{ $wholeRemark }}"@endisset>{{ Str::limit($lastRemark, 64) }}</p>
            @endif
            <button
                type="button"
                class="ld-add-remark-btn"
                data-dialog-open="quick-remark-drawer"
                data-remark-action="{{ route('workspace.leads.conversations.store', $entry->public_id) }}"
                data-remark-lead="{{ $entry->name }}"
            >{!! $icons['edit'] !!}<span>{{ $lastRemark ? 'Add remark' : '+ Add remark' }}</span></button>
        </div>
        @if($recentRemarks !== [])
            <div class="ld-visit-tooltip ld-history-card" role="group" aria-label="Remarks for {{ $entry->name }}">
                <div class="ld-vtip-head">
                    <strong>Remarks ({{ $remarksCount }})</strong>
                </div>
                <div class="ld-vtip-list">
                    @foreach($recentRemarks as $remark)
                        <div class="ld-vtip-item">
                            <div class="ld-vtip-copy">
                                <span class="ld-vtip-text">{{ Str::limit($remark->text, 160) }}</span>
                                <small>{{ DisplayTime::format($remark->created_at, 'd M Y, g:i a', true) }}</small>
                            </div>
                            <span class="ld-vtip-badge is-pending">{{ $remark->channel }}</span>
                        </div>
                    @endforeach
                </div>
                <a class="ld-vtip-more" href="{{ $conversationUrl }}#lead-remarks">View more{{ $remarksCount > count($recentRemarks) ? ' (+'.($remarksCount - count($recentRemarks)).')' : '' }}</a>
            </div>
        @endif
    </div>
</td>
