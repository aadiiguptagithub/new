<?php

namespace App\Console\Commands;

use App\Domain\Billing\ReconcileBillingMandate;
use App\Domain\Entitlements\PlanConflict;
use App\Infrastructure\Billing\RazorpayGateway;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Support\Str;

class LinkBillingTestMandate extends Command
{
    protected $signature = 'billing:link-test-mandate {subscription : Local subscription public ID} {mandate : Authorized Razorpay test subscription ID}';

    protected $description = 'Link a customer-authorized Razorpay test mandate to its existing paid plan';

    public function handle(RazorpayGateway $gateway, ReconcileBillingMandate $mandates): int
    {
        $account = $gateway->account();
        if (! app()->environment(['local', 'testing']) || ! config('billing.razorpay_test_mandates') || $account?->canReceiveWebhooks() !== true) {
            $this->error('The configured local Razorpay test account and webhook are required.');

            return self::FAILURE;
        }
        $subscription = (string) $this->argument('subscription');
        $mandate = (string) $this->argument('mandate');
        if (! Str::isUlid($subscription) || ! preg_match('/\Asub_[A-Za-z0-9]{1,40}\z/', $mandate)) {
            $this->error('Invalid subscription or mandate identifier.');

            return self::FAILURE;
        }
        try {
            $mandates->link($account, $subscription, $mandate);
        } catch (PlanConflict|RecordNotFoundException|ModelNotFoundException) {
            $this->error('The test mandate could not be linked to the current paid plan.');

            return self::FAILURE;
        }

        $this->info('The test mandate is linked.');

        return self::SUCCESS;
    }
}
