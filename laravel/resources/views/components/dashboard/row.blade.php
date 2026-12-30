@props(['icon', 'name', 'note', 'href' => null, 'label' => null, 'remark' => null, 'badge' => null, 'tone' => 'neutral'])
<li class="wd-row-item">
    <span class="wd-row-icon" aria-hidden="true"><x-icon :name="$icon" /></span>
    <div class="wd-row-copy">
        <strong>@if($href)<a href="{{ $href }}">{{ $name }}</a>@else{{ $name }}@endif @if($label)<small>{{ $label }}</small>@endif</strong>
        <p>{{ $note }}</p>
        @if($remark)<p class="wd-row-remark">“{{ Str::limit($remark, 110) }}”</p>@endif
    </div>
    <div class="wd-row-side">{{ $slot }}@if($badge)<x-badge :tone="$tone">{{ $badge }}</x-badge>@endif</div>
</li>
