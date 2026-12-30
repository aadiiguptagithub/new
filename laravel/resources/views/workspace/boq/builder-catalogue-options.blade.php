@use('App\Domain\Entitlements\PlanPrice')
@php
    $categoryIds = $categories->keyBy('id');
    $subcategoryIds = $subcategories->keyBy('id');
    $rateInput = fn ($value) => str_replace(',', '', PlanPrice::format((int) $value));
    $chosenRate = $chosenRate ?? null;
@endphp
@foreach($catalogue->groupBy(fn ($item) => $categoryIds->get($item->category_id)?->name ?? 'General items') as $catGroupName => $catItems)
    <optgroup label="{{ $catGroupName }}">
        @foreach($catItems as $item)
            @php($rate = $item->currentVersion)
            @if($rate)
                <option value="{{ $rate->public_id }}" @selected($chosenRate === $rate->public_id)
                    data-name="{{ $rate->name }}" data-code="{{ $item->code }}" data-specification="{{ $rate->specification }}"
                    data-material="{{ $rateInput($rate->material_rate_minor) }}" data-labour="{{ $rateInput($rate->labour_rate_minor) }}"
                    data-unit-id="{{ $rate->unit?->public_id }}" data-category-id="{{ $categoryIds->get($item->category_id)?->public_id }}"
                    data-subcategory-id="{{ $subcategoryIds->get($item->subcategory_id)?->public_id }}" data-waste="{{ bcdiv((string) $rate->default_waste_bps, '100', 2) }}">
                    {{ $rate->name }} (₹{{ $rate->compositePrice() }}/{{ $rate->unit?->code ?? 'unit' }}{{ \App\Domain\Ai\AiRateMark::has($rate->specification) ? ' · AI estimate' : '' }})
                </option>
            @endif
        @endforeach
    </optgroup>
@endforeach
