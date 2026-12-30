@props(['items' => []])
{{-- A row of number cards, four in a row (kpi-cards.css). Give the cards as items, or put <x-kpi-card> tags inside. --}}
<section {{ $attributes->class('kpi-cards') }}>
    @foreach($items as $item)
        <x-kpi-card
            :label="$item['label']"
            :value="$item['value']"
            :note="$item['note'] ?? null"
            :icon="$item['icon'] ?? 'chart'"
            :tone="$item['tone'] ?? null"
            :href="$item['href'] ?? null"
            :badge="$item['badge'] ?? null"
            :aggregate="$item['aggregate'] ?? null"
        />
    @endforeach
    {{ $slot }}
</section>
