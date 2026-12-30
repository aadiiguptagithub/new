{{-- The form of an enquiry: one page, or the steps of a wizard. drawFields() in js/widget/form.js draws the same for the
     popup. All steps are on the page, so a wizard also works without scripts; js/widget/wizard.js shows one at a time. --}}
@props(['widget', 'typed' => [], 'refused' => [], 'preview' => false])
@php
    $steps = $widget['steps'];
    $total = count($steps) + 1;
    // After a refusal the first step with a mistake is open.
    $open = count($steps);
    foreach ($steps as $index => $step) {
        if ($refused === [] || array_intersect($refused, array_map(fn (array $field): string => 'answers.'.$field['key'], $step['fields'])) !== []) {
            $open = $index;
            break;
        }
    }
@endphp
<form {{ $attributes->class(['pw-form', 'is-first' => $steps !== [] && $open === 0, 'is-last' => $steps !== [] && $open === $total - 1])->merge($steps === [] ? [] : ['data-wizard' => '']) }}>
    {{ $slot }}
    @if($steps !== [])
        <div class="pw-progress">
            <p class="pw-progress-text" aria-live="polite">Step {{ $open + 1 }} of {{ $total }}</p>
            <div class="pw-progress-bar" aria-hidden="true">
                @for($bar = 0; $bar < $total; $bar++)<i @class(['is-done' => $bar <= $open])></i>@endfor
            </div>
        </div>
        @foreach($steps as $index => $step)
            <fieldset @class(['pw-step', 'is-current' => $index === $open]) data-wizard-step>
                <legend class="pw-step-title" tabindex="-1">{{ $step['title'] }}</legend>
                @foreach($step['fields'] as $field)
                    <x-widget-field :$field cards :value="$typed['answers'][$field['key']] ?? ''" :invalid="in_array('answers.'.$field['key'], $refused, true)" :$preview />
                @endforeach
            </fieldset>
        @endforeach
        <fieldset @class(['pw-step', 'is-current' => $open === $total - 1]) data-wizard-step>
            <legend class="pw-step-title" tabindex="-1">{{ $widget['contactStep'] }}</legend>
    @endif
    <div class="pw-two-col">
        <label class="pw-field">Full name *
            <input class="pw-control" name="name" maxlength="120" @required(! $preview) autocomplete="name" placeholder="Your full name" value="{{ $typed['name'] ?? '' }}" @if(in_array('name', $refused, true)) aria-invalid="true" @endif>
        </label>
        <label class="pw-field">Phone number *
            <input class="pw-control" name="phone" type="tel" maxlength="24" autocomplete="tel" placeholder="+91 98765 43210" value="{{ $typed['phone'] ?? '' }}" @if(in_array('phone', $refused, true)) aria-invalid="true" @endif>
        </label>
    </div>
    <label class="pw-field">Email address
        <input class="pw-control" name="email" type="email" maxlength="254" autocomplete="email" placeholder="you@example.com" value="{{ $typed['email'] ?? '' }}" @if(in_array('email', $refused, true)) aria-invalid="true" @endif>
    </label>
    @if($steps === [])
        @foreach($widget['fields'] as $field)
            <x-widget-field :$field :value="$typed['answers'][$field['key']] ?? ''" :invalid="in_array('answers.'.$field['key'], $refused, true)" :$preview />
        @endforeach
    @endif
    <label class="pw-check">
        @if($preview)
            <input type="checkbox" checked>
        @else
            <input type="checkbox" name="consent" value="1" required @checked($typed['consent'] ?? false)>
        @endif
        <span>I consent to my details being used to respond to this enquiry *</span>
    </label>
    @if($steps !== [])
        </fieldset>
    @endif
    <div class="pw-nav">
        @if($steps !== [])
            <button type="button" class="pw-back" data-wizard-back>Back</button>
            <button type="button" class="pw-submit pw-next" data-wizard-next>Continue</button>
        @endif
        @if($preview)
            <button type="button" class="pw-submit pw-send" @if($preview === 'dialog') data-dialog-close @endif>{{ $widget['button'] }}</button>
        @else
            <button type="submit" class="pw-submit pw-send">{{ $widget['button'] }}</button>
        @endif
    </div>
</form>
