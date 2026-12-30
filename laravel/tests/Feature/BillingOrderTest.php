<?php

use App\Domain\Billing\PrepareBillingOrder;
use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Infrastructure\Billing\RazorpayAccount;
use App\Infrastructure\Billing\RazorpayGateway;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config(['billing.razorpay_test_checkout' => true]);
    DB::table('platform_settings')->updateOrInsert(['section' => 'gateway'], [
        'revision' => 1, 'sealed_value' => Crypt::encryptString(json_encode([
            'gateway_mode' => 'test', 'key_id' => 'rzp_test_localFixture', 'gateway_secret' => 'payment-fixture-only',
            'gateway_account_id' => 'acc_localFixture', 'webhook_secret' => 'webhook-fixture-only',
        ], JSON_THROW_ON_ERROR)), 'updated_at' => now(),
    ]);
});

function billingPayload(Plan $plan): array
{
    return ['plan_version' => $plan->publishedVersion->public_id, 'cycle' => 'monthly', 'request_key' => (string) Str::uuid()];
}

function billingProviderOrder(string $receipt, int $amount = 10000): array
{
    return ['entity' => 'order', 'id' => 'order_testFixture', 'receipt' => $receipt, 'amount' => $amount, 'currency' => 'INR', 'status' => 'created'];
}

function freeBillingFixture(array $fixture): array
{
    $actor = $fixture['actor'];
    $free = Plan::factory()->create(['name' => 'Free workspace', 'created_by' => $actor->id]);
    $version = new PlanVersion;
    $version->forceFill([
        'plan_id' => $free->id, 'version' => 2, 'name' => 'Free workspace', 'currency' => 'INR',
        'monthly_amount_minor' => 0, 'annual_amount_minor' => 0, 'created_by' => $actor->id,
        'seat_limit' => 3, 'project_limit' => 3, 'storage_limit_bytes' => 100,
    ])->save();
    $free->forceFill(['status' => 'published', 'latest_version_id' => $version->id, 'published_version_id' => $version->id])->save();
    app(ManageSubscriptions::class)->startTrial($actor, array_replace($fixture['payload'], ['plan' => $free->public_id]));

    return $fixture + ['freeVersion' => $version];
}

