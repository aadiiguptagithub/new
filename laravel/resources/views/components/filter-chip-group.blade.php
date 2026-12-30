<fieldset class="chip-group" @if(isset($group['parent'])) data-filter-parent="{{ $group['parent'] }}" @endif
    @if($group['remote'] ?? false) data-filter-remote="{{ $group['name'] }}" @if(empty($group['options'])) hidden @endif @endif>
    <legend>{{ $group['label'] }}</legend><div class="chip-options">
    @foreach($group['options'] as $value => $label)
    <div class="chip-option" @if(isset($group['depends'][$value])) data-parent-values="{{ implode(',', $group['depends'][$value]) }}" @endif>
        <input class="chip-input" type="radio" name="{{ $group['name'] }}" id="{{ $id }}-{{ $group['name'] }}-{{ $loop->index }}" value="{{ $value }}" @checked(($filters[$group['name']] ?? '') === (string) $value)>
        <label class="chip" for="{{ $id }}-{{ $group['name'] }}-{{ $loop->index }}">{{ $label }}</label>
    </div>
    @endforeach
    </div>
</fieldset>
