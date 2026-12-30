<?php

use App\Domain\Billing\ManualSubscriptionPayments;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function phaseARazorpay(): void
{
    Http::preventStrayRequests();
    config(['billing.razorpay_test_checkout' => true]);
    DB::table('platform_settings')->updateOrInsert(['section' => 'gateway'], [
        'revision' => 1, 'sealed_value' => Crypt::encryptString(json_encode([
            'gateway_mode' => 'test', 'key_id' => 'rzp_test_localFixture', 'gateway_secret' => 'payment-fixture-only',
            'gateway_account_id' => 'acc_localFixture', 'webhook_secret' => 'webhook-fixture-only',
        ], JSON_THROW_ON_ERROR)), 'updated_at' => now(),
    ]);
}

function phaseARecordCash(PlatformUser $maker, object $tenant): string
{
    $id = (string) Str::ulid();
    app(ManualSubscriptionPayments::class)->record($maker, $id, $tenant->public_id, 'cash', (string) Str::uuid(), null, null, null);

    return $id;
}

test('a company on a paid trial pays online for its own plan, once', function () {
    phaseARazorpay();
    ['user' => $user, 'tenant' => $tenant, 'plan' => $plan] = $this->entitlementFixture();
    $amount = (int) $plan->publishedVersion->monthly_amount_minor;
    $this->signIntoPanel($user);
    $url = 'http://app.atelier.test/api/v1/billing/orders';
    $payload = fn () => ['plan_version' => $plan->publishedVersion->public_id, 'cycle' => 'monthly', 'request_key' => (string) Str::uuid()];
    $payment = ['entity' => 'payment', 'id' => 'pay_localfixture', 'order_id' => 'order_testFixture', 'amount' => $amount, 'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0];
    Http::fake([
        'https://api.razorpay.com/v1/orders' => fn (Request $request) => Http::response(['entity' => 'order', 'id' => 'order_testFixture', 'receipt' => $request['receipt'], 'amount' => $amount, 'currency' => 'INR', 'status' => 'created']),
        'https://api.razorpay.com/v1/payments/pay_localfixture' => Http::response($payment),
    ]);

    $order = $this->withCredentials()->postJson($url, $payload())->assertOk()->json('data.id');
    $this->get('http://app.atelier.test/billing')->assertOk()->assertSee('Payment in progress');

    $this->postJson($url.'/'.$order.'/verify', [
        'razorpay_order_id' => 'order_testFixture', 'razorpay_payment_id' => 'pay_localfixture',
        'razorpay_signature' => hash_hmac('sha256', 'order_testFixture|pay_localfixture', 'payment-fixture-only'),
    ])->assertOk()->assertJsonPath('data.status', 'settled');

    $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->first();
    expect($subscription->status)->toBe('active')
        ->and((int) $subscription->plan_version_id)->toBe((int) $plan->published_version_id)
        ->and(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1);

    // Freshly paid: the next renewal only opens near the end of the period.
    $this->postJson($url, $payload())->assertConflict();
    $this->get('http://app.atelier.test/billing')->assertOk()->assertDontSee('Pay with Razorpay');
});

test('a paid period can be renewed online in its last week and the new period follows the old one', function () {
    phaseARazorpay();
    ['user' => $user, 'tenant' => $tenant, 'plan' => $plan, 'actor' => $maker] = $this->entitlementFixture();
    // First period paid offline and approved by a second finance reviewer.
    $first = phaseARecordCash($maker, $tenant);
    app(ManualSubscriptionPayments::class)->review(PlatformUser::factory()->create(['role' => 'finance']), $first, true);
    $endsAt = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->value('ends_at');
    $amount = (int) $plan->publishedVersion->monthly_amount_minor;
    $this->signIntoPanel($user);
    $url = 'http://app.atelier.test/api/v1/billing/orders';
    $payload = fn () => ['plan_version' => $plan->publishedVersion->public_id, 'cycle' => 'monthly', 'request_key' => (string) Str::uuid()];
    Http::fake([
        'https://api.razorpay.com/v1/orders' => fn (Request $request) => Http::response(['entity' => 'order', 'id' => 'order_testFixture', 'receipt' => $request['receipt'], 'amount' => $amount, 'currency' => 'INR', 'status' => 'created']),
        'https://api.razorpay.com/v1/payments/pay_localfixture' => Http::response(['entity' => 'payment', 'id' => 'pay_localfixture', 'order_id' => 'order_testFixture', 'amount' => $amount, 'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0]),
    ]);

    $this->withCredentials()->postJson($url, $payload())->assertConflict();

    $this->travelTo(CarbonImmutable::parse($endsAt, 'UTC')->subDays(3));
    $this->signIntoPanel($user);
    $this->get('http://app.atelier.test/billing')->assertOk()->assertSee('Pay with Razorpay');
    $order = $this->withCredentials()->postJson($url, $payload())->assertOk()->json('data.id');
    $this->postJson($url.'/'.$order.'/verify', [
        'razorpay_order_id' => 'order_testFixture', 'razorpay_payment_id' => 'pay_localfixture',
        'razorpay_signature' => hash_hmac('sha256', 'order_testFixture|pay_localfixture', 'payment-fixture-only'),
    ])->assertOk()->assertJsonPath('data.status', 'settled');

    $renewed = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->first();
    expect($renewed->status)->toBe('active')
        ->and(CarbonImmutable::parse($renewed->ends_at, 'UTC')->greaterThan(CarbonImmutable::parse($endsAt, 'UTC')->addDays(27)))->toBeTrue()
        ->and(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(2);
});

test('the only finance admin closes their own manual payment, but two admins still need each other to approve', function () {
    ['actor' => $maker, 'tenant' => $tenant] = $this->entitlementFixture();
    $payments = app(ManualSubscriptionPayments::class);
    PlatformUser::query()->whereKeyNot($maker->id)->update(['status' => 'suspended']);
    expect($payments->soleReviewer($maker))->toBeTrue();

    // A mistyped entry can be withdrawn by its maker, which frees the subscription for a new one.
    $mistake = phaseARecordCash($maker, $tenant);
    $payments->review($maker, $mistake, false);
    expect(DB::table('manual_subscription_payments')->where('public_id', $mistake)->value('state'))->toBe('rejected');

    $real = phaseARecordCash($maker, $tenant);
    $payments->review($maker, $real, true);
    expect(DB::table('manual_subscription_payments')->where('public_id', $real)->value('state'))->toBe('approved')
        ->and(DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->value('status'))->toBe('active')
        ->and(DB::table('saas_invoices')->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(json_decode((string) DB::table('platform_audit_events')->where('subject', $real)->where('action', 'billing.manual.approved')->value('changes'), true))->toMatchArray(['self_reviewed' => true]);

    // With a second finance reviewer the maker may still reject, never approve.
    ['actor' => $secondMaker, 'tenant' => $otherTenant] = $this->entitlementFixture();
    PlatformUser::factory()->create(['role' => 'finance']);
    expect($payments->soleReviewer($secondMaker))->toBeFalse();
    $entry = phaseARecordCash($secondMaker, $otherTenant);
    expect(fn () => $payments->review($secondMaker, $entry, true))->toThrow(PlanConflict::class, 'different finance user');
    $payments->review($secondMaker, $entry, false);
    expect(DB::table('manual_subscription_payments')->where('public_id', $entry)->value('state'))->toBe('rejected');
});

test('an email code cannot be switched on while mail does not work, and the server can switch it off again', function () {
    ['actor' => $actor] = $this->entitlementFixture();
    $settings = app(PlatformSettings::class);
    $audit = app(RecordPlatformAudit::class);
    $revision = fn (string $section): int => (int) DB::table('platform_settings')->where('section', $section)->value('revision');
    DB::table('platform_settings')->whereIn('section', ['captcha', 'smtp'])->delete();

    expect(fn () => $settings->update('captcha', 0, ['captcha_provider' => 'disabled', 'require_platform_email_otp' => true], $actor->id, $audit))
        ->toThrow(ValidationException::class, 'Turn on shared SMTP');
    expect($settings->read('captcha')['require_platform_email_otp'] ?? false)->toBeFalse();
    $settings->update('captcha', 0, ['captcha_provider' => 'disabled', 'require_platform_email_otp' => false], $actor->id, $audit);

    // A switch that is already on (set before this rule existed) can be cleared from the server.
    DB::table('platform_settings')->where('section', 'captcha')->update(['sealed_value' => Crypt::encryptString(json_encode([
        'captcha_provider' => 'disabled', 'require_platform_email_otp' => true, 'require_workspace_email_otp' => true,
    ], JSON_THROW_ON_ERROR))]);
    $before = $revision('captcha');
    $this->artisan('platform:email-otp-off')->expectsOutputToContain('Admin Login Email OTP')->assertSuccessful();
    $after = app(PlatformSettings::class)->read('captcha');
    expect($after['require_platform_email_otp'])->toBeFalse()->and($after['require_workspace_email_otp'])->toBeFalse()
        ->and($revision('captcha'))->toBe($before + 1);
    $this->artisan('platform:email-otp-off')->expectsOutputToContain('No email OTP step')->assertSuccessful();
});
