{{-- The last Aura command of this person on this visit, while it can still be taken back. --}}
@php($lastCommand = app(\App\Domain\Crm\SiteVisitCommandUndo::class)->offer(app(\App\Domain\Tenancy\TenantContext::class)->id(), (int) $task->id, (int) $account->id))
@if($lastCommand !== null)
    <div class="sv-audio-result-box" data-vq-undo-box>
        <span>Last Aura command: {{ \Illuminate\Support\Str::limit($lastCommand, 160) }}</span>
        <div><button type="button" class="button" data-vq-undo>Undo this command</button></div>
    </div>
@endif
