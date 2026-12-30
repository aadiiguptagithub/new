@props(['period', 'query', 'label'])
{{-- The same period as the one in the page header, close to the card that is being read. --}}
<form method="get" action="{{ route('workspace.home') }}" class="wd-card-period">
    @foreach($query as $name => $value)
        @if($name !== 'period')<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif
    @endforeach
    <select name="period" aria-label="{{ $label }}" data-auto-submit-select>
        @foreach(\App\Domain\Dashboard\DashboardPeriod::OPTIONS as $key => $name)
            <option value="{{ $key }}" @selected($period->key === $key)>{{ $name }}</option>
        @endforeach
    </select>
</form>