test('B01 Razorpay Live uses a distinct merchant and order snapshot only when production is enabled', function () {
    ['tenant' => $tenant, 'plan' => $plan] = freeBillingFixture($this->entitlementFixture(false));
    $merchant = 'acc_localFixture';
    $testAccount = app(RazorpayGateway::class)->account();
    DB::table('platform_settings')->where('section', 'gateway')->update(['sealed_value' => Crypt::encryptString(json_encode([
        'gateway_mode' => 'live', 'key_id' => 'rzp_live_localFixture', 'gateway_secret' => 'synthetic-payment',
        'gateway_account_id' => $merchant, 'webhook_secret' => 'synthetic-webhook',
    ], JSON_THROW_ON_ERROR))]);
    config(['billing.razorpay_live_checkout' => true]);
    expect(app(RazorpayGateway::class)->account())->toBeNull();
    app()->detectEnvironment(fn () => 'production');
    try {
        config(['billing.razorpay_live_checkout' => false]);
        expect(app(RazorpayGateway::class)->account())->toBeNull();
        config(['billing.razorpay_live_checkout' => true]);
        $liveAccount = app(RazorpayGateway::class)->account();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
    expect($liveAccount?->mode)->toBe('live')->and($liveAccount?->ownsFingerprint($testAccount->fingerprint()))->toBeFalse();
    Http::fake(['https://api.razorpay.com/v1/orders' => fn (Request $request) => Http::response(billingProviderOrder($request['receipt']))]);
    $context = app(TenantContext::class);
    $context->set($tenant->id);
    try {
        $order = app(PrepareBillingOrder::class)->handle($liveAccount, $plan->publishedVersion->public_id, 'monthly', (string) Str::uuid());
        expect($order->provider_mode)->toBe('live');
        expect(fn () => app(PrepareBillingOrder::class)->reconcile($testAccount, $order))->toThrow(PlanConflict::class);
    } finally {
        $context->clear();
    }
});

test('B01 free workspace reuses one priced order even after refreshing its request key', function () {
    ['user' => $user, 'tenant' => $tenant, 'plan' => $plan, 'freeVersion' => $freeVersion] = freeBillingFixture($this->entitlementFixture(false));
    $this->signIntoPanel($user);
    $this->get('http://app.atelier.test/billing')->assertOk()->assertSee('Upgrade with Razorpay test checkout')->assertDontSee('payment-fixture-only');
    $payload = billingPayload($plan);
    Http::fake(['https://api.razorpay.com/v1/orders' => fn (Request $request) => Http::response(billingProviderOrder($request['receipt']), 200)]);

    $url = 'http://app.atelier.test/api/v1/billing/orders';
    $order = $this->withCredentials()->postJson($url, $payload)->assertOk()
        ->assertJsonPath('data.amount_minor', 10000)->assertJsonPath('data.currency', 'INR')->assertJsonPath('data.provider_mode', 'test')
        ->assertJsonPath('data.provider_order_id', 'order_testFixture')->assertJsonMissingPath('data.provider_account')->json('data');
    $this->postJson($url, $payload)->assertOk()->assertExactJson(['data' => $order]);
    $this->postJson($url, array_replace($payload, ['request_key' => (string) Str::uuid()]))->assertOk()->assertExactJson(['data' => $order]);
    $this->postJson($url, array_replace($payload, ['cycle' => 'annual', 'request_key' => (string) Str::uuid()]))->assertConflict();
    $this->postJson($url, array_replace($payload, ['cycle' => 'annual']))->assertConflict();
    $this->getJson($url.'/'.$order['id'])->assertOk()->assertExactJson(['data' => $order]);
    $view = $this->get('http://app.atelier.test/billing/orders/'.$order['id'])->assertOk()->assertSee('Open Razorpay test checkout')->assertDontSee('payment-fixture-only');
    expect($view->headers->get('Content-Security-Policy'))->toContain('https://checkout.razorpay.com');
    $this->assertDatabaseHas('billing_orders', ['public_id' => $order['id'], 'tenant_id' => $tenant->id, 'amount_minor' => 10000, 'plan_version_id' => $plan->published_version_id]);
    $this->assertDatabaseHas('tenant_subscriptions', ['tenant_id' => $tenant->id, 'status' => 'trial', 'plan_version_id' => $freeVersion->id]);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->data() === [
        'amount' => 10000, 'currency' => 'INR', 'receipt' => 'aboq_'.$order['id'], 'partial_payment' => false,
        'payment' => ['capture' => 'automatic', 'capture_options' => ['automatic_expiry_period' => 7200, 'manual_expiry_period' => 7200, 'refund_speed' => 'normal']],
    ]);
});

test('B01 ambiguous create reconciles by exact receipt and never resends a create', function () {
    ['user' => $user, 'tenant' => $tenant, 'plan' => $plan] = freeBillingFixture($this->entitlementFixture(false));
    $this->signIntoPanel($user);
    $url = 'http://app.atelier.test/api/v1/billing/orders';
    $payload = billingPayload($plan);
    $receipt = null;
    $listCount = 0;
    Http::fake(['https://api.razorpay.com/v1/orders*' => function (Request $request) use (&$receipt, &$listCount) {
        if ($request->method() === 'POST') {
            $receipt = $request['receipt'];

            return Http::failedConnection();
        }
        $listCount++;
        $amount = $listCount === 1 ? 99 : 10000;

        return Http::response(['items' => [billingProviderOrder($receipt, $amount)]]);
    }]);

    $order = $this->withCredentials()->postJson($url, $payload)->assertAccepted()->assertJsonPath('data.status', 'reconciling')->json('data.id');
    $this->postJson($url, $payload)->assertAccepted()->assertJsonPath('data.id', $order)->assertJsonPath('data.provider_order_id', null);
    $this->postJson($url.'/'.$order.'/reconcile')->assertOk()->assertJsonPath('data.id', $order)->assertJsonPath('data.status', 'ready');
    Http::assertSentCount(3);
    expect(Http::recorded(fn (Request $request) => $request->method() === 'POST'))->toHaveCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET' && str_contains($request->url(), 'receipt=aboq_'.$order));
    expect(DB::table('billing_orders')->where('tenant_id', $tenant->id)->count())->toBe(1);
});

