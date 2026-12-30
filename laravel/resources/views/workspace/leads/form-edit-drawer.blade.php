@php
    $formId = 'lead-form-edit-'.$form->public_id;
@endphp
<div class="stack">
    @include('workspace.leads.form-fields', [
        'record' => $form,
        'kind' => $form->kind,
        'formId' => $formId,
        'fromDirectory' => true,
        'hideSubmit' => true,
    ])
    <div class="row drawer-inline-footer">
        <x-button type="button" data-dialog-close>Cancel</x-button>
        <x-button primary :form="$formId">Save changes</x-button>
    </div>
</div>
