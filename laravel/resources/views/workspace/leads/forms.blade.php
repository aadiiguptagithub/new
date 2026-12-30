@use('App\Domain\Crm\WidgetDesigns')
@php
    $allDesigns = WidgetDesigns::all();
    $isArchivedView = ($status ?? 'active') === 'archived';
    $indexRoute = $kind === 'questionnaire' ? route('workspace.questionnaires.index') : route('workspace.lead-forms.index');
    $archivedRoute = $kind === 'questionnaire' ? route('workspace.questionnaires.archived') : route('workspace.lead-forms.archived');
@endphp
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => $kind === 'lead' ? 'Lead Forms & Website Widgets' : 'Call Questionnaires',
    'description' => $kind === 'lead'
        ? 'Create website enquiry forms, customize popup designs, and embed them in your website header.'
        : 'Manage reusable call qualification questionnaires and shareable client brief templates.',
])
    @slot('pageActions')
        @if($kind === 'lead')
            <a class="button" href="{{ route('workspace.widget-studio.index') }}"><x-icon name="palette" />Popup designs</a>
        @endif
        @if($canPublish)
            <x-button type="button" primary data-dialog-open="create-lead-form"><x-icon name="add" />Add New {{ $kind === 'lead' ? 'Form' : 'Questionnaire' }}</x-button>
        @endif
    @endslot

    @if($kind === 'lead')
        <link rel="stylesheet" href="{{ route('workspace.widget-studio.palettes-css') }}" data-ws-palette-link>
    @endif

    <x-kpi-cards :items="[
        ['label' => $kind === 'lead' ? 'Active widgets' : 'Active templates', 'value' => $activeCount ?? $forms->total(), 'note' => $kind === 'lead' ? 'Published website enquiry forms' : 'Available questionnaire templates', 'icon' => 'form'],
        ['label' => $kind === 'lead' ? 'Popup designs' : 'Questionnaire types', 'value' => $kind === 'lead' ? count($allDesigns) : 2, 'note' => $kind === 'lead' ? 'Ready-to-use website popup styles' : 'Lead and Site Visit templates', 'icon' => 'palette'],
        ['label' => $kind === 'lead' ? 'Captured leads' : 'Responses linked', 'value' => $formLeadsCount ?? 0, 'note' => $kind === 'lead' ? 'Enquiries received via forms' : 'Answers saved so far', 'icon' => 'group'],
        ['label' => $kind === 'lead' ? 'Leads this month' : 'Answers this month', 'value' => $formLeadsThisMonth ?? 0, 'note' => 'Received since the 1st', 'icon' => 'calendar'],
    ]" />

    <x-card :title="$kind === 'lead' ? 'Website lead forms' : 'Questionnaire templates'" :description="$kind === 'lead' ? 'Copy the website header popup script, customize popup design, or edit fields.' : 'Reusable brief forms for lead qualification calls.'" class="client-directory">
        <x-slot:actions>
            <div class="row forms-toolbar-tabs">
                <a href="{{ $indexRoute }}" @class(['button', 'button-primary' => ! $isArchivedView])>Published</a>
                <a href="{{ $archivedRoute }}" @class(['button', 'button-primary' => $isArchivedView])>Archived</a>
                <x-button type="button" data-dialog-open="lead-forms-filters"><x-icon name="filter" />Filters</x-button>
            </div>
        </x-slot:actions>

        @if($canPublish && $forms->isNotEmpty())
            <form id="lead-forms-bulk-form" method="post" action="{{ route('workspace.lead-forms.bulk') }}">
                @csrf
                <input type="hidden" name="kind" value="{{ $kind }}">
                <input type="hidden" name="action" value="{{ $isArchivedView ? 'restore' : 'archive' }}">
            </form>
        @endif

        <div class="table-scroll" role="region" aria-label="Published forms" tabindex="0">
            <table>
                <thead>
                    <tr>
                        @if($canPublish)<th scope="col" class="forms-select-col"><input type="checkbox" data-select-all="lead-forms-bulk-form" aria-label="Select all forms"></th>@endif
                        <th scope="col">Form &amp; popup design</th>
                        <th scope="col">{{ $kind === 'lead' ? 'Type & fields' : 'Type' }}</th>
                        @if($kind === 'lead')<th scope="col">Service</th>@endif
                        @if($kind === 'questionnaire')<th scope="col">Fields</th>@endif
                        <th scope="col">Leads</th>
                        @if($kind === 'lead')<th scope="col">Hosted widget URL</th>@endif
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @php
                        $columns = $kind === 'lead' ? ($canPublish ? 7 : 6) : ($canPublish ? 6 : 5);
                        $unusedReady ??= [];
                    @endphp
                    @if($unusedReady !== [])
                        <tr class="forms-group-row"><th scope="rowgroup" colspan="{{ $columns }}">Ready-made <small>Come with the app, ready to send</small></th></tr>
                        @foreach($unusedReady as $ready)
                            <tr>
                                @if($canPublish)<td><input type="checkbox" disabled aria-label="{{ $ready['title'] }} comes with the app and cannot be archived"></td>@endif
                                <th scope="row"><strong>{{ $ready['title'] }}</strong><small class="muted">Not sent yet · send it from the Requirements tab of a lead</small></th>
                                <td><span class="badge badge-neutral">Lead</span></td>
                                <td>{{ count($ready['fields']) }}</td>
                                <td>0</td>
                                <td><div class="lf-actions-row"><x-button type="button" data-dialog-open="shared-preview-form" :data-preview-title="$ready['title']" data-preview-url="" :data-preview-fields="json_encode($ready['fields'])"><x-icon name="eye" />Preview</x-button></div></td>
                            </tr>
                        @endforeach
                    @endif
                    @forelse($forms as $form)
                        @if($kind === 'questionnaire' && ($loop->first ? ! ($form->is_ready && $unusedReady !== []) : $form->is_ready !== $forms[$loop->index - 1]->is_ready))
                            <tr class="forms-group-row"><th scope="rowgroup" colspan="{{ $columns }}">{{ $form->is_ready ? 'Ready-made' : 'Made by your studio' }} <small>{{ $form->is_ready ? 'Come with the app, ready to send' : 'Written by your team, here or during a call' }}</small></th></tr>
                        @endif
                        @php
                            $fieldsList = json_decode($form->fields, true) ?: [];
                            $appMeta = $form->appearance ? (json_decode((string) $form->appearance, true) ?: []) : [];
                            $slug = $appMeta['slug'] ?? \Illuminate\Support\Str::slug($form->title);
                            $service = $appMeta['service'] ?? 'Consultation';
                            $friendlyFormId = \App\Support\FriendlyUrl::id($form->public_id, $slug ?: $form->title);
                            $widgetUrl = route('public.widget.show', $friendlyFormId);
                            $popupJsUrl = route('public.widget.popup-js', $friendlyFormId);
                            $editFormUrl = route($kind === 'questionnaire' ? 'workspace.questionnaires.edit' : 'workspace.lead-forms.edit', $friendlyFormId);
                            $btnLabel = $appMeta['button'] ?? 'Book Free Consultation';
                            $widget = $kind === 'lead' ? WidgetDesigns::form($form) : null;
                        @endphp
                        <tr>
                            @if($canPublish)
                                <td><input type="checkbox" name="forms[]" value="{{ $form->public_id }}" form="lead-forms-bulk-form" aria-label="Select {{ $form->title }}"></td>
                            @endif
                            <th scope="row">
                                <strong>{{ $form->title }}</strong>
                                <small class="muted">
                                    @if($kind === 'lead')
                                        <span class="ws-design-swatch" data-ws-swatch="{{ $widget['design'] }}" aria-hidden="true"></span>{{ $allDesigns[$widget['design']]['name'] }} · v{{ $form->revision }}
                                    @else
                                        v{{ $form->revision }} · {{ $form->updated_at ? \App\Support\DisplayTime::format($form->updated_at, 'd M Y') : 'Active' }}
                                    @endif
                                </small>
                            </th>
                            @if($kind === 'lead')
                                <td class="lf-type-cell"><x-badge :tone="$widget['steps'] === [] ? 'neutral' : 'success'">{{ $widget['steps'] === [] ? 'Single page' : 'Wizard · '.(count($widget['steps']) + 1).' steps' }}</x-badge> <small class="muted">{{ count($fieldsList) }} {{ \Illuminate\Support\Str::plural('field', count($fieldsList)) }}</small></td>
                                <td><x-badge tone="neutral">{{ $service }}</x-badge></td>
                            @endif
                            @if($kind === 'questionnaire')<td>@if($form->questionnaire_for_leads)<span class="badge badge-neutral">Lead</span>@endif @if($form->questionnaire_for_site_visits)<span class="badge badge-neutral">Site Visit</span>@endif</td>@endif
                            @if($kind === 'questionnaire')<td>{{ count($fieldsList) }}</td>@endif
                            <td>{{ (int) ($form->leads_count ?? 0) }}</td>
                            @if($kind === 'lead')
                                <td>
                                    <div class="lf-url-cell">
                                        <code class="lf-url-chip" title="{{ $widgetUrl }}">{{ parse_url($widgetUrl, PHP_URL_PATH) }}</code>
                                        @unless($isArchivedView)
                                            <x-button type="button" :data-copy-text="$widgetUrl" title="Copy direct widget URL"><x-icon name="copy" />Copy</x-button>
                                        @endunless
                                    </div>
                                </td>
                            @endif
                            <td>
                                <div class="lf-actions-row">
                                    @if($isArchivedView)
                                        @if($canPublish)
                                            <form method="post" action="{{ route('workspace.lead-forms.restore', $form->public_id) }}" data-submit-once>
                                                @csrf @method('PATCH')
                                                <x-button primary>Restore</x-button>
                                            </form>
                                        @endif
                                    @else
                                        @if($form->kind === 'lead')
                                            <x-button
                                                type="button"
                                                primary
                                                data-dialog-open="shared-embed-form"
                                                :data-embed-title="$form->title"
                                                :data-embed-url="$widgetUrl"
                                                :data-embed-popup-js="$popupJsUrl"
                                                :data-embed-form-key="$friendlyFormId"
                                                :data-embed-button="$btnLabel"
                                            ><x-icon name="link" />Header Popup Code</x-button>
                                        @endif
                                        <x-button
                                            type="button"
                                            data-dialog-open="shared-preview-form"
                                            :data-preview-title="$form->title"
                                            :data-preview-form="$widget === null ? null : json_encode($widget)"
                                            :data-preview-url="$form->kind === 'lead' ? $widgetUrl : ''"
                                            :data-preview-fields="$widget === null ? json_encode($fieldsList) : null"
                                        ><x-icon name="eye" />Preview</x-button>
                                        @if($canPublish)
                                            <x-button
                                                type="button"
                                                data-dialog-open="shared-edit-form"
                                                :data-drawer-url="route('workspace.lead-forms.drawer', $friendlyFormId)"
                                                :data-drawer-title="'Edit '.$form->title"
                                            ><x-icon name="edit" />Edit</x-button>
                                            <form method="post" action="{{ route('workspace.lead-forms.archive', $form->public_id) }}" data-submit-once>
                                                @csrf @method('PATCH')
                                                <x-button title="Archive form">Archive</x-button>
                                            </form>
                                        @else
                                            <a class="button" href="{{ $editFormUrl }}">View</a>
                                        @endif
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $columns }}">No {{ $isArchivedView ? 'archived' : 'published' }} forms found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <footer class="table-footer forms-directory-footer">
            @if($canPublish && $forms->isNotEmpty())
                <div class="forms-bulk-bar" data-bulk-bar="lead-forms-bulk-form">
                    <span class="forms-bulk-count" data-bulk-count>Select rows for bulk action</span>
                    <x-button type="submit" form="lead-forms-bulk-form" data-bulk-submit disabled>
                        {{ $isArchivedView ? 'Restore selected' : 'Archive selected' }}
                    </x-button>
                </div>
            @else
                <span class="muted">Showing {{ $forms->count() }} {{ \Illuminate\Support\Str::plural('form', $forms->count()) }}</span>
            @endif
            {{ $forms->links() }}
        </footer>
    </x-card>

    <x-drawer id="lead-forms-filters" title="Filter forms">
        <form method="get" action="{{ $indexRoute }}" class="stack">
            <input type="hidden" name="kind" value="{{ $kind }}">
            <x-input name="search" type="search" label="Search form title" :value="$search ?? ''" maxlength="80" />
            @if($kind === 'questionnaire')
                <label class="field">Questionnaire type<select name="usage"><option value="">All types</option><option value="lead" @selected(($usage ?? '') === 'lead')>Lead</option><option value="site_visit" @selected(($usage ?? '') === 'site_visit')>Site Visit</option></select></label>
            @endif
            <label class="field">Status
                <select name="status">
                    <option value="active" @selected(! $isArchivedView)>Published</option>
                    <option value="archived" @selected($isArchivedView)>Archived</option>
                </select>
            </label>
            <div class="row">
                <x-button primary>Apply filters</x-button>
                <a class="button" href="{{ $indexRoute }}">Clear</a>
            </div>
        </form>
    </x-drawer>

    @if($canPublish)
        <x-drawer id="create-lead-form" :title="$kind === 'lead' ? 'Create Website Lead Form' : 'Create Call Questionnaire'" description="Add enquiry fields and choose a popup style for your website." class="sales-form-drawer" :initial-open="$errors->any() || request()->boolean('create')">
            @include('workspace.leads.form-fields', [
                'record' => null,
                'kind' => $kind,
                'formId' => 'lead-form-create-drawer',
                'fromDirectory' => true,
                'hideSubmit' => true,
                'definition' => "City / Location | text | required\nEstimated Budget | select | required | ₹3–6 Lakh, ₹6–12 Lakh, ₹12–25 Lakh, ₹25 Lakh+\nProject Requirements | textarea | required",
            ])
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary form="lead-form-create-drawer">Save &amp; Publish Form</x-button>
            </x-slot:footer>
        </x-drawer>

        <x-drawer id="shared-edit-form" title="Edit enquiry form" description="Update form details, popup design, and enquiry fields." class="sales-form-drawer">
            <div class="stack" data-drawer-fragment>
                <p class="muted" role="status">Loading form editor…</p>
            </div>
        </x-drawer>
    @endif

    @if ($kind === 'questionnaire')
        <x-drawer id="shared-preview-form" title="Questionnaire preview" description="Preview only. Responses are disabled." class="sales-form-drawer">
            <div class="stack" data-shared-preview-fields></div>
        </x-drawer>
    @else
    <x-drawer id="shared-preview-form" title="Popup widget preview" description="Live preview of how your popup appears to website visitors." class="sales-form-drawer">
        <div class="pw-frame" data-shared-preview-widget></div>
        <x-slot:footer>
            <a class="button button-primary" href="#" target="_blank" rel="noopener noreferrer" data-shared-preview-open hidden><x-icon name="eye" />Open live widget</a>
            <x-button type="button" data-dialog-close>Close</x-button>
        </x-slot:footer>
    </x-drawer>
    @endif

    @if($kind === 'lead')
        <x-drawer id="shared-embed-form" title="Add Popup to Website Header" description="Paste Step 1 inside your website <head>, then attach Step 2 to any header button or menu link." class="sales-form-drawer">
            <div class="stack">
                <div class="ws-code-box">
                    <strong>1. Paste once inside your website <code>&lt;head&gt;</code></strong>
                    <small class="muted">Loads the zero-conflict popup modal automatically on WordPress, Webflow, React/Next.js, or custom HTML sites.</small>
                    <pre class="ws-code-snippet"><code data-shared-embed-script></code></pre>
                    <div><x-button primary type="button" data-copy-text="" data-shared-embed-script-copy><x-icon name="copy" />Copy &lt;head&gt; script</x-button></div>
                </div>

                <div class="ws-code-box">
                    <strong>2. Website Header / Navbar Button</strong>
                    <small class="muted">Place this button in your site header (or set any menu link URL to <code>#atelier-popup</code>) — clicking it opens the popup overlay!</small>
                    <pre class="ws-code-snippet"><code data-shared-embed-button></code></pre>
                    <div><x-button type="button" data-copy-text="" data-shared-embed-button-copy><x-icon name="copy" />Copy header button</x-button></div>
                </div>

                <div class="ws-code-box">
                    <strong>3. Direct shareable form URL (WhatsApp / Instagram bio / Ads)</strong>
                    <pre class="ws-code-snippet"><code data-shared-embed-url></code></pre>
                    <div class="row">
                        <x-button type="button" data-copy-text="" data-shared-embed-url-copy><x-icon name="copy" />Copy direct link</x-button>
                    </div>
                </div>
            </div>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Done</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
@endcomponent
