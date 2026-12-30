<ul class="wd-tasks">
    @foreach($steps as $step)
        <li @class(['is-done' => $step['done']])>
            <a href="{{ route($step['route']) }}"><i class="wd-check" aria-hidden="true">@if($step['done'])<x-icon name="check" />@endif</i><span>{{ $step['label'] }}@if($step['done'])<span class="sr-only"> (done)</span>@endif</span></a>
        </li>
    @endforeach
</ul>
