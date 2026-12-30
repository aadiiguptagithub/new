{{-- Bank account of the SaaS admin + the form to send the transaction ID and screenshot. Needs: $target, $bankAccount, $key, $saleTax, optional $defaultCycle. --}}
@use('App\Domain\Entitlements\BillingCycle')
@use('App\Domain\Entitlements\PlanPrice')
@php
    $mine = old('bank_form') === $key;
    $cycles = array_values(array_filter(BillingCycle::VALUES, fn (string $option): bool => (int) ($target->{BillingCycle::amountColumn($option)} ?? 0) >= 100));
    $chosenCycle = $mine ? (string) old('cycle') : ($defaultCycle ?? 'monthly');
    // The company keeps the cycle it is already on, even when its price is worked out from the monthly one.
    if (isset($defaultCycle) && ! in_array($defaultCycle, $cycles, true)) {
        $cycles[] = $defaultCycle;
    }
    $chosenCycle = in_array($chosenCycle, $cycles, true) ? $chosenCycle : ($cycles[0] ?? 'monthly');
    $rows = array_filter([
        'Account holder' => $bankAccount['holder'],
        'Bank' => $bankAccount['bank'].($bankAccount['branch'] !== '' ? ', '.$bankAccount['branch'] : ''),
        'Account number' => $bankAccount['number'],
        'IFSC code' => $bankAccount['ifsc'],
        'Account type' => $bankAccount['type'] !== '' ? ucfirst($bankAccount['type']).' account' : '',
    ]);
@endphp
<div class="ab-bank-pay" data-bank-pay>
    <ol class="ab-bank-steps">
        <li>Transfer the amount to this account by NEFT, IMPS or RTGS.</li>
        <li>Send the transaction ID and screenshot below. It opens a support chat.</li>
        <li>We verify it within 24 hours and your plan starts.</li>
    </ol>
    <dl class="ab-bank-details" aria-label="Bank account for the transfer">
        @foreach($rows as $label => $value)
            <div>
                <dt>{{ $label }}</dt>
                <dd>
                    <span>{{ $value }}</span>
                    @if(in_array($label, ['Account holder', 'Account number', 'IFSC code'], true))
                        <button type="button" class="ab-bank-copy" data-copy-text="{{ $value }}" aria-label="Copy {{ strtolower($label) }}">Copy</button>
                    @endif
                </dd>
            </div>
        @endforeach
    </dl>
    @if($manualPaymentInstructions !== '')
        <p class="ab-bank-note">{!! nl2br(e($manualPaymentInstructions)) !!}</p>
    @endif
    <form method="post" action="{{ route('workspace.billing.bank-transfer') }}" enctype="multipart/form-data" class="stack" data-submit-once>
        @csrf
        <input type="hidden" name="bank_form" value="{{ $key }}">
        <input type="hidden" name="request_key" value="{{ $mine && \Illuminate\Support\Str::isUuid((string) old('request_key')) ? old('request_key') : \Illuminate\Support\Str::uuid() }}">
        <input type="hidden" name="plan_version" value="{{ $target->public_id }}">
        <label class="field">Amount to transfer
            <select name="cycle" required>
                @foreach($cycles as $option)
                    <option value="{{ $option }}" @selected($option === $chosenCycle)>₹{{ PlanPrice::formatIndian($saleTax->total($target->amountForCycle($option))) }} · {{ BillingCycle::label($option) }} ({{ BillingCycle::paymentTerm($option) }}){{ $saleTax->on() ? ' · '.$saleTax->breakup($target->amountForCycle($option)) : '' }}</option>
                @endforeach
            </select>
            @if($mine) @error('cycle')<span class="field-error" role="alert">{{ $message }}</span>@enderror @endif
        </label>
        <div class="field">
            <label for="bank-txn-{{ $key }}">Transaction ID / UTR</label>
            <input id="bank-txn-{{ $key }}" name="transaction_id" type="text" required minlength="6" maxlength="80" autocomplete="off" placeholder="e.g. HDFCN52026122312345" value="{{ $mine ? old('transaction_id') : '' }}" @if($mine) @error('transaction_id') aria-invalid="true" @enderror @endif>
            @if($mine) @error('transaction_id')<p class="field-error" role="alert">{{ $message }}</p>@enderror @endif
        </div>
        <div class="field">
            <label for="bank-proof-{{ $key }}">Payment screenshot</label>
            <input id="bank-proof-{{ $key }}" name="proof" type="file" required accept="image/png,image/jpeg,image/webp" aria-describedby="bank-proof-hint-{{ $key }}" @if($mine) @error('proof') aria-invalid="true" @enderror @endif>
            <small class="muted" id="bank-proof-hint-{{ $key }}">JPG, PNG or WebP, up to 4 MB.</small>
            @if($mine) @error('proof')<p class="field-error" role="alert">{{ $message }}</p>@enderror @endif
        </div>
        <label class="field">Message (optional)
            <textarea name="note" rows="2" maxlength="1000" placeholder="Anything we should know about this payment">{{ $mine ? old('note') : '' }}</textarea>
        </label>
        @if($mine) @error('plan_version')<p class="field-error" role="alert">{{ $message }}</p>@enderror @endif
        <div><x-button primary>Send payment details</x-button></div>
    </form>
</div>
