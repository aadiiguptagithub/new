<?php

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;

uses(DatabaseTransactions::class, EntitlementFixture::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config(['billing.razorpay_test_checkout' => true, 'billing.razorpay_test_mandates' => true]);
    DB::table('platform_settings')->updateOrInsert(['section' => 'gateway'], [
        'revision' => 1, 'sealed_value' => Crypt::encryptString(json_encode([
            'gateway_mode' => 'test', 'key_id' => 'rzp_test_mandateFixture', 'gateway_secret' => 'mandate-api-fixture',
            'gateway_account_id' => 'acc_mandateFixture', 'webhook_secret' => 'mandate-event-fixture',
        ], JSON_THROW_ON_ERROR)), 'updated_at' => now(),
    ]);
});

function mandateResponse(string $subscription, string $state = 'active', int $quantity = 1): array
{
    return ['entity' => 'subscription', 'id' => 'sub_mandateFixture', 'plan_id' => 'plan_mandateFixture',
        'status' => $state, 'quantity' => $quantity, 'notes' => ['atelier_subscription' => $subscription]];
}

function mandatePlanResponse(): array
{
    return ['entity' => 'plan', 'id' => 'plan_mandateFixture', 'interval' => 1, 'period' => 'monthly',
        'item' => ['amount' => 10000, 'currency' => 'INR']];
}

function sendMandateEvent(object $test, string $id, string $type, int $time, string $payment = 'pay_mandateFixture', bool $signed = true): TestResponse
{
    $payload = json_encode(['event' => $type, 'account_id' => 'acc_mandateFixture', 'created_at' => $time, 'payload' => [
        'subscription' => ['entity' => ['id' => 'sub_mandateFixture']],
        'payment' => ['entity' => ['id' => $payment]],
    ]], JSON_THROW_ON_ERROR);

    return $test->call('POST', 'http://admin.atelier.test/api/v1/billing/webhooks/razorpay', [], [], [], [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_EVENT_ID' => $id,
        'HTTP_X_RAZORPAY_SIGNATURE' => $signed ? hash_hmac('sha256', $payload, 'mandate-event-fixture') : str_repeat('0', 64),
    ], $payload);
}

test('B02 linking requires test mode, verified mandate consent, workspace binding and an exact priced plan', function () {
    ['tenant' => $tenant, 'result' => $result] = $this->entitlementFixture();
    $args = ['subscription' => $result['body']['subscription'], 'mandate' => 'sub_mandateFixture'];
    config(['billing.razorpay_test_mandates' => false]);
    $this->artisan('billing:link-test-mandate', $args)->assertFailed();
    Http::assertNothingSent();
    config(['billing.razorpay_test_mandates' => true]);
    Http::fake([
        'https://api.razorpay.com/v1/subscriptions/sub_mandateFixture' => Http::sequence()
            ->push(mandateResponse($args['subscription'], 'created'))
            ->push(mandateResponse('different-workspace'))
            ->push(mandateResponse($args['subscription'], 'active', 2))
            ->push(mandateResponse($args['subscription']))
            ->push(mandateResponse($args['subscription']))
            ->push(mandateResponse($args['subscription'])),
        'https://api.razorpay.com/v1/plans/plan_mandateFixture' => Http::sequence()
            ->push(array_replace(mandatePlanResponse(), ['period' => 'yearly']))->push(mandatePlanResponse())->push(mandatePlanResponse()),
    ]);
    for ($attempt = 0; $attempt < 4; $attempt++) {
        $this->artisan('billing:link-test-mandate', $args)->assertFailed();
    }
    $this->assertDatabaseMissing('billing_mandates', ['tenant_id' => $tenant->id]);
    $this->artisan('billing:link-test-mandate', $args)->assertSuccessful();
    $this->artisan('billing:link-test-mandate', $args)->assertSuccessful();
    expect(DB::table('billing_mandates')->where('tenant_id', $tenant->id)->count())->toBe(1);
});

