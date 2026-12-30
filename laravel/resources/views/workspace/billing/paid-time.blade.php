{{-- What the days already paid for are worth on the plan the customer is looking at. Needs: $paidTime (PaidTimeLeft), $target. --}}
@use('App\Domain\Entitlements\BillingCycle')
@use('App\Support\DisplayTime')
<div class="notice ab-paid-time">
    <strong>Your {{ $paidTime->plan }} plan is paid for {{ $paidTime->days() }} more {{ $paidTime->days() === 1 ? 'day' : 'days' }}. That money is not lost.</strong>
    <p>It is turned into days of {{ $target->name }}, and the time you buy now is added after them:</p>
    <ul>
        @foreach(BillingCycle::VALUES as $option)
            @continue((int) ($target->{BillingCycle::amountColumn($option)} ?? 0) < 100)
            <li>{{ BillingCycle::label($option) }}: {{ number_format($paidTime->daysOn($target, $option)) }} days + {{ strtolower(BillingCycle::paymentTerm($option)) }}, until about <strong>{{ DisplayTime::format($paidTime->untilWithPeriod($target, $option), 'd M Y') }}</strong></li>
        @endforeach
    </ul>
</div>
