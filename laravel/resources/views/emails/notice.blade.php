{{-- A short message: what MailPage made of a plain text, or the lines and the button of a notification. --}}
@php
    $brand ??= \App\Support\MailPage::brand();
    $blocks ??= [
        ...array_map(fn ($line): array => ['text' => $line], $introLines ?? []),
        ...(isset($actionText) ? [['button' => [$actionText, $actionUrl]]] : []),
        ...array_map(fn ($line): array => ['text' => $line], $outroLines ?? []),
    ];
    $first = collect($blocks)->first(fn (array $block): bool => isset($block['text']));
@endphp
<x-mail-page :title="$title ?? $subject" :brand="$brand" :preheader="$first === null ? null : strip_tags((string) $first['text'])">
    @foreach($blocks as $block)
        @if(isset($block['button']))
            <x-mail-button :href="$block['button'][1]" :accent="$brand['accent']">{{ $block['button'][0] }}</x-mail-button>
        @elseif(isset($block['rows']))
            <x-mail-rows :rows="$block['rows']" />
        @else
            <p style="margin:0 0 16px;">{!! nl2br(e($block['text'])) !!}</p>
        @endif
    @endforeach
</x-mail-page>
