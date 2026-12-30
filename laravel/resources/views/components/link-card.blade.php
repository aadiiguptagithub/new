{{-- One line that leads somewhere else: what it is on the left, the button on the right. --}}
@props(['icon', 'title', 'text'])
<section {{ $attributes->class('card link-card') }}>
    <span class="link-card-icon" aria-hidden="true"><x-icon :name="$icon" /></span>
    <div class="link-card-copy">
        <h2>{{ $title }}</h2>
        <p class="muted">{{ $text }}</p>
    </div>
    {{ $slot }}
</section>
