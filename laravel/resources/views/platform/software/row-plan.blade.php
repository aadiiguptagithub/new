<div class="repeat-row" data-repeat-row>
    <div class="form-grid">
        <label class="field">Plan name<input name="plans[{{ $i }}][name]" value="{{ $row['name'] ?? '' }}" maxlength="60" placeholder="Starter"></label>
        <label class="field">Users<input name="plans[{{ $i }}][users]" value="{{ $row['users'] ?? '' }}" maxlength="40" placeholder="3 Users"></label>
        <label class="field">Price (₹) or words<input name="plans[{{ $i }}][price]" value="{{ $row['price'] ?? '' }}" maxlength="30" placeholder="7999 or Contact us"></label>
        <label class="field">After the price<input name="plans[{{ $i }}][tax]" value="{{ $row['tax'] ?? '' }}" maxlength="20" placeholder="+ GST"></label>
        <label class="field">Period or note<input name="plans[{{ $i }}][period]" value="{{ $row['period'] ?? '' }}" maxlength="80" placeholder="per year"></label>
        <label class="row repeat-check"><input type="checkbox" name="plans[{{ $i }}][popular]" value="1" @checked($row['popular'] ?? false)> Mark as "Most popular"</label>
    </div>
    <label class="field">What is included (one per line)<textarea name="plans[{{ $i }}][features]" rows="4">{{ is_array($row['features'] ?? '') ? implode("\n", $row['features']) : ($row['features'] ?? '') }}</textarea></label>
    @include('platform.software.row-errors', ['keys' => ["plans.$i.name", "plans.$i.users", "plans.$i.price", "plans.$i.tax", "plans.$i.period", "plans.$i.features", "plans.$i.features.*"]])
    @include('platform.software.row-buttons')
</div>
