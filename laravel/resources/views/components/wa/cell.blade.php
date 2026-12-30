@props(['label', 'head' => false])
@if($head)<th role="rowheader" scope="row" {{ $attributes }}>{{ $slot }}</th>@else<td role="cell" data-label="{{ $label }}" {{ $attributes }}><div class="wa-cell">{{ $slot }}</div></td>@endif
