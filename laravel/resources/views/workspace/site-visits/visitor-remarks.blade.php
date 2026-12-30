<div class="sv-notes-stack">
    @if($remarkError = \App\Support\VisitFormErrors::for('remarks', $errors))<p class="field-error" role="alert" data-visit-form-error="remarks">{{ $remarkError }}</p>@endif
    @if($editableVisitNotes)
        <form method="post" action="{{ route('workspace.site-visits.notes.store', [$task->lead_public_id, $task->public_id, 'remark']) }}" class="sv-note-card stack" data-submit-once>
            @csrf
            <input type="hidden" name="visit_form" value="remarks">
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <div class="field"><label for="visitor-remark">Add visit remark</label><textarea id="visitor-remark" name="body" rows="3" maxlength="4000" required placeholder="Measurements, site condition, client preferences or next action…">{{ old('body') }}</textarea></div>
            <x-button primary><x-icon name="check" />Save remark</x-button>
        </form>
    @endif
    @forelse($visitorRemarks as $remark)
        <article class="sv-note-card">
            <div class="sv-notes-heading">
                <span class="sv-notes-meta">{{ $remark['author_name'] }} · {{ \App\Support\DisplayTime::format($remark['created_at'], 'd M Y, g:i a', true) }}</span>
                @if($editableVisitNotes && ((int) $remark['author_id'] === (int) $account->id || request()->attributes->get('membership')?->role === 'owner'))
                    <form method="post" action="{{ route('workspace.site-visits.remarks.destroy', [$task->lead_public_id, $task->public_id, $remark['id']]) }}" data-submit-once data-confirm="Delete this visit remark? This cannot be undone.">
                        @csrf @method('DELETE')
                        <button class="button sv-remark-delete" type="submit" aria-label="Delete remark">Delete</button>
                    </form>
                @endif
            </div>
            <p class="sv-notes-text">{{ $remark['body'] }}</p>
        </article>
    @empty
        <p class="sv-notes-empty">No visit remarks saved yet.</p>
    @endforelse
</div>
