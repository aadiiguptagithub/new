@php
    $libraryUrl = route('platform.settings.show', 'email-templates');
    $defaultKeys = array_keys(\App\Domain\Platform\Actions\EmailTemplates::DEFAULTS);
@endphp
@if($creating || $editing !== null)
    <x-drawer id="email-template-drawer" class="email-template-drawer" :title="$creating ? 'New email template' : 'Edit email template'" description="Review the subject and message before saving." :data-library-url="$libraryUrl" initial-open icon-close wide>
        <form id="email-template-editor" class="stack" method="post" action="{{ route('platform.settings.update', 'email-templates') }}" data-submit-once>
            @method('PATCH')
            <x-plan-mutation-fields form="email-template" :revision="$settings['revision']" />
            @if(! $creating && $editing === 'smtp-test')
                @include('platform.settings.fields', ['values' => $settings['values'], 'configured' => $settings['configured']])
            @else
                @if($creating)
                    <input type="hidden" name="create_template" value="1">
                @else
                    <input type="hidden" name="template_key" value="{{ $editing }}">
                @endif
                <x-input name="template_name" label="Template name *" :value="$templates[$editing]['name'] ?? ''" required maxlength="100" autofocus placeholder="e.g. Welcome onboarding reminder" />
                @if($creating || ! in_array((string) $editing, $defaultKeys, true))
                    @php
                        $selectedTrigger = old('template_trigger', $templates[$editing]['trigger'] ?? '');
                    @endphp
                    <label class="field">
                        <span>Send trigger event</span>
                        <select name="template_trigger">
                            <option value="" @selected($selectedTrigger === '' || $selectedTrigger === null)>None (saved draft only)</option>
                            @foreach(\App\Domain\Platform\Actions\EmailTemplates::TRIGGERS as $tKey => $tLabel)
                                <option value="{{ $tKey }}" @selected($selectedTrigger === $tKey)>{{ $tLabel }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                <x-input name="template_subject" label="Subject *" :value="$templates[$editing]['subject'] ?? ''" required maxlength="140" placeholder="e.g. Welcome to Atelier BOQ, {{ '{'.'{company}'.'}' }}" />
                <div class="field">
                    <label for="template_body">Email content *</label>
                    <textarea id="template_body" name="template_body" rows="8" required maxlength="4000" aria-describedby="template-placeholders{{ $errors->has('template_body') ? ' template-body-error' : '' }}" @error('template_body') aria-invalid="true" @enderror>{{ old('template_body', $templates[$editing]['body'] ?? '') }}</textarea>
                    @error('template_body')<p class="field-error" id="template-body-error">{{ $message }}</p>@enderror
                </div>
                @error('template_key')<p class="field-error">{{ $message }}</p>@enderror
                <div id="template-placeholders" class="ps-placeholder-bar">
                    <small class="muted">Insert a field below. Its value is filled in when the email is sent. A template with a trigger can only use the fields that trigger provides.</small>
                    <div class="ps-placeholder-chips">
                        @foreach($tokens as $token)
                            <button type="button" class="ps-token-chip" data-insert-placeholder="{{ '{'.'{'.$token.'}'.'}' }}" data-insert-target="template_body">{{ \Illuminate\Support\Str::headline($token) }}</button>
                        @endforeach
                    </div>
                </div>
            @endif
            <x-admin-password-confirm id="email-template-admin-password" compact />
        </form>
        <x-slot:footer>
            @if(! $creating && $editing !== 'smtp-test' && ! in_array((string) $editing, $defaultKeys, true))
                <x-button form="email-template-editor" name="delete_template" value="1" formnovalidate data-confirm="Delete this email template? Emails already queued with it will be skipped."><x-icon name="trash" />Delete template</x-button>
            @endif
            <x-button type="button" data-dialog-close>Cancel</x-button>
            <x-button primary form="email-template-editor"><x-icon name="check" />Save</x-button>
        </x-slot:footer>
    </x-drawer>
@elseif($preview !== null)
    @php
        $sampleData = $previewSample ?? \App\Domain\Platform\Actions\EmailTemplates::sampleFor((string) ($previewKey ?? ''));
        $renderedSubject = \App\Domain\Platform\Actions\EmailTemplates::render((string) $preview['subject'], $sampleData);
        $renderedBody = \App\Domain\Platform\Actions\EmailTemplates::render((string) $preview['body'], $sampleData);
    @endphp
    <x-drawer id="email-template-drawer" class="email-template-drawer email-sample" :title="$preview['name']" description="Live sample render. No email is sent." :data-library-url="$libraryUrl" initial-open icon-close>
        <div class="ps-email-preview-card">
            <div class="email-template-subject">
                <small class="muted">Subject</small>
                <strong>{{ $renderedSubject }}</strong>
            </div>
            <div class="ps-email-preview-body"><small class="muted">Message</small>{{ $renderedBody }}</div>
            @if($previewKey === 'workspace-welcome')
                <p class="muted">The invitation email adds an Accept invitation button and a single-use link that expires in 24 hours.</p>
            @endif
        </div>
        <details class="boq-optional-details">
            <summary>Raw template source</summary>
            <div class="boq-optional-body stack">
                <p class="muted"><strong>Subject:</strong> {{ $preview['subject'] }}</p>
                <p class="email-template-message">{{ $preview['body'] }}</p>
            </div>
        </details>
        <x-slot:footer>
            @if($previewKey === 'smtp-test')
                <a class="button" data-template-link href="{{ route('platform.settings.show', ['email-templates', 'edit' => 'smtp-test']) }}">Edit verification email</a>
            @else
                <a class="button" data-template-link href="{{ route('platform.settings.show', ['email-templates', 'edit' => $previewKey]) }}"><x-icon name="edit" />Edit template</a>
            @endif
            <x-button type="button" data-dialog-close>Close</x-button>
        </x-slot:footer>
    </x-drawer>
@endif
