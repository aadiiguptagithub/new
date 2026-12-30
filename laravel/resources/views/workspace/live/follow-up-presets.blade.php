<fieldset class="stack drawer-choice-group">
    <legend>Quick due times (IST)</legend>
    <div class="row">
        @foreach(['2h' => 'In 2 hours', 'tomorrow10' => 'Tomorrow 10 AM', 'tomorrow16' => 'Tomorrow 4 PM', 'monday' => 'Next Monday'] as $preset => $label)
            <x-button type="button" data-follow-up-preset="{{ $preset }}">{{ $label }}</x-button>
        @endforeach
    </div>
</fieldset>
