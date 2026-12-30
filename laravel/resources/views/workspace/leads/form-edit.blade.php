@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => $form->title, 'description' => 'Published version '.$form->revision])
    @slot('pageActions')
        @if($canPublish)
            <form method="post" action="{{ route('workspace.lead-forms.duplicate', $form->public_id) }}" data-submit-once>
                @csrf
                <x-button>Duplicate form</x-button>
            </form>
        @endif
    @endslot
    <x-card title="Published fields">
        @php
            $shown = \App\Domain\Crm\WidgetDesigns::form($form);
        @endphp
        @foreach($shown['steps'] ?: [['title' => null, 'fields' => $shown['fields']]] as $step)
            @if($step['title'] !== null)<h3 class="lf-published-step">Step {{ $loop->iteration }} · {{ $step['title'] }}</h3>@endif
            <ul>@foreach($step['fields'] as $field)<li>{{ $field['label'] }} · {{ $field['type'] }} @if($field['required']) · Required @endif</li>@endforeach</ul>
        @endforeach
        @if($shown['steps'] !== [])<p class="lf-published-step">Step {{ count($shown['steps']) + 1 }} · {{ $shown['contactStep'] }}</p>@endif
    </x-card>
    @if($form->kind === 'lead')
        <x-card title="Widget studio & embed">
            @php
                $formMeta = $form->appearance ? (json_decode((string) $form->appearance, true) ?: []) : [];
                $formSlug = $formMeta['slug'] ?? \Illuminate\Support\Str::slug($form->title);
                $widget = route('public.widget.show', \App\Support\FriendlyUrl::id($form->public_id, $formSlug ?: $form->title));
                $iframeCode = '<iframe src="'.$widget.'" title="Enquiry form" loading="lazy"></iframe>';
                $buttonCode = '<a href="'.$widget.'" target="_blank" rel="noopener noreferrer">Request an interior estimate</a>';
            @endphp
            <p>Share the hosted widget URL or embed the iframe on an allowed origin.</p>
            <x-input name="widget_url" label="Widget URL" :value="$widget" readonly />
            <label class="field" for="embed-code">Embed code<textarea id="embed-code" readonly rows="3">{{ $iframeCode }}</textarea></label>
            <div class="row">
                <a class="button" href="{{ $widget }}">Open hosted widget</a>
                <x-button type="button" :data-copy-text="$widget">Copy hosted link</x-button>
                <x-button type="button" :data-copy-text="$iframeCode">Copy iframe embed</x-button>
                <x-button type="button" :data-copy-text="$buttonCode">Copy button embed</x-button>
            </div>
            <details>
                <summary>Mobile preview (390px)</summary>
                <iframe src="{{ $widget }}" title="Mobile widget preview" width="390" height="520" loading="lazy"></iframe>
            </details>
        </x-card>
    @endif
    @if($canPublish)
        @if($form->kind === 'lead')<link rel="stylesheet" href="{{ route('workspace.widget-studio.palettes-css') }}">@endif
        <x-card title="Publish a new version">
            @include('workspace.leads.form-fields', ['record' => $form, 'kind' => $form->kind])
        </x-card>
    @endif
@endcomponent
