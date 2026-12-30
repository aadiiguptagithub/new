{{-- $current counts from 1. $error marks a step that needs fixing. wa-ui.js moves the states in a wizard. --}}
@props(['steps', 'current' => 1, 'error' => null, 'label' => 'Progress'])
<nav aria-label="{{ $label }}" {{ $attributes }}>
    <ol class="wa-stepper" data-wa-stepper>
        @foreach($steps as $step)
            @php($stepState = match (true) { $error === $loop->iteration => 'error', $loop->iteration < $current => 'done', $loop->iteration === $current => 'current', default => 'next' })
            <li data-state="{{ $stepState }}" @if($loop->iteration === $current) aria-current="step" @endif>
                <span class="wa-step-mark" aria-hidden="true"><x-icon name="check" /><x-icon name="warning" /><b>{{ $loop->iteration }}</b></span>
                <span class="wa-step-label">{{ $step }}<span class="sr-only" data-wa-step-note>{{ ['done' => ' (done)', 'error' => ' (needs fixing)'][$stepState] ?? '' }}</span></span>
            </li>
        @endforeach
    </ol>
</nav>
