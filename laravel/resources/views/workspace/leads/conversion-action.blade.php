@if($conversion)
    <a class="button button-primary" href="{{ route('workspace.conversions.show', \App\Support\FriendlyUrl::id($conversion->public_id, $lead->name ?? null)) }}">Open client &amp; project</a>
@elseif($convertibleQuotation && $canConvert)
    <a class="button button-primary" href="{{ route('workspace.conversions.create', $convertibleQuotation) }}">{{ $label }}</a>
@else
    <x-button type="button" primary disabled>{{ $label }}</x-button>
@endif