test('B01 a verified capture upgrades the free plan once even after recent confirmation expires', function () {
    ['user' => $user, 'tenant' => $tenant, 'plan' => $plan] = freeBillingFixture($this->entitlementFixture(false));
    $this->signIntoPanel($user);
    $url = 'http://app.atelier.test/api/v1/billing/orders';
    $payment = [
        'entity' => 'payment', 'id' => 'pay_localfixture', 'order_id' => 'order_testFixture',
        'amount' => 10000, 'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0,
    ];
    $responses = Http::sequence()
        ->push(array_replace($payment, ['status' => 'failed', 'captured' => false]))
        ->push(array_replace($payment, ['status' => 'authorized', 'captured' => false]))
        ->push(array_replace($payment, ['amount' => 1]))
        ->push(array_replace($payment, ['currency' => 'USD']))
        ->push(array_replace($payment, ['amount_refunded' => 10000]))
        ->push(array_replace($payment, ['order_id' => 'order_otherFixture']))
        ->push($payment);
    Http::fake([
        'https://api.razorpay.com/v1/orders' => fn (Request $request) => Http::response(billingProviderOrder($request['receipt'])),
        'https://api.razorpay.com/v1/payments/pay_localfixture' => $responses,
    ]);

    $order = $this->withCredentials()->postJson($url, billingPayload($plan))->assertOk()->json('data.id');
    $this->postJson($url, billingPayload($plan))->assertOk()->assertJsonPath('data.id', $order);
    $this->travel(6)->minutes();
    $this->postJson($url, billingPayload($plan))->assertForbidden();
    $confirm = $url.'/'.$order.'/verify';
    $payload = [
        'razorpay_order_id' => 'order_testFixture', 'razorpay_payment_id' => 'pay_localfixture',
        'razorpay_signature' => hash_hmac('sha256', 'order_testFixture|pay_localfixture', 'payment-fixture-only'),
    ];
    $this->postJson($confirm, array_replace($payload, ['razorpay_signature' => str_repeat('a', 64)]))->assertUnprocessable();
    Http::assertSentCount(1);
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $this->postJson($confirm, $payload)->assertConflict();
    }
    $this->assertDatabaseMissing('billing_captures', ['tenant_id' => $tenant->id]);
    $this->assertDatabaseMissing('subscription_period_grants', ['tenant_id' => $tenant->id]);

    $this->postJson($confirm, $payload)->assertOk()->assertJsonPath('data.status', 'settled');
    $this->postJson($confirm, $payload)->assertOk()->assertJsonPath('data.status', 'settled');
    $this->assertDatabaseHas('tenant_subscriptions', ['tenant_id' => $tenant->id, 'status' => 'active', 'plan_version_id' => $plan->published_version_id]);
    $this->get('http://app.atelier.test/billing')->assertOk()->assertDontSee('Upgrade with Razorpay');
    expect(DB::table('billing_captures')->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1);
    Http::assertSentCount(8);
});

