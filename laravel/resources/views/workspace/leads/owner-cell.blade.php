{{-- The owner of the lead. Owner/Admin and Managers can give it to any co-worker who handles leads; for the others it is a name.
     The choices stand once around the table, in data-owner-picks. --}}
<td data-lead-col="owner">
    @php
        $currentOwnerId = (string) ($entry->assignee_public_id ?? '');
        $currentOwnerLabel = $currentOwnerId !== '' && isset($assigneeLabels[$currentOwnerId])
            ? $assigneeLabels[$currentOwnerId]
            : 'Unassigned';
        $isFifsQueued = $currentOwnerId === '' && ! empty($entry->distribution_queued_at);
        $canManuallyAssignRow = ($canViewAllLeads ?? false) && $ownerChoices->isNotEmpty();
    @endphp
    @if(! $canManuallyAssignRow)
        <div class="ld-owner-readonly">
            <span>{{ $isFifsQueued ? 'Waiting (FIFS)' : $currentOwnerLabel }}</span>
            @if($isFifsQueued)
                <span class="ld-owner-tag is-queued">Queue</span>
            @endif
        </div>
    @else
    <div
        class="ld-cselect"
        data-ld-cselect="owner"
        data-lead-assign-url="{{ route('workspace.leads.assign', $entry->public_id) }}"
        data-current-value="{{ $currentOwnerId }}"
    >
        <button
            type="button"
            class="ld-owner-trigger {{ $currentOwnerId === '' ? 'is-unassigned' : 'is-assigned' }}"
            aria-haspopup="listbox"
            aria-expanded="false"
            aria-label="Owner / Co-worker for {{ $entry->name }}"
            data-ld-cselect-btn
        >
            <span class="ld-cselect-dot" aria-hidden="true"></span>
            <span class="ld-cselect-text" data-ld-cselect-label>{{ $currentOwnerLabel }}</span>
            <span class="ld-cselect-caret" aria-hidden="true">{!! $icons['chevron'] !!}</span>
        </button>
    </div>
    @endif
</td>
