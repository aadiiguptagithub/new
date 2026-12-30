{{-- Shows which number a record belongs to, and whether it is the official API or a QR link. --}}
@props(['channel', 'showStatus' => false])
@php
    $official = $channel['type'] === 'official';
    [$statusLabel, $statusTone] = match ($channel['status']) {
        'connected' => ['Connected', 'success'],
        'connecting' => ['Connecting', 'warning'],
        'disconnected' => ['Disconnected', 'neutral'],
        'paused' => ['Paused', 'neutral'],
        default => ['Needs attention', 'danger'],
    };
@endphp
<span {{ $attributes->class('wa-channel') }} data-type="{{ $channel['type'] }}"><x-icon :name="$official ? 'shield' : 'qr'" /><span class="wa-channel-name">{{ $channel['name'] }}</span><span class="wa-channel-type">{{ $official ? 'Official' : 'QR' }}</span>@if($showStatus)<span class="wa-channel-status" data-tone="{{ $statusTone }}">{{ $statusLabel }}</span>@endif</span>