test('B01 rejects client-supplied settlement data and blocks orders without approved test credentials', function () {
    ['user' => $user, 'tenant' => $tenant, 'plan' => $plan] = freeBillingFixture($this->entitlementFixture(false));
    $this->signIntoPanel($user);
    $url = 'http://app.atelier.test/api/v1/billing/orders';
    $payload = billingPayload($plan);
    Http::fake();

    $this->withCredentials()->postJson($url, $payload + ['tenant_id' => $tenant->id, 'amount_minor' => 1, 'currency' => 'USD', 'provider_mode' => 'live'])
        ->assertUnprocessable()->assertJsonValidationErrors(['tenant_id', 'amount_minor', 'currency', 'provider_mode']);
    $plan->forceFill(['status' => 'archived'])->save();
    $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('plan_version');
    config(['billing.razorpay_test_checkout' => false]);
    $this->postJson($url, $payload)->assertServiceUnavailable();
    $this->get('http://app.atelier.test/billing')->assertOk()->assertSee('Test checkout unavailable')->assertSee('Available SaaS plans')->assertSee('Free workspace')->assertDontSee('Upgrade with Razorpay');
    $this->get('http://app.atelier.test/account/billing')->assertOk()->assertSee('Plan & Billing')->assertSee('Available SaaS plans');
    config(['billing.razorpay_test_checkout' => true]);
    app()->detectEnvironment(fn () => 'production');
    try {
        expect(app(RazorpayGateway::class)->account())->toBeNull();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
    Http::assertNothingSent();
    $this->assertDatabaseMissing('billing_orders', ['tenant_id' => $tenant->id]);
});

test('B01 owner cannot read or reconcile a different company order and sales cannot purchase', function () {
    ['user' => $user, 'plan' => $plan, 'tenant' => $tenant] = $this->entitlementFixture(false);
    $this->signIntoPanel($user);
    $foreign = Tenant::create(['name' => 'Foreign company', 'slug' => 'foreign-'.Str::ulid()]);
    $order = (string) Str::ulid();
    DB::table('billing_orders')->insert([
        'public_id' => $order, 'tenant_id' => $foreign->id, 'plan_version_id' => $plan->published_version_id,
        'request_key_hash' => hash('sha256', (string) Str::uuid()), 'cycle' => 'annual', 'amount_minor' => 100000,
        'currency' => 'INR', 'provider_mode' => 'test', 'provider_account' => hash('sha256', 'rzp_test_localFixture'), 'status' => 'reconciling',
    ]);
    Http::fake();
    $url = 'http://app.atelier.test/api/v1/billing/orders';
    $this->withCredentials()->getJson($url.'/'.$order)->assertNotFound();
    $this->postJson($url.'/'.$order.'/reconcile')->assertNotFound();
    DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $user->id)->update(['role' => 'sales']);
    $this->get('http://app.atelier.test/billing')->assertForbidden();
    $this->postJson($url, billingPayload($plan))->assertForbidden();
    Http::assertNothingSent();
});

test('B02 signed webhooks persist before acknowledgement, retry and converge with browser verification', function () {
    ['user' => $user, 'tenant' => $tenant, 'plan' => $plan] = freeBillingFixture($this->entitlementFixture(false));
    $this->signIntoPanel($user);
    $url = 'http://app.atelier.test/api/v1/billing/orders';
    Http::fake([
        'https://api.razorpay.com/v1/orders' => fn (Request $request) => Http::response(billingProviderOrder($request['receipt'])),
        'https://api.razorpay.com/v1/payments/pay_webhookFixture' => Http::sequence()->pushStatus(503)->push([
            'entity' => 'payment', 'id' => 'pay_webhookFixture', 'order_id' => 'order_testFixture',
            'amount' => 10000, 'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0,
        ]),
    ]);
    $order = $this->withCredentials()->postJson($url, billingPayload($plan))->assertOk()->json('data.id');
    $event = [
        'account_id' => 'acc_localFixture', 'event' => 'payment.captured',
        'payload' => ['payment' => ['entity' => ['id' => 'pay_webhookFixture', 'order_id' => 'order_testFixture']]],
    ];
    $send = function (string $eventId, array $payload, ?string $override = null): TestResponse {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);

        return $this->call('POST', 'http://admin.atelier.test/api/v1/billing/webhooks/razorpay', [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_EVENT_ID' => $eventId,
            'HTTP_X_RAZORPAY_SIGNATURE' => $override ?? hash_hmac('sha256', $raw, 'webhook-fixture-only'),
        ], $raw);
    };

    $send('fixture-capture', $event, str_repeat('0', 64))->assertUnauthorized();
    $send('fixture-foreign', array_replace($event, ['account_id' => 'acc_foreign']))->assertUnprocessable();
    $send('fixture-capture', $event)->assertAccepted()->assertExactJson(['received' => true]);
    $this->assertDatabaseHas('billing_webhook_inbox', ['event_id' => 'fixture-capture', 'status' => 'pending', 'attempts' => 0]);
    $this->assertDatabaseMissing('billing_captures', ['tenant_id' => $tenant->id]);
    $send('fixture-capture', $event)->assertAccepted();
    $send('fixture-capture-renamed', $event)->assertAccepted();
    $send('fixture-capture', array_replace($event, ['event' => 'order.paid']))->assertConflict();

    $this->artisan('billing:process-webhooks')->assertSuccessful();
    $this->assertDatabaseHas('billing_webhook_inbox', ['event_id' => 'fixture-capture', 'status' => 'pending', 'attempts' => 1]);
    $this->artisan('billing:process-webhooks')->assertSuccessful();
    Http::assertSentCount(2);
    $this->travel(3)->minutes();
    $this->artisan('billing:process-webhooks')->assertSuccessful();
    $this->assertDatabaseHas('billing_webhook_inbox', ['event_id' => 'fixture-capture', 'status' => 'processed', 'attempts' => 2]);

    $send('fixture-authorized-late', array_replace($event, ['event' => 'payment.authorized']))->assertAccepted();
    $this->assertDatabaseHas('billing_webhook_inbox', ['event_id' => 'fixture-authorized-late', 'status' => 'ignored']);
    $signature = hash_hmac('sha256', 'order_testFixture|pay_webhookFixture', 'payment-fixture-only');
    $this->withCredentials()->postJson($url.'/'.$order.'/verify', [
        'razorpay_order_id' => 'order_testFixture', 'razorpay_payment_id' => 'pay_webhookFixture', 'razorpay_signature' => $signature,
    ])->assertOk()->assertJsonPath('data.status', 'settled');
    expect(DB::table('billing_captures')->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1);
    Http::assertSentCount(3);
});

