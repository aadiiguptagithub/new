<div class="repeat-row" data-repeat-row>
    <label class="field">Question<input name="faqs[{{ $i }}][q]" value="{{ $row['q'] ?? '' }}" maxlength="160"></label>
    <label class="field">Answer<textarea name="faqs[{{ $i }}][a]" rows="2" maxlength="600">{{ $row['a'] ?? '' }}</textarea></label>
    @include('platform.software.row-errors', ['keys' => ["faqs.$i.q", "faqs.$i.a"]])
    @include('platform.software.row-buttons')
</div>