test('B02 recurring capture is verified against its invoice, grants exactly once and dunning leaves paid access intact', function () {
    ['tenant' => $tenant, 'result' => $result] = $this->entitlementFixture();
    $local = $result['body']['subscription'];
    $start = now()->subDay()->startOfSecond();
    $end = $start->copy()->addMonthNoOverflow();
    $remoteState = 'active';
    $invoice = ['entity' => 'invoice', 'id' => 'inv_mandateFixture', 'payment_id' => 'pay_mandateFixture',
        'subscription_id' => 'sub_foreignFixture', 'order_id' => 'order_mandateFixture', 'status' => 'paid', 'amount_due' => 0,
        'amount' => 10000, 'amount_paid' => 10000, 'currency' => 'INR', 'billing_start' => $start->timestamp, 'billing_end' => $end->timestamp];
    Http::fake([
        'https://api.razorpay.com/v1/subscriptions/sub_mandateFixture' => function () use (&$remoteState, $local) {
            return Http::response(mandateResponse($local, $remoteState));
        },
        'https://api.razorpay.com/v1/plans/plan_mandateFixture' => Http::response(mandatePlanResponse()),
        'https://api.razorpay.com/v1/payments/pay_mandateFixture' => Http::response([
            'entity' => 'payment', 'id' => 'pay_mandateFixture', 'amount' => 10000, 'currency' => 'INR',
            'invoice_id' => 'inv_mandateFixture', 'order_id' => 'order_mandateFixture', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0,
        ]),
        'https://api.razorpay.com/v1/invoices/inv_mandateFixture' => function () use (&$invoice) {
            return Http::response($invoice);
        },
    ]);
    $this->artisan('billing:link-test-mandate', ['subscription' => $local, 'mandate' => 'sub_mandateFixture'])->assertSuccessful();
    DB::table('platform_settings')->where('section', 'gateway')->update(['sealed_value' => Crypt::encryptString(json_encode([
        'gateway_mode' => 'test', 'key_id' => 'rzp_test_rotatedMandateFixture', 'gateway_secret' => 'mandate-new-fixture',
        'gateway_account_id' => 'acc_mandateFixture', 'webhook_secret' => 'mandate-event-fixture',
    ], JSON_THROW_ON_ERROR))]);
    $firstEvent = now()->timestamp;
    sendMandateEvent($this, 'mandate-capture', 'subscription.charged', $firstEvent, signed: false)->assertUnauthorized();
    sendMandateEvent($this, 'mandate-future', 'subscription.charged', now()->addHour()->timestamp)->assertUnprocessable();
    sendMandateEvent($this, 'mandate-capture', 'subscription.charged', $firstEvent)->assertAccepted();
    sendMandateEvent($this, 'mandate-capture', 'subscription.charged', $firstEvent)->assertAccepted();
    $this->assertDatabaseHas('billing_webhook_inbox', ['event_id' => 'mandate-capture', 'status' => 'pending', 'attempts' => 0]);
    $this->artisan('billing:process-webhooks')->assertSuccessful();
    $this->assertDatabaseHas('billing_webhook_inbox', ['event_id' => 'mandate-capture', 'status' => 'pending', 'attempts' => 1]);
    $this->assertDatabaseMissing('billing_mandate_charges', ['tenant_id' => $tenant->id]);
    $invoice['subscription_id'] = 'sub_mandateFixture';
    $this->travel(3)->minutes();
    $this->artisan('billing:process-webhooks')->assertSuccessful();
    $this->assertDatabaseHas('billing_webhook_inbox', ['event_id' => 'mandate-capture', 'status' => 'processed', 'attempts' => 2]);
    $this->assertDatabaseHas('tenant_subscriptions', ['public_id' => $local, 'status' => 'active', 'ends_at' => $end->toDateTimeString()]);
    $this->assertDatabaseHas('billing_mandate_charges', ['tenant_id' => $tenant->id, 'provider_payment_id' => 'pay_mandateFixture']);

    $remoteState = 'halted';
    $haltedAt = now()->timestamp;
    sendMandateEvent($this, 'mandate-halted', 'subscription.halted', $haltedAt)->assertAccepted();
    $this->artisan('billing:process-webhooks')->assertSuccessful();
    $remoteState = 'active';
    sendMandateEvent($this, 'mandate-repeated-charge', 'subscription.charged', $firstEvent - 1)->assertAccepted();
    $this->artisan('billing:process-webhooks')->assertSuccessful();
    expect(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(DB::table('billing_mandate_charges')->where('tenant_id', $tenant->id)->count())->toBe(1);
    expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
    $this->assertDatabaseHas('billing_mandates', ['tenant_id' => $tenant->id, 'state' => 'halted', 'last_event_at' => $haltedAt]);
    $this->assertDatabaseHas('tenant_subscriptions', ['public_id' => $local, 'status' => 'active', 'ends_at' => $end->toDateTimeString()]);
    $this->travelTo($end->copy()->addDay());
    app(ManageSubscriptions::class)->refreshTenant($tenant->id);
    $this->assertDatabaseHas('tenant_subscriptions', ['public_id' => $local, 'status' => 'grace']);
    // Every paid plan now gets the same seven grace days, whatever it is called.
    $this->travelTo($end->copy()->addDays(4));
    app(ManageSubscriptions::class)->refreshTenant($tenant->id);
    $this->assertDatabaseHas('tenant_subscriptions', ['public_id' => $local, 'status' => 'grace']);
    $this->travelTo($end->copy()->addDays(8));
    app(ManageSubscriptions::class)->refreshTenant($tenant->id);
    $this->assertDatabaseHas('tenant_subscriptions', ['public_id' => $local, 'status' => 'expired']);
});
