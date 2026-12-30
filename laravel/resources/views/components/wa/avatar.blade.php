@props(['name', 'size' => 'md'])
@php($initials = mb_strtoupper(collect(preg_split('/[\s.]+/', $name))->filter()->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->join('')))
<span {{ $attributes->class('wa-avatar') }} data-hue="{{ array_sum(unpack('C*', $name)) % 6 }}" data-size="{{ $size }}" title="{{ $name }}" aria-hidden="true">{{ $initials }}</span>
