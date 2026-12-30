@php
    $editor = 'visit-'.$task->public_id;
    $editable = $task->state === 'open' && empty($task->visit_started_at);
    $reopen = ($editable && old('visit_editor') === $editor && $errors->any()) || (($openVisit ?? null) === $task->public_id);
    $taskFiles = ($visitAttachments ?? collect())->get($task->id, collect());
@endphp
<x-drawer :id="$editor" :title="$editable ? 'Edit & reschedule site visit' : 'Site visit details'" :description="$task->lead_name" :initial-open="$reopen" class="lead-form-drawer visit-editor">
    <x-slot:eyebrow><p class="visit-editor-eyebrow"><x-icon name="layers" />Workspace editor</p></x-slot:eyebrow>
    @include('workspace.leads.visit-editor-fragment', [
        'task' => $task,
        'taskFiles' => $taskFiles,
        'taskFolders' => ($visitFolders ?? collect())->get($task->id, collect()),
        'assignees' => $assignees ?? collect(),
        'canAssignVisit' => $canAssignVisit ?? false,
        'customVisitStatuses' => $customVisitStatuses ?? collect(),
        'currentMemberPublicId' => $currentMemberPublicId ?? null,
        'returnTo' => $returnTo ?? 'visits',
        'visitTimezone' => $visitTimezone,
        'reopen' => $reopen,
        'hideInlineFooter' => true,
    ])
    <x-slot:footer>
        @if($editable)
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <x-button :form="$editor.'-form'" primary>Save &amp; update visit</x-button>
        @else
            <x-button type="button" data-dialog-close>Close</x-button>
        @endif
    </x-slot:footer>
</x-drawer>