test('B01 and B02 match pending checkout events after rotation only for the same merchant', function (bool $legacy) {
    ['user' => $user, 'tenant' => $tenant, 'plan' => $plan] = freeBillingFixture($this->entitlementFixture(false));
    $this->signIntoPanel($user);
    Http::fake([
        'https://api.razorpay.com/v1/orders' => fn (Request $request) => Http::response(billingProviderOrder($request['receipt'])),
        'https://api.razorpay.com/v1/payments/pay_rotatedFixture' => Http::response([
            'entity' => 'payment', 'id' => 'pay_rotatedFixture', 'order_id' => 'order_testFixture', 'amount' => 10000,
            'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0,
        ]),
    ]);
    $order = $this->withCredentials()->postJson('http://app.atelier.test/api/v1/billing/orders', billingPayload($plan))
        ->assertOk()->json('data.id');
    $payload = ['account_id' => 'acc_localFixture', 'event' => 'payment.captured',
        'payload' => ['payment' => ['entity' => ['id' => 'pay_rotatedFixture', 'order_id' => 'order_testFixture']]]];
    $send = function (string $id, array $data): TestResponse {
        $raw = json_encode($data, JSON_THROW_ON_ERROR);

        return $this->call('POST', 'http://admin.atelier.test/api/v1/billing/webhooks/razorpay', [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_EVENT_ID' => $id,
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $raw, 'webhook-fixture-only'),
        ], $raw);
    };
    $send('rotation-fixture', $payload)->assertAccepted();
    $fingerprint = RazorpayAccount::merchantFingerprint('acc_localFixture');
    $this->assertDatabaseHas('billing_orders', ['public_id' => $order, 'provider_account' => $fingerprint]);

    if ($legacy) {
        $legacyFingerprint = hash('sha256', 'rzp_test_localFixture');
        DB::table('billing_orders')->where('public_id', $order)->update(['provider_account' => $legacyFingerprint]);
        DB::table('billing_webhook_inbox')->where('event_id', 'rotation-fixture')->update(['provider_account' => $legacyFingerprint]);
        DB::table('billing_merchant_key_aliases')->insert(['legacy_key_fingerprint' => $legacyFingerprint, 'merchant_fingerprint' => $fingerprint]);
    }
    $switch = function (string $merchant): void {
        DB::table('platform_settings')->where('section', 'gateway')->update(['sealed_value' => Crypt::encryptString(json_encode([
            'gateway_mode' => 'test', 'key_id' => 'rzp_test_replacementFixture', 'gateway_secret' => 'new-payment-fixture',
            'gateway_account_id' => $merchant, 'webhook_secret' => 'webhook-fixture-only',
        ], JSON_THROW_ON_ERROR))]);
    };

    $switch('acc_unrelatedFixture');
    $send('rotation-fixture', $payload)->assertUnprocessable();
    $this->artisan('billing:process-webhooks')->assertSuccessful();
    $this->assertDatabaseHas('billing_orders', ['public_id' => $order, 'status' => 'ready']);
    Http::assertSentCount(1);

    $switch('acc_localFixture');
    $send('rotation-fixture', array_replace($payload, ['event' => 'order.paid']))->assertConflict();
    $send('rotation-fixture', $payload)->assertAccepted();
    $send('rotation-fixture-reissued', $payload)->assertAccepted();
    $this->artisan('billing:process-webhooks')->assertSuccessful();
    $this->assertDatabaseHas('billing_webhook_inbox', ['event_id' => 'rotation-fixture', 'status' => 'processed']);
    $this->assertDatabaseHas('billing_orders', ['public_id' => $order, 'status' => 'settled']);
    $this->assertDatabaseMissing('billing_webhook_inbox', ['event_id' => 'rotation-fixture-reissued']);
    expect(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/payments/pay_rotatedFixture')
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('rzp_test_replacementFixture:new-payment-fixture')));
})->with(['merchant fingerprint' => [false], 'verified legacy key alias' => [true]]);

