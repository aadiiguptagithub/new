{{-- Open the lead, and the rest of what can be done with it. "returnTo" is the list to come back to. --}}
<td data-lead-col="actions">
    <div class="ld-actions-cell">
        <a class="button ld-view-btn" href="{{ $leadUrl }}">{!! $icons['eye'] !!}<span>View</span></a>
        <details class="ld-more-menu">
            <summary class="button button-icon ld-more-trigger" title="More actions" aria-label="More actions for {{ $entry->name }}">{!! $icons['more'] !!}</summary>
            <div class="ld-more-popover">
                @if($entry->phone)
                    <button
                        type="button"
                        class="ld-more-item"
                        data-dialog-open="log-call-drawer"
                        data-drawer-url="{{ route('workspace.leads.call.drawer', ['lead' => $leadRef, 'from' => $from]) }}"
                        data-drawer-title="Log call"
                        data-dial-phone="{{ $entry->phone }}"
                    >{!! $icons['phone'] !!}Log call outcome</button>
                @endif
                <button
                    type="button"
                    class="ld-more-item"
                    data-dialog-open="quick-remark-drawer"
                    data-remark-action="{{ route('workspace.leads.conversations.store', $entry->public_id) }}"
                    data-remark-lead="{{ $entry->name }}"
                >{!! $icons['edit'] !!}Add remark</button>
                <a class="ld-more-item" href="{{ route('workspace.leads.schedule-visit', $leadRef) }}">{!! $icons['pin'] !!}Schedule site visit</a>
                @if($canSeeBoq)
                    <a class="ld-more-item" href="{{ route('workspace.leads.commercial', $leadRef) }}">{!! $icons['layers'] !!}BOQ &amp; quotation</a>
                @endif
                @php
                    $isArchivedLead = ! empty($entry->archived_at);
                    $canDeleteLead = (int) ($journey->boqs ?? 0) === 0
                        && (int) ($journey->quotations_count ?? 0) === 0
                        && (int) ($journey->converted ?? 0) === 0;
                @endphp
                @if($canDeleteLeads ?? false)
                <form method="post" action="{{ route($isArchivedLead ? 'workspace.leads.restore' : 'workspace.leads.archive', $leadRef) }}" data-submit-once
                    data-confirm="{{ $isArchivedLead ? 'Restore this lead? Previously open work will return with its original due dates.' : 'Archive this lead? Its activity history is kept and open work is held until restore.' }}">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="return_to" value="{{ $returnTo }}">
                    <button type="submit" class="ld-more-item">{!! $icons['archive'] !!}{{ $isArchivedLead ? 'Restore lead' : 'Archive lead' }}</button>
                </form>
                @if($canDeleteLead)
                    <form method="post" action="{{ route('workspace.leads.destroy', $leadRef) }}" data-submit-once data-confirm="Permanently delete this lead, its activity history and all site visit files? Archive preserves the history.">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="return_to" value="{{ $returnTo }}">
                        <button type="submit" class="ld-more-item is-danger">{!! $icons['trash'] !!}Delete lead</button>
                    </form>
                @endif
                @endif
            </div>
        </details>
    </div>
</td>
