@php($clock = now('Asia/Kolkata'))
<div class="header-clock-group">
    <span class="header-clock-icon" aria-hidden="true"><x-icon name="calendar" /></span>
    <time class="header-clock" data-header-clock datetime="{{ $clock->toIso8601String() }}" title="India Standard Time">
        <small data-clock-date>{{ $clock->format('D, d M, Y') }}</small>
        <strong data-clock-time>{{ $clock->format('h:i a') }}</strong>
    </time>
</div>
