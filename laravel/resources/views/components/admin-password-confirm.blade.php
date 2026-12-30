{{-- always: this action asks for the password even when the SaaS admin switched the check off. --}}
@props(['id' => 'admin-confirm-password', 'label' => null, 'compact' => false, 'always' => false])
@php
    $isPlatform = auth()->user() instanceof \App\Domain\Identity\Models\PlatformUser;
    $resolvedLabel = $label ?? ($isPlatform ? 'Super Admin password to confirm save' : 'Account password to confirm');
    $passwordConfirmedAt = (int) session('password_confirmed_at');
    $recentlyConfirmed = $passwordConfirmedAt >= now()->subMinutes(5)->timestamp;
@endphp
@if(! $isPlatform || $always || app(\App\Domain\Platform\Actions\PlatformSettings::class)->requiresPlatformPassword())
<div @class(['admin-pass-confirm', 'is-compact' => $compact])>
    <div class="admin-pass-head">
        <label class="admin-pass-label" for="{{ $id }}">
            <x-icon name="shield" />
            <span>{{ $resolvedLabel }}</span>
        </label>
        <span @class(['admin-pass-pill', 'is-verified' => $recentlyConfirmed])>
            {{ $recentlyConfirmed ? 'Session verified · Optional' : 'Password required' }}
        </span>
    </div>
    <input
        id="{{ $id }}"
        type="password"
        name="admin_password"
        autocomplete="current-password"
        maxlength="255"
        placeholder="{{ $recentlyConfirmed ? 'Session recently confirmed — or enter password anytime' : 'Enter your current password' }}"
        @if(! $recentlyConfirmed) required @endif
        @error('admin_password') aria-invalid="true" @enderror
    >
    @error('admin_password')
        <p class="field-error" role="alert">{{ $message }}</p>
    @enderror
</div>

@endif
