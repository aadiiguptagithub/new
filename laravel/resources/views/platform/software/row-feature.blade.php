<div class="repeat-row" data-repeat-row>
    <div class="form-grid">
        <label class="field">Feature title<input name="features[{{ $i }}][title]" value="{{ $row['title'] ?? '' }}" maxlength="80" placeholder="BOQ builder"></label>
        <label class="field">Icon
            <select name="features[{{ $i }}][icon]">
                @foreach($icons as $value => $label)<option value="{{ $value }}" @selected(($row['icon'] ?? 'layers') === $value)>{{ $label }}</option>@endforeach
            </select>
        </label>
    </div>
    <label class="field">Short description<textarea name="features[{{ $i }}][text]" rows="2" maxlength="300">{{ $row['text'] ?? '' }}</textarea></label>
    <label class="field">Points (one per line)<textarea name="features[{{ $i }}][points]" rows="3">{{ is_array($row['points'] ?? '') ? implode("\n", $row['points']) : ($row['points'] ?? '') }}</textarea></label>
    @include('platform.software.row-errors', ['keys' => ["features.$i.title", "features.$i.text", "features.$i.points", "features.$i.points.*"]])
    @include('platform.software.row-buttons')
</div>
