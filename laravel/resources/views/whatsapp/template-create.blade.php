@use('App\Domain\WhatsApp\Templates')
@php
    $locked = (bool) ($template['in_meta'] ?? false);
    $chosen = $template['channel']['public_id'] ?? $channels[0]['public_id'] ?? null;
@endphp
<x-wa.page :panel="$panel" :account="$account" :in-plan="$inPlan" :state="$channels === [] ? 'empty' : 'ready'" script="template" :title="$template === null ? 'New template' : 'Edit '.$template['name']" help="Write a message and send it to Meta for review." :back-href="route('workspace.whatsapp.templates')" back-label="Templates">
    <x-slot:empty><x-wa.empty-state icon="template" title="Connect a number first" text="Templates belong to the WhatsApp account behind an official number."><x-wa.button variant="primary" :href="route('workspace.whatsapp.connections')">Go to Connections</x-wa.button></x-wa.empty-state></x-slot>

    @if(($template['status'] ?? null) === 'rejected' || ($template['status'] ?? null) === 'paused')<div class="wa-warning"><x-icon name="warning" /><div><strong>{{ $template['status'] === 'rejected' ? 'Meta rejected this template' : 'Meta paused this template' }}</strong><p>{{ $template['rejected_reason'] ?? 'Meta gave no reason. Open this template in WhatsApp Manager to see more.' }}</p></div></div>@endif
    <script type="application/json" data-wa-template-data>@json($template)</script>
    <div class="wa-split" data-wa-template-form>
        <div class="wa-stack">
            <x-wa.card title="Basics" description="How the template is filed with Meta.">
                <x-wa.field id="wa-t-name" name="name" label="Template name" rule="template" maxlength="180" placeholder="site_visit_reminder" :value="$template['name'] ?? ''" :disabled="$locked" :hint="$locked ? 'Meta already knows this template, so its name, number and language stay.' : 'Lowercase letters, numbers and underscores. Contacts never see it.'" />
                <div class="wa-grid-2">
                    <x-wa.field id="wa-t-number" name="channel" label="Number" as="select" :disabled="$locked">@foreach($channels as $channel)<option value="{{ $channel['public_id'] }}" @selected($channel['public_id'] === $chosen)>{{ $channel['name'] }}</option>@endforeach</x-wa.field>
                    <x-wa.field id="wa-t-language" name="language" label="Language" as="select" :disabled="$locked">@foreach(Templates::LANGUAGES + (isset($template) ? [$template['language'] => $template['language_label']] : []) as $code => $label)<option value="{{ $code }}" @selected($code === ($template['language'] ?? 'en'))>{{ $label }}</option>@endforeach</x-wa.field>
                </div>
                <fieldset class="wa-choices wa-grid-2"><legend>Category</legend>
                    <label class="wa-choice"><input type="radio" name="wa-t-category" value="utility" data-wa-category @checked(($template['category'] ?? 'utility') !== 'marketing')><span><strong>Utility</strong><span>About something the contact already asked for or booked.</span></span></label>
                    <label class="wa-choice"><input type="radio" name="wa-t-category" value="marketing" data-wa-category @checked(($template['category'] ?? null) === 'marketing')><span><strong>Marketing</strong><span>Offers, news and invitations.</span></span></label>
                </fieldset>
            </x-wa.card>
            <x-wa.card title="Message" description="The preview updates as you type.">
                <x-wa.field id="wa-t-header" name="header" label="Header" as="select">@foreach(['' => 'None', 'text' => 'Text', 'image' => 'Image', 'video' => 'Video', 'document' => 'Document'] as $type => $label)<option value="{{ $type }}" @selected($type === ($template['header'] ?? ''))>{{ $label }}</option>@endforeach</x-wa.field>
                <div data-wa-header-text hidden><x-wa.field id="wa-t-header-text" name="header_text" label="Header text" rule="required" maxlength="60" :value="$template['header_text'] ?? ''" /></div>
                <div data-wa-header-media hidden><x-wa.dropzone id="wa-t-header-file" field="header_file" label="Choose a sample file or drop it here" hint="Meta looks at it during the review" accept="image/jpeg,image/png" /></div>
                <div class="wa-field" data-wa-field>
                    <label for="wa-t-body">Body</label>
                    <div class="wa-editor">
                        <div class="wa-editor-bar" role="toolbar" aria-label="Format body"><x-wa.button variant="ghost" size="icon" icon="bold" data-wa-wrap="*" aria-label="Bold" /><x-wa.button variant="ghost" size="icon" icon="italic" data-wa-wrap="_" aria-label="Italic" /><x-wa.button variant="ghost" size="icon" icon="strike" data-wa-wrap="~" aria-label="Strikethrough" /><x-wa.button variant="ghost" size="sm" icon="add" data-wa-variable>Add variable</x-wa.button><span data-wa-body-count>0 / 1,024</span></div>
                        <textarea id="wa-t-body" name="body" rows="6" maxlength="1024" data-wa-rule="body" placeholder="Hello, your site visit is booked.">{{ $template['body'] ?? '' }}</textarea>
                    </div>
                    <p class="wa-hint">Keep some words before the first variable and after the last one. Meta rejects the message otherwise.</p>
                </div>
                <div class="wa-grid-2" data-wa-samples></div>
                <x-wa.field id="wa-t-footer" name="footer" label="Footer" optional maxlength="60" placeholder="Reply STOP to opt out" :value="$template['footer'] ?? ''" />
            </x-wa.card>
            <x-wa.card title="Buttons" description="Optional. Up to three.">
                <div class="wa-stack" data-wa-buttons></div>
                <div class="wa-inline"><x-wa.button size="sm" icon="message" data-wa-add-button="quick_reply">Quick reply</x-wa.button><x-wa.button size="sm" icon="external" data-wa-add-button="url">Website link</x-wa.button><x-wa.button size="sm" icon="phone" data-wa-add-button="phone">Call button</x-wa.button></div>
            </x-wa.card>
            <div class="wa-actionbar"><x-wa.button data-wa-save-draft>Save draft</x-wa.button><x-wa.button variant="primary" data-wa-submit-template>Submit for review</x-wa.button></div>
        </div>
        <aside class="wa-sticky" aria-label="Live preview"><h2>Live preview</h2><x-wa.phone-preview label="Live template preview" /></aside>
    </div>
</x-wa.page>
