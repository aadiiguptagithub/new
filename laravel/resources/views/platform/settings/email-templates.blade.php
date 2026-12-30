@php
    $editableTemplates = \Illuminate\Support\Arr::except($templates, ['smtp-test']);
    $defaultKeys = array_keys(\App\Domain\Platform\Actions\EmailTemplates::DEFAULTS);
    $systemCount = count(array_intersect(array_keys($editableTemplates), $defaultKeys));
    $changedCount = count(array_filter(\App\Domain\Platform\Actions\EmailTemplates::DEFAULTS, fn (array $default, string $key): bool => array_intersect_key($editableTemplates[$key] ?? $default, $default) != $default, ARRAY_FILTER_USE_BOTH));
    $customCount = max(0, count($editableTemplates) - $systemCount);
@endphp

<x-kpi-cards aria-label="Email template summary" :items="[
    ['label' => 'Total templates', 'value' => number_format(count($editableTemplates)), 'note' => 'Active transactional email templates', 'icon' => 'mail'],
    ['label' => 'System templates', 'value' => number_format($systemCount), 'note' => 'Onboarding, trials, renewals & billing', 'icon' => 'shield'],
    ['label' => 'Changed by you', 'value' => number_format($changedCount), 'note' => 'System templates with your own words', 'icon' => 'check'],
    ['label' => 'Custom templates', 'value' => number_format($customCount), 'note' => 'Up to 50 saved custom templates', 'icon' => 'edit'],
]" />

<section class="card email-template-library" aria-labelledby="template-library-title">
    <header class="table-toolbar">
        <div>
            <h2 id="template-library-title">Template library</h2>
            <p class="muted">Placeholders dynamically fill company, recipient, plan, and invoice details on send.</p>
        </div>
        <div class="row">
            <a class="button" data-template-link href="{{ route('platform.settings.show', ['email-templates', 'preview' => 'smtp-test']) }}" aria-haspopup="dialog">
                <x-icon name="mail" />SMTP test message
            </a>
        </div>
    </header>
    <div class="table-scroll" role="region" aria-label="Email template library" tabindex="0">
        <table>
            <thead>
                <tr>
                    <th scope="col">Template</th>
                    <th scope="col">Type</th>
                    <th scope="col">Trigger event</th>
                    <th scope="col">Subject</th>
                    <th scope="col">Actions</th>
                </tr>
            </thead>
            <tbody>
                @foreach($editableTemplates as $key => $template)
                    @php
                        $isDefault = in_array($key, $defaultKeys, true);
                        $triggerKey = (string) ($template['trigger'] ?? ($isDefault ? $key : ''));
                        $triggerLabel = \App\Domain\Platform\Actions\EmailTemplates::TRIGGERS[$triggerKey] ?? 'Unassigned (draft)';
                    @endphp
                    <tr>
                        <td><strong>{{ $template['name'] }}</strong><br><small class="muted">{{ $key }}</small></td>
                        <td><x-badge :tone="$isDefault ? 'neutral' : 'success'">{{ $isDefault ? 'System' : 'Custom' }}</x-badge></td>
                        <td>{{ $triggerLabel }}</td>
                        <td>{{ $template['subject'] }}</td>
                        <td>
                            <div class="row">
                                <a class="button" data-template-link href="{{ route('platform.settings.show', ['email-templates', 'preview' => $key]) }}" aria-haspopup="dialog" aria-label="Preview {{ $template['name'] }}"><x-icon name="eye" />Preview</a>
                                <a class="button" data-template-link href="{{ route('platform.settings.show', ['email-templates', 'edit' => $key]) }}" aria-haspopup="dialog" aria-label="Edit {{ $template['name'] }}"><x-icon name="edit" />Edit</a>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <footer class="email-template-count muted">{{ count($editableTemplates) }} records</footer>
</section>

@include('platform.settings.template-drawer')
