<div class="repeat-row" data-repeat-row>
    <div class="form-grid">
        <label class="field">Figure<input name="highlights[{{ $i }}][value]" value="{{ $row['value'] ?? '' }}" maxlength="24" placeholder="16+"></label>
        <label class="field">Text below it<input name="highlights[{{ $i }}][label]" value="{{ $row['label'] ?? '' }}" maxlength="60" placeholder="Lead sources connected"></label>
    </div>
    @include('platform.software.row-errors', ['keys' => ["highlights.$i.value", "highlights.$i.label"]])
    @include('platform.software.row-buttons')
</div>