test('the public site serves published plans and completes a signed checkout without sharing panel cookies', function () {
    ['user' => $user, 'tenant' => $tenant, 'plan' => $plan, 'actor' => $actor] = freeBillingFixture($this->entitlementFixture(false));
    $this->signIntoPanel($user);
    $site = 'http://www.atelier.test';
    $this->get($site.'/plans')->assertRedirect($site.'/pricing');
    $this->get($site.'/software/interior-design-crm')->assertOk()->assertSee('Free workspace')->assertSee($plan->name)->assertCookie('atelier_website_session');
    $this->get($site.'/payments/manual')->assertNotFound();
    $this->get('http://app.atelier.test/billing?from=website&plan='.$plan->publishedVersion->public_id)
        ->assertOk()->assertSee('checkout_destination');

    Http::fake([
        'https://api.razorpay.com/v1/orders' => fn (Request $request) => Http::response(billingProviderOrder($request['receipt'])),
        'https://api.razorpay.com/v1/payments/pay_websiteFixture' => Http::response([
            'entity' => 'payment', 'id' => 'pay_websiteFixture', 'order_id' => 'order_testFixture', 'amount' => 10000,
            'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0,
        ]),
    ]);
    $handoff = $this->post('http://app.atelier.test/billing/orders', billingPayload($plan) + ['checkout_destination' => 'website'])->assertRedirect();
    $link = $handoff->headers->get('Location');
    expect($link)->toStartWith($site.'/checkout/')->toContain('/start?');
    $id = DB::table('billing_orders')->where('tenant_id', $tenant->id)->value('public_id');
    $checkout = $site.'/checkout/'.$id;
    $this->get($checkout)->assertNotFound();
    $this->get($link.'&unexpected=1')->assertForbidden();
    $websiteSession = $this->get($link)->assertRedirect($checkout)->getCookie('atelier_website_session');
    $this->withCookie('atelier_website_session', $websiteSession->getValue());
    $this->get($checkout)->assertOk()->assertSee('Open Razorpay test checkout')->assertDontSee('payment-fixture-only');
    $this->get($site.'/checkout/'.Str::ulid())->assertNotFound();

    $result = ['razorpay_order_id' => 'order_testFixture', 'razorpay_payment_id' => 'pay_websiteFixture',
        'razorpay_signature' => hash_hmac('sha256', 'order_testFixture|pay_websiteFixture', 'payment-fixture-only')];
    $this->post($checkout.'/verify', $result)->assertRedirect($checkout);
    $this->post($checkout.'/verify', $result)->assertRedirect($checkout);
    $this->get($checkout)->assertOk()->assertSee('Payment verified.');
    $this->assertDatabaseHas('tenant_subscriptions', ['tenant_id' => $tenant->id, 'plan_version_id' => $plan->published_version_id, 'status' => 'active']);
    expect(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1);
    Http::assertSentCount(2);

    $this->signIntoPanel($actor);
    $this->get('http://admin.atelier.test/payments/manual')->assertOk()->assertSee($id)->assertSee('Captured · Test')->assertDontSee('Open Razorpay test checkout');
});

