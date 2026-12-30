@props(['status'])
@php
    [$label, $tone, $icon] = match ($status) {
        'connected' => ['Connected', 'success', 'check'],
        'connecting' => ['Connecting', 'warning', 'clock'],
        'disconnected' => ['Disconnected', 'neutral', 'ban'],
        'attention' => ['Needs attention', 'danger', 'warning'],
        'approved' => ['Approved', 'success', 'check'],
        'completed' => ['Completed', 'success', 'check'],
        'running' => ['Running', 'active', 'play'],
        'pending' => ['In review', 'warning', 'clock'],
        'scheduled' => ['Scheduled', 'neutral', 'calendar'],
        'queued' => ['Waiting', 'neutral', 'clock'],
        'disabled' => ['Switched off', 'danger', 'ban'],
        'sent' => ['Sent', 'neutral', 'send'],
        'delivered' => ['Delivered', 'neutral', 'ticks'],
        'read' => ['Read', 'active', 'ticks'],
        'replied' => ['Replied', 'success', 'message'],
        'draft' => ['Draft', 'neutral', 'edit'],
        'paused' => ['Paused', 'neutral', 'pause'],
        'rejected' => ['Rejected', 'danger', 'ban'],
        'failed' => ['Failed', 'danger', 'warning'],
        default => [ucfirst((string) $status), 'neutral', 'clock'],
    };
@endphp
<span {{ $attributes->class('wa-status') }} data-tone="{{ $tone }}"><x-icon :name="$icon" />{{ $label }}</span>
