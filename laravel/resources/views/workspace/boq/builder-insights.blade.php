<div class="boq-insights">
    <x-card title="Top work categories" description="Where the BOQ budget is going">
        <div class="boq-category-list" data-boq-categories>
            @forelse($boq['category_totals'] as $category => $amount)
                <div class="boq-category-meter">
                    <div><span>{{ $category }}</span><strong>{{ $money($amount) }}</strong></div>
                    <progress class="boq-progress" value="{{ $amount }}" max="{{ max(1, $totals['subtotal_minor']) }}" aria-label="{{ $category }}"></progress>
                </div>
            @empty
                <p class="muted">Calculate included items to see a breakdown.</p>
            @endforelse
        </div>
    </x-card>
    <x-card title="Project overview" description="Details your quote is built around">
        <dl class="boq-project-facts">
            <div><dt>Project type</dt><dd>{{ $projectOverview['type'] ?? 'Not set' }}</dd></div>
            <div><dt>Area</dt><dd>{{ $projectOverview['area'] === null ? 'Not set' : $projectOverview['area'].' sq.ft' }}</dd></div>
            <div><dt>Quote validity</dt><dd>{{ $projectOverview['valid_until'] ? \Illuminate\Support\Carbon::parse($projectOverview['valid_until'])->format('d M Y') : 'Not set' }}</dd></div>
            <div><dt>Budget guidance</dt><dd data-boq-aggregate="budget_minor">{{ $money($totals['budget_minor']) }}</dd></div>
            <div><dt>Payment schedule</dt><dd>{{ !empty($boq['payment_schedule']) ? count($boq['payment_schedule']).' '.Str::plural('installment', count($boq['payment_schedule'])) : 'Not set' }}</dd></div>
        </dl>
        @if($canEdit)<x-button type="button" data-dialog-open="boq-settings"><x-icon name="edit" />Edit project details</x-button>@endif
    </x-card>
</div>
