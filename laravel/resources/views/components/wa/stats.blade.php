{{-- items: label, value, context, icon, tone (success, danger, warning) --}}
@props(['items', 'label' => 'Summary'])
<dl class="wa-stats" aria-label="{{ $label }}">
    @foreach($items as $item)
        <div class="wa-stat" data-tone="{{ $item['tone'] ?? 'neutral' }}"><dt>{{ $item['label'] }}<span class="wa-stat-icon"><x-icon :name="$item['icon']" /></span></dt><dd><strong>{{ $item['value'] }}</strong><span>{{ $item['context'] }}</span></dd></div>
    @endforeach
</dl>
