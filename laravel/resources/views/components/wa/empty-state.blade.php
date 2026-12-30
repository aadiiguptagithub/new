@props(['title', 'text', 'icon' => null, 'tone' => 'empty'])
<div {{ $attributes->class('wa-empty') }} data-tone="{{ $tone }}" @if($tone === 'error') role="alert" @endif>
    @if($icon || $tone === 'error')<span class="wa-empty-icon"><x-icon :name="$icon ?? 'warning'" /></span>@endif
    <h2>{{ $title }}</h2>
    <p>{{ $text }}</p>
    @if($slot->isNotEmpty())<div class="wa-empty-actions">{{ $slot }}</div>@endif
</div>
