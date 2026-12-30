<?php

namespace App\Domain\Billing;

use App\Domain\Platform\Actions\PlatformSettings;
use App\Infrastructure\Billing\RazorpayGateway;

/** Which ways to pay the SaaS admin has switched on for company subscriptions. */
class PaymentMethods
{
    /** Customers are told their bank transfer is checked within this many hours. */
    public const VERIFY_WITHIN_HOURS = 24;

    public const BANK_FIELDS = ['bank_account_holder', 'bank_name', 'bank_account_number', 'bank_ifsc', 'bank_branch', 'bank_account_type'];

    public function __construct(private PlatformSettings $settings, private RazorpayGateway $gateway) {}

    /** The admin's on/off switch. Saved keys stay in place while it is off. */
    public function razorpayEnabled(): bool
    {
        $settings = $this->settings->read('gateway');
        if (array_key_exists('razorpay_enabled', $settings)) {
            return (bool) $settings['razorpay_enabled'];
        }

        return ($settings['gateway_mode'] ?? 'disabled') !== 'disabled' || $this->gateway->account() !== null;
    }

    public function manualEnabled(): bool
    {
        return (bool) ($this->settings->read('gateway')['manual_payment_enabled'] ?? true);
    }

    /** Extra note the SaaS admin shows next to the bank account. */
    public function customerNote(): string
    {
        return trim((string) ($this->settings->read('gateway')['manual_payment_instructions'] ?? ''));
    }

    /**
     * The account customers transfer to, or null while bank transfer is off or not filled in.
     *
     * @return array{holder: string, bank: string, number: string, ifsc: string, branch: string, type: string}|null
     */
    public function bankAccount(): ?array
    {
        if (! $this->manualEnabled()) {
            return null;
        }
        $settings = $this->settings->read('gateway');
        $value = static fn (string $field): string => trim((string) ($settings[$field] ?? ''));
        $account = [
            'holder' => $value('bank_account_holder'), 'bank' => $value('bank_name'),
            'number' => $value('bank_account_number'), 'ifsc' => $value('bank_ifsc'),
            'branch' => $value('bank_branch'), 'type' => $value('bank_account_type'),
        ];
        foreach (['holder', 'bank', 'number', 'ifsc'] as $required) {
            if ($account[$required] === '') {
                return null;
            }
        }

        return $account;
    }
}
