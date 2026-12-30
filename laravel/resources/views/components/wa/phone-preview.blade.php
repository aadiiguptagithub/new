{{-- A neutral phone frame. Supports *bold*, _italic_, ~strike~ and {{1}} samples, all escaped first. --}}
@props(['body' => '', 'header' => null, 'headerText' => null, 'footer' => null, 'buttons' => [], 'samples' => [], 'label' => 'Message preview'])
@php
    $html = e($body);
    $html = preg_replace(['/\*([^*\n]+)\*/u', '/(?<![\p{L}\p{N}_])_([^_\n]+)_(?![\p{L}\p{N}_])/u', '/~([^~\n]+)~/u'], ['<strong>$1</strong>', '<em>$1</em>', '<s>$1</s>'], $html);
    $html = preg_replace_callback('/\{\{(\d+)\}\}/', fn (array $match): string => '<span class="wa-variable">'.e($samples[(int) $match[1]] ?? $match[0]).'</span>', (string) $html);
@endphp
<figure {{ $attributes->class('wa-phone') }}>
    <figcaption class="sr-only">{{ $label }}</figcaption>
    <div class="wa-phone-bar" aria-hidden="true"><span class="wa-avatar" data-size="sm" data-hue="2">YS</span><strong>Your studio</strong></div>
    <div class="wa-phone-screen" data-wa-phone-screen>
        @if($body === '' && ! $header)
            <p class="wa-phone-blank">Your message appears here as you write it.</p>
        @else
            <div class="wa-bubble">
                @if($header === 'text')<p class="wa-bubble-title">{{ $headerText }}</p>
                @elseif($header)<div class="wa-bubble-media"><x-icon :name="match ($header) { 'image' => 'image', 'video' => 'play', default => 'file' }" /><span>{{ ucfirst($header) }}</span></div>@endif
                <p class="wa-bubble-body">{!! $html !!}</p>
                @if($footer)<p class="wa-bubble-foot">{{ $footer }}</p>@endif
            </div>
            @if($buttons !== [])<ul class="wa-bubble-buttons">@foreach($buttons as $button)<li>@if($button['type'] !== 'quick_reply')<x-icon :name="$button['type'] === 'phone' ? 'phone' : 'external'" />@endif{{ $button['label'] }}</li>@endforeach</ul>@endif
        @endif
    </div>
</figure>
