@use('App\Domain\Billing\SaleTax')
@use('App\Domain\Entitlements\PlanPrice')
@use('App\Support\GstState')
@php
    $v = $settings['values'];
    $tax = app(SaleTax::class);
    $mode = $tax->mode();
    $state = GstState::code($v['gst_gstin'] ?? null);
    $rupees = fn (int $minor): string => '₹'.PlanPrice::formatIndian($minor);
    $chosen = (string) old('gst_mode', $v['gst_mode'] ?? SaleTax::OFF);
@endphp

<x-kpi-cards aria-label="GST summary" :items="[
    ['label' => 'GST on plans', 'value' => $tax->on() ? $tax->rate().'%' : 'Off', 'note' => match ($mode) { SaleTax::EXTRA => 'Added to the plan price at payment', SaleTax::INCLUDED => 'Already inside the plan price', default => 'Companies pay the plan price only' }, 'icon' => 'receipt', 'tone' => $tax->on() ? 'success' : null],
    ['label' => 'Your GSTIN', 'value' => $state !== null ? $v['gst_gstin'] : 'Not added', 'note' => $state !== null ? GstState::label($state) : 'Needed to switch GST on', 'icon' => 'building'],
    ['label' => 'SAC code', 'value' => ($v['gst_sac'] ?? '') !== '' ? $v['gst_sac'] : 'Not added', 'note' => 'Printed on every tax invoice', 'icon' => 'file'],
    ['label' => 'A plan of ₹1,000', 'value' => $rupees($tax->total(100000)), 'note' => $tax->breakup(100000) ?? 'What the company pays', 'icon' => 'card'],
]" />

<div class="ps-two-col platform-defaults">
    <x-card title="GST on plans" description="Used for online payments, bank transfers, manual payments and their invoices.">
        <form class="stack" method="post" action="{{ route('platform.settings.update', 'tax') }}" data-submit-once>
            @method('PATCH')
            <x-plan-mutation-fields form="platform-settings" :revision="$settings['revision']" />
            <label class="field">GST on plan payments<select name="gst_mode">
                @foreach([SaleTax::OFF => 'No GST: companies pay the plan price', SaleTax::EXTRA => 'Add GST: plan price + GST', SaleTax::INCLUDED => 'Plan prices already include GST'] as $option => $label)
                    <option value="{{ $option }}" @selected($chosen === $option)>{{ $label }}</option>
                @endforeach
            </select>@error('gst_mode')<span class="field-error" role="alert">{{ $message }}</span>@enderror</label>
            <div class="form-grid">
                <x-input name="gst_rate" label="GST rate (%)" :value="$v['gst_rate'] ?? ''" inputmode="decimal" maxlength="5" placeholder="e.g. 18" />
                <x-input name="gst_gstin" label="Your GSTIN" :value="$v['gst_gstin'] ?? ''" maxlength="20" placeholder="e.g. 27ABCDE1234F1Z5" autocomplete="off" />
                <x-input name="gst_legal_name" label="Registered business name" :value="$v['gst_legal_name'] ?? ''" maxlength="160" />
                <x-input name="gst_sac" label="SAC code" :value="$v['gst_sac'] ?? ''" inputmode="numeric" maxlength="8" placeholder="Ask your accountant" />
            </div>
            <label class="field">Registered address<textarea name="gst_address" rows="3" maxlength="400">{{ old('gst_address', $v['gst_address'] ?? '') }}</textarea>@error('gst_address')<span class="field-error" role="alert">{{ $message }}</span>@enderror</label>
            <x-admin-password-confirm id="tax-admin-password" />
            <div class="platform-save-actions"><x-button primary><x-icon name="check" />Save GST settings</x-button></div>
        </form>
    </x-card>

    <x-card title="How it works" description="Please check the rate and the SAC code with your accountant first.">
        <ul class="settings-points muted">
            <li>The price cards on the website and in Plan &amp; Billing say whether GST is added or included.</li>
            <li>A company with a GSTIN of your state gets CGST + SGST on its invoice. A GSTIN of another state gets IGST.</li>
            <li>A company without a GSTIN is billed as if it is in your state. Add its GSTIN on the company page before it pays.</li>
            <li>A change here is used for new payments only. Old payments and invoices stay as they are.</li>
            <li>Automatic Razorpay payments that already run keep their amount.</li>
        </ul>
    </x-card>
</div>
