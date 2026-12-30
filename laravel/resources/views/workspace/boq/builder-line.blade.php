@php
    $result = $line['result'];
    $friendlyScopeId = $friendlyScope ?? \App\Support\FriendlyUrl::ref($boqReference ?? null, $boq['scope'], $boq['lead']['name'] ?? null, $boq['name']);
    $friendlyLineId = \App\Support\FriendlyUrl::id($line['line'], $line['name']);
    $editUrl = route('workspace.boq.item.edit', [$friendlyScopeId, $friendlyLineId]);
    $copyUrl = route('workspace.boq.item.copy', [$friendlyScopeId, $friendlyLineId]);
    $calcUrl = $canEdit ? null : route('workspace.boq.calculations.show', [$friendlyScopeId, $friendlyLineId]);
    $decimal = fn ($value) => str_contains((string) $value, '.') ? rtrim(rtrim((string) $value, '0'), '.') : (string) $value;
    $quantity = $result['measured_quantity'] ?? $line['quantity'];
    $material = $result['rates']['material_rate_minor'] ?? $line['material_rate_minor'];
    $labour = $result['rates']['labour_rate_minor'] ?? $line['labour_rate_minor'];
    $markup = $result['markup_percent'] ?? ($workspaceDefaults['markup_percent'] ?? '0');
    $unitRate = $result ? \App\Domain\Boq\CostingEngine::unitRate($result, $result['billable_quantity']) : null;
    $lineTotal = $line['included'] ? ($result['subtotal_minor'] ?? 0) : 0;
    $direct = \App\Domain\Boq\BoqLineEditor::hasDirectQuantity($line['inputs']);
@endphp
<tr @class(['boq-data-row', 'boq-excluded' => ! $line['included']]) data-boq-line="{{ $line['line'] }}"
    data-boq-trade="{{ $line['trade'] }}" data-boq-line-total="{{ $lineTotal }}" data-boq-included="{{ (int) $line['included'] }}"
    @isset($tableParent) data-boq-parent="{{ $tableParent }}" @endisset>
    <td>
        @if($canEdit)
            <form method="post" action="{{ route('workspace.boq.mutate', [$boq['scope'], 'line']) }}">
                @include('workspace.boq.template-controls')
                <input type="hidden" name="line" value="{{ $line['line'] }}">
                <input type="hidden" name="group" value="{{ $line['group'] }}">
                <input type="hidden" name="included" value="{{ $line['included'] ? '0' : '1' }}">
                <button class="boq-include" role="checkbox" aria-checked="{{ $line['included'] ? 'true' : 'false' }}" title="Include in quotation" aria-label="Include {{ $line['name'] }} in quotation">@if($line['included'])<x-icon name="material-check" />@endif</button>
            </form>
        @else
            {{ $line['included'] ? 'Yes' : 'No' }}
        @endif
    </td>
    <th scope="row">
        @if(!empty($line['image']))
            <div class="boq-line-item-media">
                <img class="boq-line-thumb" src="{{ $line['image'] }}" alt="{{ $line['name'] }}" width="38" height="38" loading="lazy">
                <div class="boq-line-copy">
                    <strong>{{ $line['name'] }}</strong>
                    <small class="boq-specification" title="{{ $line['specification'] }}">{{ $line['specification'] }}</small>
                    <small class="boq-item-reference">{{ $line['code'] }} · {{ $rooms->get($roomFor[$line['group']] ?? '')['name'] ?? $line['room'] }}@if($line['brand']) · {{ $line['brand'] }}@endif</small>
                    @unless($line['included'])<small>Excluded</small>@endunless
                </div>
            </div>
        @else
            <strong>{{ $line['name'] }}</strong><small class="boq-specification" title="{{ $line['specification'] }}">{{ $line['specification'] }}</small><small class="boq-item-reference">{{ $line['code'] }} · {{ $rooms->get($roomFor[$line['group']] ?? '')['name'] ?? $line['room'] }}@if($line['brand']) · {{ $line['brand'] }}@endif</small>@unless($line['included'])<small>Excluded</small>@endunless
        @endif
    </th>
    <td><span class="boq-trade-badge" title="{{ $line['trade'] }}">{{ $line['trade'] }}</span></td>
    <td class="boq-unit">{{ $line['unit'] }}</td>
    @foreach([
        'quantity' => ['Qty', $decimal($quantity), $direct],
        'material_rate' => ['Material rate', $decimal(bcdiv((string) $material, '100', 2)), true],
        'labour_rate' => ['Labour rate', $decimal(bcdiv((string) $labour, '100', 2)), true],
        'markup_percent' => ['Markup', $decimal($markup), true],
    ] as $name => [$label, $value, $editable])
        <td>
            @if($canEdit && $editable)
                <input class="boq-cell-input" type="text" inputmode="decimal" aria-label="{{ $label }} for {{ $line['name'] }}" maxlength="20"
                    data-boq-price-field="{{ $name }}" value="{{ $value }}">
            @elseif($canEdit)
                <a class="boq-cell-input boq-takeoff-quantity" href="{{ $editUrl }}" data-no-soft-nav data-boq-item-open="{{ $line['line'] }}" title="Edit measured quantity in takeoff">{{ $value }}</a>
            @else
                {{ $value }}
            @endif
        </td>
    @endforeach
    <td class="boq-sale-rate" data-boq-sale @if($unitRate !== null) data-boq-money="{{ $unitRate }}" @endif>{{ $unitRate === null ? '—' : $money($unitRate) }}</td>
    <td class="boq-amount" data-boq-amount @if(! $line['included'] || $result) data-boq-money="{{ $lineTotal }}" @endif>@if(! $line['included'] || $result){{ $money($lineTotal) }}@elseif($canEdit)<a class="button" href="{{ $editUrl }}" data-no-soft-nav data-boq-item-open="{{ $line['line'] }}">Calculate</a>@else Calculate @endif</td>
    <td><div class="boq-row-actions">
        @if($canEdit)
            {{-- Both open over this page; their addresses stay for a new tab. --}}
            <a class="button button-icon" title="Edit item" aria-label="Edit {{ $line['name'] }}" href="{{ $editUrl }}" data-no-soft-nav data-boq-item-open="{{ $line['line'] }}"><x-icon name="edit" /></a>
            <a class="button button-icon" title="Duplicate item" aria-label="Duplicate {{ $line['name'] }}" href="{{ $copyUrl }}" data-no-soft-nav data-boq-item-open="{{ $line['line'] }}" data-boq-item-copy><x-icon name="copy" /></a>
            <x-button type="button" class="button-icon" title="Remove item" :aria-label="'Remove '.$line['name']" data-dialog-open="remove-boq-item" :data-remove-boq-line="$line['line']" :data-remove-boq-name="$line['name']"><x-icon name="trash" /></x-button>
        @else
            <a class="button button-icon" title="Calculation history" aria-label="Calculation history for {{ $line['name'] }}" href="{{ $calcUrl }}"><x-icon name="clock" /></a>
        @endif
    </div></td>
</tr>
