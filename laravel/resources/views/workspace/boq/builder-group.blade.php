@if(isset($visibleGroups[$group['group']]))
    @php
        $depth = $group['depth'];
        $parentGroup = $group['parent'];
        $directLines = $groupLines->get($group['group'], collect());
        $childGroups = $groupChildren->get($group['group'], collect());
        $collapsedTarget = $group['group'];
        $total = $groupTotals[$collapsedTarget] ?? 0;
        $count = $groupCounts[$collapsedTarget] ?? 0;
        $groupClass = $depth === 0 ? 'boq-room-row' : ($depth === 1 ? 'boq-work-row' : 'boq-subgroup-row');
    @endphp
    <tr class="boq-group-row {{ $groupClass }}" data-boq-group="{{ $collapsedTarget }}" data-boq-depth="{{ min($depth, 5) }}"
        @if($parentGroup) data-boq-parent="{{ $parentGroup }}" @endif>
        <td colspan="11">
            <div>
                <button type="button" class="button button-icon boq-collapse" data-boq-collapse="{{ $collapsedTarget }}"
                    aria-expanded="true" title="Open or close this group" aria-label="Collapse {{ $group['name'] }}" data-group-label="{{ $group['name'] }}"><x-icon name="chevron" /></button>
                <x-icon :name="$depth === 0 ? 'home' : ($depth === 1 ? 'layers' : 'forward')" />
                <strong>{{ $group['name'] }}</strong>
                <span>{{ $count }} {{ Str::plural('item', $count) }}</span>
                <b data-boq-group-total="{{ $collapsedTarget }}" data-boq-money="{{ $total }}">{{ $money($total) }}</b>
                @if($canEdit && $depth === 0)
                    <span class="boq-room-row-actions">
                        @if($canAdd)
                            <button type="button" class="boq-room-quick-btn" data-dialog-open="boq-item" data-preset-boq-room="{{ $collapsedTarget }}" title="Add item to {{ $group['name'] }}">+ Item</button>
                        @endif
                        <button
                            type="button"
                            class="boq-room-quick-btn boq-room-quick-delete"
                            data-dialog-open="delete-boq-room-confirm"
                            data-delete-room-id="{{ $collapsedTarget }}"
                            data-delete-room-name="{{ $group['name'] }}"
                            data-delete-room-items="{{ $count }}"
                            aria-label="Delete {{ $group['name'] }}"
                            title="Delete {{ $group['name'] }}"
                        ><x-icon name="trash" /></button>
                    </span>
                @endif
            </div>
        </td>
    </tr>
    @if($depth === 0 && $group['type'] === 'room')
        @foreach($directLines->groupBy('trade') as $tradeName => $tradeLines)
            @php($tradeKey = 'trade-'.sha1($collapsedTarget.'|'.$tradeName))
            @include('workspace.boq.builder-derived-group', [
                'heading' => $tradeName, 'groupKey' => $tradeKey, 'groupParent' => $collapsedTarget,
                'groupItems' => $tradeLines, 'groupDepth' => 1,
            ])
            @foreach($tradeLines->groupBy('subcategory') as $subcategory => $subcategoryLines)
                @if(filled($subcategory))
                    @php($subcategoryKey = 'subcategory-'.sha1($tradeKey.'|'.$subcategory))
                    @include('workspace.boq.builder-derived-group', [
                        'heading' => $subcategory, 'groupKey' => $subcategoryKey, 'groupParent' => $tradeKey,
                        'groupItems' => $subcategoryLines, 'groupDepth' => 2,
                    ])
                @endif
                @foreach($subcategoryLines as $line)
                    @include('workspace.boq.builder-line', ['tableParent' => filled($subcategory) ? $subcategoryKey : $tradeKey])
                @endforeach
            @endforeach
        @endforeach
    @else
        @foreach($directLines as $line)@include('workspace.boq.builder-line', ['tableParent' => $collapsedTarget])@endforeach
    @endif
    @foreach($childGroups as $group)@include('workspace.boq.builder-group')@endforeach
@endif
