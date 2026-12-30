@props(['tone' => 'success'])
<span {{ $attributes->class(['badge', 'badge-neutral' => $tone === 'neutral', 'badge-warning' => $tone === 'warning', 'badge-danger' => $tone === 'danger']) }}>{{ $slot }}</span>
