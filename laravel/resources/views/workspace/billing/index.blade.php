@use('App\Domain\Entitlements\Models\PlanVersion')
@use('App\Domain\Entitlements\PlanPrice')
@use('App\Domain\WhatsApp\WhatsAppModule')
@php
    $res = $quota['resources'] ?? [];
    $seatsUsed = (int) ($res['seats']['used'] ?? 1);
    $seatsLimit = (int) ($res['seats']['limit'] ?? ($version?->seat_limit ?? 0));
    $projUsed = (int) ($res['projects']['used'] ?? 0);
    $projLimit = (int) ($res['projects']['limit'] ?? ($version?->project_limit ?? 0));
    $storageUsedBytes = (int) ($res['storage']['used'] ?? 0);
    $storageLimitBytes = (int) ($res['storage']['limit'] ?? ($version?->storage_limit_bytes ?? 0));
    $formatStorage = fn (int $bytes): string => \App\Domain\Entitlements\StorageAllowance::label($bytes);
    // One price per plan to compare by, whether it is sold by the month or only by the year.
    $yearlyPrice = fn (object $plan): int => (int) $plan->monthly_amount_minor >= 100 ? 12 * (int) $plan->monthly_amount_minor : (int) $plan->annual_amount_minor;
    $currentCycle = \App\Domain\Entitlements\BillingCycle::normalize($cycle ?? 'monthly');
    $currentAmount = $version === null ? 0 : $version->amountForCycle($currentCycle);
    $currentPriceText = $version === null
        ? 'Unassigned'
        : ($currentAmount === 0
            ? 'Free tier'
            : '₹'.PlanPrice::formatIndian($currentAmount).\App\Domain\Entitlements\BillingCycle::periodSuffix($currentCycle));
    // After the price of a plan: what is paid in the end, when GST is part of it.
    $payText = fn (PlanVersion $plan, string $option): string => match ($saleTax->mode()) {
        \App\Domain\Billing\SaleTax::EXTRA => ' '.$saleTax->note().' = ₹'.PlanPrice::formatIndian($saleTax->total($plan->amountForCycle($option))),
        \App\Domain\Billing\SaleTax::INCLUDED => ' '.$saleTax->note(),
        default => '',
    };