test('a captured payment is applied when staff already moved the company to the plan it paid for', function () {
    ['user' => $user, 'tenant' => $tenant, 'plan' => $plan] = freeBillingFixture($this->entitlementFixture(false));
    $this->signIntoPanel($user);
    $url = 'http://app.atelier.test/api/v1/billing/orders';
    Http::fake([
        'https://api.razorpay.com/v1/orders' => fn (Request $request) => Http::response(billingProviderOrder($request['receipt'])),
        'https://api.razorpay.com/v1/payments/pay_localfixture' => Http::response([
            'entity' => 'payment', 'id' => 'pay_localfixture', 'order_id' => 'order_testFixture',
            'amount' => 10000, 'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0,
        ]),
    ]);
    $order = $this->withCredentials()->postJson($url, billingPayload($plan))->assertOk()->json('data.id');

    // Between checkout and settlement, staff switch the company to the paid plan themselves.
    DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update([
        'plan_id' => $plan->id, 'plan_version_id' => $plan->published_version_id, 'cycle' => 'monthly', 'revision' => 2,
    ]);

    $this->postJson($url.'/'.$order.'/verify', [
        'razorpay_order_id' => 'order_testFixture', 'razorpay_payment_id' => 'pay_localfixture',
        'razorpay_signature' => hash_hmac('sha256', 'order_testFixture|pay_localfixture', 'payment-fixture-only'),
    ])->assertOk()->assertJsonPath('data.status', 'settled');
    $this->assertDatabaseHas('tenant_subscriptions', ['tenant_id' => $tenant->id, 'status' => 'active', 'plan_version_id' => $plan->published_version_id]);
    expect(DB::table('billing_captures')->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1);
});

test('a captured payment that cannot be applied is shown to finance and can be retried', function () {
    ['actor' => $actor, 'user' => $user, 'tenant' => $tenant, 'plan' => $plan] = freeBillingFixture($this->entitlementFixture(false));
    $this->signIntoPanel($user);
    $url = 'http://app.atelier.test/api/v1/billing/orders';
    Http::fake([
        'https://api.razorpay.com/v1/orders' => fn (Request $request) => Http::response(billingProviderOrder($request['receipt'])),
        'https://api.razorpay.com/v1/payments/pay_stuckFixture' => Http::response([
            'entity' => 'payment', 'id' => 'pay_stuckFixture', 'order_id' => 'order_testFixture',
            'amount' => 10000, 'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0,
        ]),
    ]);
    $order = $this->withCredentials()->postJson($url, billingPayload($plan))->assertOk()->json('data.id');

    // The company ends up on a different paid plan than the one the customer paid for.
    $other = Plan::factory()->create(['created_by' => $actor->id]);
    $other->forceFill(['status' => 'published', 'published_version_id' => $other->latest_version_id])->save();
    DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update([
        'plan_id' => $other->id, 'plan_version_id' => $other->latest_version_id, 'revision' => 2,
    ]);
    DB::table('billing_webhook_inbox')->insert([
        'provider_account' => DB::table('billing_orders')->where('public_id', $order)->value('provider_account'),
        'event_id' => 'fixture-stuck', 'payload_hash' => str_repeat('d', 64), 'event_type' => 'payment.captured',
        'provider_order_id' => 'order_testFixture', 'provider_payment_id' => 'pay_stuckFixture', 'status' => 'pending', 'attempts' => 2,
        'available_at' => now(),
    ]);

    $this->artisan('billing:process-webhooks')->assertSuccessful();
    $this->assertDatabaseHas('billing_webhook_inbox', ['event_id' => 'fixture-stuck', 'status' => 'pending', 'attempts' => 3]);
    $this->assertDatabaseMissing('billing_captures', ['tenant_id' => $tenant->id]);
    $this->assertDatabaseHas('platform_audit_events', ['action' => 'billing.capture.unapplied', 'subject' => $order, 'tenant_id' => $tenant->id]);

    $this->signIntoPanel($actor);
    $page = 'http://admin.atelier.test/payments/manual';
    $this->get($page)->assertOk()->assertSee('Razorpay payments not applied')->assertSee('Retrying · attempt 3 of 8');

    // Finance puts the company on the plan that was paid for and retries.
    DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update(['plan_id' => $plan->id, 'plan_version_id' => $plan->published_version_id]);
    $this->post($page.'/captures/'.$order.'/retry')->assertRedirect($page);
    $this->assertDatabaseHas('billing_webhook_inbox', ['event_id' => 'fixture-stuck', 'status' => 'pending', 'attempts' => 0]);
    $this->artisan('billing:process-webhooks')->assertSuccessful();
    $this->assertDatabaseHas('billing_webhook_inbox', ['event_id' => 'fixture-stuck', 'status' => 'processed']);
    expect(DB::table('billing_captures')->where('tenant_id', $tenant->id)->count())->toBe(1);
    $this->get($page)->assertOk()->assertDontSee('Razorpay payments not applied');
});