@endphp
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Plan & Billing',
    'description' => 'Review your active subscription, studio resource quotas, and available SaaS plan upgrades.',
])
    @slot('pageActions')
        <a class="button" href="{{ route('workspace.billing.data') }}"><x-icon name="download" />Download my data</a>
        <a class="button" href="{{ route('workspace.tickets.support') }}"><x-icon name="headset" />Billing Support</a>
    @endslot

    @if(old('bank_form') === null)
        @foreach($errors->all() as $error)
            <p class="error" role="alert">{{ $error }}</p>
        @endforeach
    @endif

    @php
        $effectiveStatus = (string) ($quota['status'] ?? $assignment?->status ?? 'unconfigured');
        $effectiveStatusTone = $version === null
            ? null
            : (in_array($effectiveStatus, ['active', 'trial'], true) ? 'success' : ($effectiveStatus === 'grace' ? 'warning' : 'danger'));
    @endphp

    <x-kpi-cards :items="[
        [
            'label' => 'Current active plan',
            'value' => $version?->name ?? 'No plan',
            'note' => $version ? $currentPriceText.' · '.ucfirst($effectiveStatus) : 'Contact support to assign plan',
            'icon' => 'package',
            'tone' => $effectiveStatusTone,
        ],
        [
            'label' => 'Team seats',
            'value' => $seatsLimit > 0 ? $seatsUsed.' / '.$seatsLimit : (string) $seatsUsed,
            'note' => 'Active co-workers & owners',
            'icon' => 'group',
        ],
        [
            'label' => 'Confirmed projects',
            'value' => $projLimit > 0 ? $projUsed.' / '.$projLimit : (string) $projUsed,
            'note' => 'Converted client projects',
            'icon' => 'folder',
        ],
        [
            'label' => 'Studio storage',
            'value' => $storageLimitBytes > 0 ? $formatStorage($storageUsedBytes).' / '.$formatStorage($storageLimitBytes) : $formatStorage($storageUsedBytes),
            'note' => 'Private files, site photos & PDFs',
            'icon' => 'cloud',
        ],
    ]" />

    @if($leads['limit'] > 0)
        <p @class(['notice' => $leads['used'] >= $leads['limit'], 'muted' => $leads['used'] < $leads['limit']])>Leads this month: <strong>{{ number_format($leads['used']) }} of {{ number_format($leads['limit']) }}</strong>.{{ $leads['used'] >= $leads['limit'] ? ' Leads from Meta, your website and WhatsApp are still saved, but nobody can add more by hand until next month.' : '' }}</p>
    @endif

    @if($pendingTransfer !== null)
        <div class="ab-gateway-banner is-pending" role="status">
            <div>
                <strong>Payment being verified</strong>
                <p class="muted">₹{{ PlanPrice::formatIndian((int) $pendingTransfer->amount_minor) }} for {{ $pendingTransfer->plan_name }} ({{ \App\Domain\Entitlements\BillingCycle::label((string) ($pendingTransfer->cycle ?? 'monthly')) }}), sent {{ \App\Support\DisplayTime::format($pendingTransfer->created_at, 'd M, g:i a') }}. We verify it by {{ $pendingTransfer->verify_by }} and your plan starts after that.</p>
            </div>
            @if($pendingTransfer->ticket_id !== null)
                <a class="button button-primary" href="{{ route('workspace.tickets.chat.show', $pendingTransfer->ticket_url_reference ?? $pendingTransfer->ticket_id) }}">Open payment chat</a>
            @endif
        </div>
    @endif

    @if($openOrder !== null)
        <x-card :title="$openOrderRenews ? 'Payment in progress' : 'Upgrade checkout in progress'" :description="$openOrderRenews ? 'You have a pending payment order for your current plan.' : 'You have a pending plan upgrade order waiting for completion.'">
            <div class="row">
                @if($website)
                    <form method="post" action="{{ route('workspace.billing.orders.website', $openOrder) }}" data-submit-once>
                        @csrf
                        <x-button primary>Continue on website</x-button>
                    </form>
                @else
                    <a class="button button-primary" href="{{ route('workspace.billing.orders.show', \App\Support\FriendlyUrl::id($openOrder, 'order')) }}">{{ $openOrderRenews ? 'Continue payment' : 'Continue existing upgrade' }}</a>
                    @if($payable || $changeable)
                        <form method="post" class="row" action="{{ route('workspace.billing.orders.cancel', ['order' => $openOrder]) }}" data-submit-once data-confirm="Cancel this pending payment order?">
                            @csrf
                            <x-admin-password-confirm id="cancel-renewal-order-pass" compact />
                            <x-button type="submit">Cancel pending order</x-button>
                        </form>
                    @endif
                @endif
            </div>
        </x-card>
    @endif

    @if($payable && $openOrder === null && $version !== null && $pendingTransfer === null)
        <x-card :title="($assignment->status === 'trial' ? 'Activate ' : 'Renew ').$version->name" :description="'Pay ₹'.PlanPrice::formatIndian($saleTax->total($currentAmount)).($saleTax->on() ? ' ('.$saleTax->breakup($currentAmount).')' : '').' for the next '.\App\Domain\Entitlements\BillingCycle::label($currentCycle).' period of your current plan.'">
            @if($payAvailable)
                <form method="post" action="{{ route('workspace.billing.orders.store') }}" class="stack" data-submit-once>
                    @csrf
                    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="plan_version" value="{{ $version->public_id }}">
                    <input type="hidden" name="cycle" value="{{ $currentCycle }}">
                    <input type="hidden" name="subscription_revision" value="{{ $revision }}">
                    <x-admin-password-confirm id="renew-current-plan-pass" compact />
                    <div><x-button primary>{{ app()->isProduction() ? 'Pay with Razorpay' : 'Pay with Razorpay test checkout' }}</x-button></div>
                </form>
            @endif
            @if($bankAccount !== null)
                @if($payAvailable)<p class="ab-bank-or">Or pay by bank transfer</p>@endif
                @include('workspace.billing.bank-transfer', ['target' => $version, 'key' => 'renew', 'defaultCycle' => $currentCycle])
            @elseif(! $payAvailable)
                <p class="muted">Online payment is not set up on this server yet. Pay offline and send the details to Billing Support.</p>
                <div><a class="button" href="{{ route('workspace.tickets.support') }}">Contact Billing Support</a></div>
            @endif
        </x-card>
    @endif

    @if($eligible && ! $available && $bankAccount === null)
        <div class="ab-gateway-banner" role="status">
            <div>
                <strong>{{ app()->isProduction() ? 'Checkout unavailable' : 'Test checkout unavailable' }}</strong>
                <p class="muted">Online Razorpay payment gateway is not configured on this server yet. Compare all published plans below or request an instant manual plan upgrade from Billing Support.</p>
            </div>
            <a class="button" href="{{ route('workspace.tickets.support') }}">Request manual upgrade</a>
        </div>
    @endif

    <x-card title="Available SaaS plans" description="Plans published by the SaaS platform administrator. Upgrade anytime as your interior studio grows.">
        @if($plans !== null && $plans->isNotEmpty())
            <div class="ab-plan-grid" aria-label="Available SaaS plans">
                @foreach($plans as $plan)
                    @php
                        $target = $plan->publishedVersion;
                        $isCurrent = $version !== null && ((int) $target->id === (int) $version->id || (int) $plan->id === (int) ($assignment?->plan_id ?? 0));
                        $isLegacyVersion = $isCurrent && (int) $target->id !== (int) $version->id;
                        $isFreePlan = (int) $target->monthly_amount_minor === 0 && (int) $target->annual_amount_minor === 0;
                        $isPaidPlan = (int) $target->monthly_amount_minor >= 100 || (int) $target->annual_amount_minor >= 100;
                        $shortfall = $shortfalls[$plan->id] ?? null;
                        // Going to a cheaper plan is a change, not an upgrade.
                        $isCheaper = $version !== null && $yearlyPrice($target) < $yearlyPrice($version);
                        $moveLabel = ($isCheaper ? 'Switch to ' : 'Upgrade to ').$target->name;
                        $isHighlighted = ! $isCurrent && ! $isFreePlan && $shortfall === null && ($selectedPlanVersion === $target->public_id || $loop->index === 1);
                    @endphp
                    <article @class(['ab-plan-card', 'is-current' => $isCurrent, 'is-featured' => $isHighlighted])>
                        <div class="ab-plan-top">
                            <div class="ab-plan-head">
                                <h3 class="ab-plan-name">{{ $target->name }}</h3>
                                @if($isLegacyVersion)
                                    <x-badge tone="info">Current plan · Legacy version</x-badge>
                                @elseif($isCurrent)
                                    <x-badge tone="success">Current plan</x-badge>
                                @elseif($isHighlighted)
                                    <x-badge tone="info">Recommended</x-badge>
                                @endif
                            </div>

                            <div class="ab-plan-pricing">
                                @if($isFreePlan)
                                    <strong class="ab-plan-price">₹0</strong>
                                    <span class="ab-plan-period">/ forever</span>
                                @elseif($target->monthly_amount_minor >= 100)
                                    <strong class="ab-plan-price">₹{{ $target->monthlyPrice() }}</strong>
                                    <span class="ab-plan-period">/ month</span>
                                @else
                                    <strong class="ab-plan-price">₹{{ $target->annualPrice() }}</strong>
                                    <span class="ab-plan-period">/ year</span>
                                @endif
                                @if($isPaidPlan && $saleTax->on())<span class="ab-plan-period">{{ $saleTax->note() }}</span>@endif
                            </div>
                            @if($target->annual_amount_minor >= 100 && $target->monthly_amount_minor >= 100)
                                <small class="ab-plan-annual">Quarterly ₹{{ $target->quarterlyPrice() }} · Half-Yearly ₹{{ $target->halfYearlyPrice() }} · Yearly ₹{{ $target->annualPrice() }}</small>
                            @endif

                            @if($target->description)
                                <p class="ab-plan-desc">{{ $target->description }}</p>
                            @endif

                            <ul class="ab-plan-features">
                                @foreach([
                                    ['Users Included', ($target->custom_seats ?? false) ? 'Custom' : $target->seat_limit],
                                    ['Storage', $formatStorage((int) $target->storage_limit_bytes)],
                                    ['Unlimited Leads', ($target->unlimited_leads ?? true) ? 'Yes' : (App\Domain\Entitlements\PlanExtras::leadsPerMonth($target) > 0 ? 'No · '.lcfirst(PlanVersion::leadAllowanceLabel($target)) : 'No')],
                                    ['Unlimited BOQ', PlanVersion::boqAllowanceLabel($target)],
                                    ['Meta Integration', $target->meta_integration ? 'Yes' : 'No'],
                                    ['Google Integration', ($target->google_integration ?? false) ? 'Yes' : 'No'],
                                    ['Conversion API', ($target->conversion_api ?? false) ? 'Yes' : 'No'],
                                    ['Personal WhatsApp', PlanVersion::whatsAppLabel($target, 'qr')],
                                    ['WhatsApp Business API', PlanVersion::whatsAppLabel($target, 'official'), ($target->whatsapp_business_api ?? false) && ! WhatsAppModule::enabled()],
                                    ['Automation', match((string) ($target->automation_level ?? 'none')) { 'advanced' => 'Advanced', 'standard' => 'Yes', default => 'No' }],
                                    ['Site Visit', ($target->site_visit ?? false) ? 'Yes' : 'No'],
                                    ['Mobile App', ($target->mobile_app ?? false) ? 'Yes' : 'No'],
                                    ['Web Access', ($target->web_access ?? true) ? 'Yes' : 'No'],
                                ] as $feature)
                                    {{-- A tick only for what the plan really has. --}}
                                    <li @class(['is-off' => $feature[1] === 'No'])>
                                        <x-icon :name="$feature[1] === 'No' ? 'close' : 'check'" />
                                        <span>{{ $feature[0] }}: <strong>{{ $feature[1] }}</strong>@if($feature[2] ?? false) <x-badge tone="warning">Coming Soon</x-badge>@endif</span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>

                        <div class="ab-plan-foot">
                            @if($isCurrent)
                                <div class="ab-plan-current-bar">
                                    <x-icon name="check" />
                                    <span>Active on your workspace ({{ ucfirst($cycle ?? 'monthly') }})</span>
                                </div>
                            @elseif($isPaidPlan)
                                <x-button primary type="button" class="ab-plan-cta" data-dialog-open="upgrade-plan-drawer-{{ $target->public_id }}">
                                    {{ $moveLabel }}
                                </x-button>

                                <x-drawer
                                    :id="'upgrade-plan-drawer-'.$target->public_id"
                                    :title="$moveLabel"
                                    :description="match (true) { $shortfall !== null => 'Please check this before you pay.', $bankAccount !== null && ! $available => 'Pay by bank transfer, then send us the transaction ID and screenshot.', default => 'Choose how you want to pay.' }"
                                    :initial-open="old('bank_form') === $target->public_id"
                                    icon-close
                                >
                                    <div class="stack">
                                    @if($shortfall !== null)
                                        <div class="card">
                                            <div class="card-body stack">
                                                <strong>This plan is too small for your studio</strong>
                                                <p class="muted">Right now {{ $shortfall }}. Reduce that first, or choose a bigger plan. Please do not transfer money for this plan yet.</p>
                                                <a class="button" href="{{ route('workspace.tickets.support') }}">Ask support</a>
                                            </div>
                                        </div>
                                    @else
                                        @if($paidTime !== null)
                                            @include('workspace.billing.paid-time', ['target' => $target])
                                        @endif
                                        @if($openOrder !== null)
                                            <div class="card">
                                                <div class="card-body stack">
                                                    <strong>Pending upgrade order</strong>
                                                    <p class="muted">You already have an open Razorpay checkout order. Complete or cancel it before creating a new one.</p>
                                                    <div class="stack">
                                                        <a class="button button-primary" href="{{ route('workspace.billing.orders.show', \App\Support\FriendlyUrl::id($openOrder, 'order')) }}">Resume pending order</a>
                                                        <form method="post" class="stack" action="{{ route('workspace.billing.orders.cancel', ['order' => $openOrder]) }}" data-submit-once data-confirm="Cancel this pending checkout order so you can pick a different plan or cycle?">
                                                            @csrf
                                                            <x-admin-password-confirm :id="'cancel-open-order-pass-'.$target->public_id" compact />
                                                            <div><x-button type="submit">Cancel pending order</x-button></div>
                                                        </form>
                                                    </div>
                                                </div>
                                            </div>
                                        @endif

                                        {{-- With bank transfer on, online payment is shown only when it can really be used. --}}
                                        @if(($razorpayEnabled ?? false) && ($available || $bankAccount === null))
                                            <div class="card">
                                                <div class="card-body stack">
                                                    <div class="row">
                                                        <strong>Pay online with Razorpay</strong>
                                                        <x-badge tone="info">Instant activation</x-badge>
                                                    </div>
                                                    <p class="muted">Pay securely via UPI, Credit/Debit Card, or NetBanking.</p>
                                                    @if($available && $openOrder === null && $pendingTransfer === null)
                                                        <form method="post" action="{{ route('workspace.billing.orders.store') }}" class="stack" data-submit-once>
                                                            @csrf
                                                            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                                                            <input type="hidden" name="plan_version" value="{{ $target->public_id }}">
                                                            <input type="hidden" name="subscription_revision" value="{{ $revision }}">
                                                            @if($website)<input type="hidden" name="checkout_destination" value="website">@endif
                                                            <label class="field">Billing cycle
                                                                <select name="cycle">
                                                                    @if($target->monthly_amount_minor >= 100)<option value="monthly">Monthly · ₹{{ $target->monthlyPrice() }}/mo{{ $payText($target, 'monthly') }}</option>@endif
                                                                    @if($target->quarterly_amount_minor >= 100)<option value="quarterly">Quarterly · ₹{{ $target->quarterlyPrice() }}/3 mo{{ $payText($target, 'quarterly') }}</option>@endif
                                                                    @if($target->half_yearly_amount_minor >= 100)<option value="half_yearly">Half-Yearly · ₹{{ $target->halfYearlyPrice() }}/6 mo{{ $payText($target, 'half_yearly') }}</option>@endif
                                                                    @if($target->annual_amount_minor >= 100)<option value="annual">Annual · ₹{{ $target->annualPrice() }}/yr{{ $payText($target, 'annual') }}</option>@endif
                                                                </select>
                                                            </label>
                                                            <x-admin-password-confirm :id="'upgrade-pass-'.$target->public_id" compact />
                                                            <x-button primary>{{ ($isCheaper ? 'Switch' : 'Upgrade').' with Razorpay'.(app()->isProduction() ? '' : ' test checkout') }}</x-button>
                                                        </form>
                                                    @elseif(! $eligible && ! $changeable)
                                                        <p class="muted">Your plan cannot be changed online right now, because {{ $assignment?->status === 'suspended' ? 'your subscription is on hold' : 'an automatic payment is still on for it' }}. Please ask support.</p>
                                                    @elseif(! $available && $pendingTransfer === null)
                                                        <p class="muted">Razorpay checkout is enabled, but gateway keys or webhook recovery are not yet finished in SaaS Admin.</p>
                                                    @endif
                                                </div>
                                            </div>
                                        @endif

                                        @if($pendingTransfer !== null)
                                            <div class="card">
                                                <div class="card-body stack">
                                                    <strong>Payment being verified</strong>
                                                    <p class="muted">You already sent a payment for {{ $pendingTransfer->plan_name }}. We verify it by {{ $pendingTransfer->verify_by }}. Please wait for that before paying again.</p>
                                                    @if($pendingTransfer->ticket_id !== null)
                                                        <a class="button button-primary" href="{{ route('workspace.tickets.chat.show', $pendingTransfer->ticket_url_reference ?? $pendingTransfer->ticket_id) }}">Open payment chat</a>
                                                    @endif
                                                </div>
                                            </div>
                                        @elseif($bankAccount !== null)
                                            <div class="card">
                                                <div class="card-body stack">
                                                    <div class="row">
                                                        <strong>Pay by bank transfer</strong>
                                                        <x-badge tone="neutral">Verified within 24 hours</x-badge>
                                                    </div>
                                                    @include('workspace.billing.bank-transfer', ['target' => $target, 'key' => $target->public_id])
                                                </div>
                                            </div>
                                        @elseif($manualPaymentEnabled ?? true)
                                            <div class="card">
                                                <div class="card-body stack">
                                                    <div class="row">
                                                        <strong>Pay by bank transfer</strong>
                                                        <x-badge tone="neutral">Admin verified</x-badge>
                                                    </div>
                                                    @if(! empty($manualPaymentInstructions))
                                                        <p>{!! nl2br(e($manualPaymentInstructions)) !!}</p>
                                                    @else
                                                        <p class="muted">Transfer ₹{{ PlanPrice::format($saleTax->total($target->monthly_amount_minor)) }} (monthly){{ $target->annual_amount_minor >= 100 ? ' or ₹'.PlanPrice::format($saleTax->total($target->annual_amount_minor)).' (annual)' : '' }} by bank transfer. Ask Billing Support for the account details, then send the transaction ID and screenshot in the same chat.</p>
                                                    @endif
                                                    <a class="button {{ ($razorpayEnabled ?? false) ? '' : 'button-primary' }}" href="{{ route('workspace.tickets.support') }}">
                                                        Ask for bank details
                                                    </a>
                                                </div>
                                            </div>
                                        @endif

                                        @if(! ($razorpayEnabled ?? false) && ! ($manualPaymentEnabled ?? true))
                                            <div class="card">
                                                <div class="card-body stack">
                                                    <strong>Online upgrades paused</strong>
                                                    <p class="muted">Please contact our support team to upgrade to {{ $target->name }}.</p>
                                                    <a class="button button-primary" href="{{ route('workspace.tickets.support') }}">Contact support</a>
                                                </div>
                                            </div>
                                        @endif
                                    @endif
                                    </div>
                                </x-drawer>
                            @elseif($freeVersion !== null && (int) $freeVersion->id === (int) $target->id && $freeBlocked === null)
                                <x-button type="button" class="ab-plan-cta" data-dialog-open="switch-to-free">Switch to {{ $target->name }}</x-button>
                            @else
                                <p class="muted">Entry starter tier</p>
                                @if($freeVersion !== null && (int) $freeVersion->id === (int) $target->id)<p class="muted"><small>{{ $freeBlocked }}</small></p>@endif
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
            @if($plans->hasPages())
                <footer class="table-footer">{{ $plans->links() }}</footer>
            @endif
        @else
            <p class="muted">No published SaaS plans are available right now.</p>
        @endif
    </x-card>

    @if($freeVersion !== null && $freeBlocked === null)
        <x-drawer id="switch-to-free" :title="'Switch to '.$freeVersion->name" description="Go on without paying. You can choose a paid plan again at any time." icon-close>
            <form id="switch-to-free-form" method="post" action="{{ route('workspace.billing.free') }}" class="stack" data-submit-once>
                @csrf
                <p>Nothing is deleted by switching. Your leads, clients, BOQs, quotations and files all stay.</p>
                @if($freeBeyond !== null)
                    <div class="notice">Right now {{ $freeBeyond }}. {{ $deletesAfterDays === null ? 'All of it stays, but you' : 'You' }} cannot add more of these until you are within the plan or choose a bigger one.@if($deletesAfterDays !== null) On {{ $freeVersion->name }}, old projects, BOQs and files above its limit are deleted {{ $deletesAfterDays }} days after we tell you.@endif</div>
                @endif
                <x-admin-password-confirm id="switch-to-free-pass" compact />
            </form>
            <x-slot:footer>
                <x-button type="button" data-dialog-close>Cancel</x-button>
                <x-button primary form="switch-to-free-form">Switch to {{ $freeVersion->name }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    @if($invoices->total() > 0)
        <x-card title="Invoices" description="One invoice for every payment of your plan." id="billing-invoices" class="client-directory">
            <div class="table-scroll" role="region" aria-label="Invoices" tabindex="0">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Invoice</th>
                            <th scope="col">Plan</th>
                            <th scope="col">Amount</th>
                            <th scope="col">Date</th>
                            <th scope="col">Status</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($invoices as $invoice)
                            @php
                                $refundedMinor = (int) $invoice->refunded_minor;
                                [$invoiceTone, $invoiceState] = match (true) {
                                    $invoice->cancelled_at !== null => ['neutral', 'Cancelled'],
                                    $refundedMinor >= (int) $invoice->amount_minor => ['neutral', 'Refunded'],
                                    $refundedMinor > 0 => ['warning', 'Partly refunded'],
                                    default => ['success', 'Paid'],
                                };
                            @endphp
                            <tr>
                                <th scope="row"><code>{{ \App\Support\ReadableId::invoice($invoice->number, $invoice->issued_at, (int) $invoice->id) }}</code></th>
                                <td><strong>{{ $invoice->plan_name }}</strong>@if($invoice->cycle) <small class="muted">{{ \App\Domain\Entitlements\BillingCycle::label((string) $invoice->cycle) }}</small>@endif</td>
                                <td><strong>{{ \App\Support\Money::format((int) $invoice->amount_minor, (string) $invoice->currency) }}</strong></td>
                                <td>{{ \App\Support\DisplayTime::format($invoice->issued_at, 'd M Y') }}</td>
                                <td><x-badge :tone="$invoiceTone">{{ $invoiceState }}</x-badge></td>
                                <td><div class="row">
                                    <a class="button" href="{{ route('workspace.billing.invoices.pdf', $invoice->number) }}" target="_blank" rel="noopener">View</a>
                                    <a class="button" data-no-soft-nav href="{{ route('workspace.billing.invoices.pdf', [$invoice->number, 'download' => 1]) }}">Download</a>
                                </div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <footer class="table-footer">{{ $invoices->fragment('billing-invoices')->links() }}</footer>
        </x-card>
    @endif

    @if($bankTransfers->total() > 0)
        <x-card title="Bank transfer payments" description="Payments you sent for verification." id="bank-transfer-history" class="client-directory">
            <div class="table-scroll" role="region" aria-label="Bank transfer payments" tabindex="0">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Payment</th>
                            <th scope="col">Plan</th>
                            <th scope="col">Amount</th>
                            <th scope="col">Sent</th>
                            <th scope="col">Status</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($bankTransfers as $transfer)
                            <tr>
                                <th scope="row"><code>{{ \App\Support\ReadableId::payment((string) $transfer->public_id) }}</code></th>
                                <td><strong>{{ $transfer->plan_name }}</strong> <small class="muted">{{ \App\Domain\Entitlements\BillingCycle::label((string) ($transfer->cycle ?? 'monthly')) }}</small></td>
                                <td><strong>{{ \App\Support\Money::format((int) $transfer->amount_minor, (string) $transfer->currency) }}</strong></td>
                                <td>{{ \App\Support\DisplayTime::format($transfer->created_at, 'd M Y, g:i a') }}</td>
                                <td>
                                    <x-badge :tone="match($transfer->state) { 'approved' => 'success', 'pending' => 'warning', default => 'neutral' }">{{ match($transfer->state) { 'approved' => 'Verified', 'pending' => 'Being verified', default => 'Not verified' } }}</x-badge>
                                    @if($transfer->review_note)<small class="muted ab-bank-reason">{{ $transfer->review_note }}</small>@endif
                                </td>
                                <td>
                                    @if($transfer->ticket_id !== null)
                                        <a class="button" href="{{ route('workspace.tickets.chat.show', $transfer->ticket_url_reference ?? $transfer->ticket_id) }}">Open chat</a>
                                    @else
                                        <span class="muted">Recorded by support</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <footer class="table-footer">{{ $bankTransfers->fragment('bank-transfer-history')->links() }}</footer>
        </x-card>
    @endif

    @if($recentOrders->total() > 0)
        <x-card title="Billing & upgrade history" description="Subscription orders created for your studio." id="billing-order-history" class="client-directory">
            <div class="table-scroll" role="region" aria-label="Billing orders" tabindex="0">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Order reference</th>
                            <th scope="col">Plan</th>
                            <th scope="col">Cycle</th>
                            <th scope="col">Amount</th>
                            <th scope="col">Status</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($recentOrders as $bOrder)
                            <tr>
                                <th scope="row"><code>{{ \App\Support\ReadableId::order((string) $bOrder->public_id) }}</code></th>
                                <td><strong>{{ $bOrder->planVersion?->name ?? 'Plan upgrade' }}</strong></td>
                                <td>{{ ucfirst($bOrder->cycle) }}</td>
                                <td><strong>{{ \App\Support\Money::format((int) $bOrder->amount_minor, (string) ($bOrder->currency ?? 'INR')) }}</strong></td>
                                <td>
                                    <x-badge :tone="match($bOrder->status) { 'settled' => 'success', 'ready', 'reconciling' => 'info', default => 'neutral' }">{{ ucfirst($bOrder->status) }}</x-badge>
                                </td>
                                <td>
                                    <a class="button" href="{{ route('workspace.billing.orders.show', \App\Support\FriendlyUrl::id($bOrder->public_id, 'order')) }}">View order</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <footer class="table-footer">{{ $recentOrders->fragment('billing-order-history')->links() }}</footer>
        </x-card>
    @endif
@endcomponent
