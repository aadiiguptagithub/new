<?php

use App\Domain\Billing\PaidTimeLeft;
use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const PLANS_ORDERS = 'http://app.atelier.test/api/v1/billing/orders';
const PLANS_PAGE = 'http://app.atelier.test/billing';

/** A published plan. Prices in rupees: a month, 3 months, 6 months, a year. */
function plansOf(string $name, int $month, int $quarter = 0, int $half = 0, int $year = 0, array $more = []): PlanVersion
{
    $plan = Plan::factory()->create(['name' => $name]);
    DB::table('plan_versions')->where('id', $plan->latest_version_id)->update(['name' => $name, 'monthly_amount_minor' => $month * 100, 'quarterly_amount_minor' => $quarter * 100,
        'half_yearly_amount_minor' => $half * 100, 'annual_amount_minor' => $year * 100] + $more);
    $plan->forceFill(['status' => 'published', 'published_version_id' => $plan->latest_version_id])->save();

    return PlanVersion::query()->findOrFail($plan->latest_version_id);
}

function plansRow(object $test): object
{
    return DB::table('tenant_subscriptions')->where('tenant_id', $test->tenant)->sole();
}

/** Puts the company on a plan it paid for, with so many days left. */
function plansPaid(object $test, PlanVersion $version, string $cycle, int $days, string $status = 'active'): object
{
    $row = plansRow($test);
    $ends = CarbonImmutable::now('UTC')->startOfSecond()->addDays($days);
    DB::table('tenant_subscriptions')->where('id', $row->id)->update(['plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'cycle' => $cycle, 'status' => $status,
        'starts_at' => $ends->subYear(), 'ends_at' => $ends, 'grace_ends_at' => $ends->addDays(7), 'revision' => $row->revision + 1]);
    DB::table('subscription_period_grants')->insert(['tenant_id' => $test->tenant, 'subscription_id' => $row->id, 'verification_hash' => hash('sha256', (string) Str::uuid()),
        'payload_hash' => str_repeat('a', 64), 'response' => '{}', 'created_at' => now()]);
    DB::table('subscription_events')->insert(['tenant_id' => $test->tenant, 'subscription_id' => $row->id, 'action' => 'period.activated', 'to_status' => $status, 'revision' => $row->revision + 1, 'created_at' => now()]);

    return plansRow($test);
}

function plansOrder(object $test, PlanVersion $version, string $cycle, array $more = []): TestResponse
{
    plansSignIn($test, $test->owner);

    return $test->withCredentials()->postJson(PLANS_ORDERS, $more + ['plan_version' => $version->public_id, 'cycle' => $cycle, 'request_key' => (string) Str::uuid()]);
}

function plansVerify(object $test, string $order): TestResponse
{
    $provider = (string) DB::table('billing_orders')->where('public_id', $order)->value('provider_order_id');
    $payment = 'pay_'.Str::after($provider, 'order_');

    return $test->postJson(PLANS_ORDERS.'/'.$order.'/verify', ['razorpay_order_id' => $provider, 'razorpay_payment_id' => $payment,
        'razorpay_signature' => hash_hmac('sha256', $provider.'|'.$payment, 'payment-fixture-only')]);
}

function plansBuy(object $test, PlanVersion $version, string $cycle): object
{
    plansVerify($test, plansOrder($test, $version, $cycle)->assertOk()->json('data.id'))->assertOk()->assertJsonPath('data.status', 'settled');

    return plansRow($test);
}

/** Sends a bank transfer as the owner. */
function plansTransfer(object $test, PlanVersion $version, string $cycle): object
{
    plansSignIn($test, $test->owner);
    $test->post(PLANS_PAGE.'/bank-transfer', ['plan_version' => $version->public_id, 'cycle' => $cycle, 'request_key' => (string) Str::uuid(), 'transaction_id' => 'UTR'.Str::upper(Str::random(12)),
        'proof' => UploadedFile::fake()->createWithContent('paid.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=', true))])
        ->assertSessionHasNoErrors()->assertRedirect();

    return DB::table('manual_subscription_payments')->where('tenant_id', $test->tenant)->where('state', 'pending')->sole();
}

function plansApprove(object $test, object $payment): object
{
    plansSignIn($test, $test->admin);
    $test->post('http://admin.atelier.test/payments/manual/'.$payment->public_id.'/review', ['decision' => 'approve', 'admin_password' => 'acceptance-test-passphrase'])->assertSessionHasNoErrors()->assertRedirect();

    return plansRow($test);
}

/** Days from now until the plan runs out. */
function plansDays(object $row): float
{
    return round(CarbonImmutable::now('UTC')->diffInSeconds(CarbonImmutable::parse($row->ends_at, 'UTC')) / 86400, 1);
}

/** Signs in from outside the test class. */
function plansSignIn(object $test, object $who): void
{
    (fn () => $this->signIntoPanel($who))->call($test);
}

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    config(['billing.razorpay_test_checkout' => true, 'company_documents.scanner' => null, 'company_documents.required' => false]);
    DB::table('platform_settings')->updateOrInsert(['section' => 'gateway'], ['revision' => 1, 'sealed_value' => Crypt::encryptString(json_encode([
        'gateway_mode' => 'test', 'key_id' => 'rzp_test_localFixture', 'gateway_secret' => 'payment-fixture-only', 'gateway_account_id' => 'acc_localFixture', 'webhook_secret' => 'webhook-fixture-only',
        'manual_payment_enabled' => true, 'bank_account_holder' => 'Fixture Ltd', 'bank_name' => 'Fixture Bank', 'bank_account_number' => '50100123456789', 'bank_ifsc' => 'HDFC0001234',
        'bank_branch' => '', 'bank_account_type' => 'current', 'manual_payment_instructions' => '',
    ], JSON_THROW_ON_ERROR)), 'updated_at' => now()]);
    Http::fake([
        'https://api.razorpay.com/v1/orders' => fn (Request $request) => Http::response(['entity' => 'order', 'id' => 'order_'.Str::substr(hash('sha256', $request['receipt']), 0, 14),
            'receipt' => $request['receipt'], 'amount' => $request['amount'], 'currency' => 'INR', 'status' => 'created']),
        'https://api.razorpay.com/v1/payments/*' => function (Request $request) {
            $order = DB::table('billing_orders')->where('provider_order_id', 'order_'.Str::after($request->url(), 'payments/pay_'))->sole();

            return Http::response(['entity' => 'payment', 'id' => Str::afterLast($request->url(), '/'), 'order_id' => $order->provider_order_id, 'amount' => (int) $order->amount_minor,
                'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0]);
        },
        'https://api.razorpay.com/v1/orders/*' => Http::response(['entity' => 'collection', 'items' => []]),
    ]);
    $fixture = $this->entitlementFixture();
    $this->admin = $fixture['actor'];
    $this->owner = $fixture['user'];
    $this->tenant = $fixture['tenant']->id;
    $this->free = plansOf('Free', 0);
    $this->basic = plansOf('Basic', 500, 1500, 3000, 5000);
    $this->pro = plansOf('Pro', 2000, 6000, 12000, 20000);
});

describe('what the paid days left are worth on another plan', function () {
    it('moves the money, not the days', function (string $from, string $cycle, int $left, string $to, string $next, float $days) {
        $row = plansPaid($this, $this->{$from}, $cycle, $left);
        $paid = PaidTimeLeft::of($row);
        expect($paid->days())->toBe($left)->and($paid->plan)->toBe($this->{$from}->name)
            ->and(CarbonImmutable::now('UTC')->diffInSeconds($paid->endsOn($this->{$to}, $next)) / 86400)->toEqualWithDelta($days, 0.001)
            ->and($paid->daysOn($this->{$to}, $next))->toBe((int) ceil($days));
    })->with([
        'eleven cheap months on a plan four times as dear' => ['basic', 'monthly', 330, 'pro', 'monthly', 82.5],
        'the same with a quarterly price that is no cheaper' => ['basic', 'monthly', 330, 'pro', 'quarterly', 82.5],
        'a yearly price is lower per month, so more days' => ['basic', 'monthly', 330, 'pro', 'annual', 99.0],
        'a year bought at a discount' => ['basic', 'annual', 330, 'pro', 'monthly', 68.75],
        'year to year' => ['basic', 'annual', 330, 'pro', 'annual', 82.5],
        'one day left' => ['basic', 'monthly', 1, 'pro', 'monthly', 0.25],
        'a dear plan left for a cheap one' => ['pro', 'monthly', 20, 'basic', 'monthly', 80.0],
        'the same plan by the year' => ['pro', 'monthly', 30, 'pro', 'annual', 36.0],
        'the same plan and cycle' => ['pro', 'annual', 200, 'pro', 'annual', 200.0],
    ]);

    it('never writes an end date the database cannot hold', function () {
        $luxury = plansOf('Luxury', 90000);
        $tiny = plansOf('Tiny', 1);
        $row = plansPaid($this, $luxury, 'monthly', 300);
        expect(PaidTimeLeft::of($row)->daysOn($tiny, 'monthly'))->toBe(1826);
        $row = plansApprove($this, plansTransfer($this, $tiny, 'monthly'));
        expect(plansDays($row))->toBeBetween(1853.0, 1858.0);
    });

    it('knows when nothing paid is running', function (Closure $given) {
        $given($this);
        expect(PaidTimeLeft::of(plansRow($this)))->toBeNull();
    })->with([
        'a trial' => [fn ($test) => null],
        'an ended plan' => [fn ($test) => plansPaid($test, $test->basic, 'monthly', -1, 'expired')],
        'grace days' => [fn ($test) => plansPaid($test, $test->basic, 'monthly', -1, 'grace')],
        'a free plan after a paid one' => [function ($test) {
            plansPaid($test, $test->basic, 'monthly', -1, 'expired');
            app(ManageSubscriptions::class)->startFreePeriod(plansRow($test), $test->free);
        }],
        'a plan staff gave without a payment' => [fn ($test) => DB::table('tenant_subscriptions')->where('tenant_id', $test->tenant)->update(['status' => 'active', 'plan_version_id' => $test->basic->id, 'plan_id' => $test->basic->plan_id])],
    ]);
});

describe('a bank transfer for another plan', function () {
    it('does not turn eleven cheap months into eleven dear ones', function (string $from, string $cycle, int $left, string $to, string $next, float $least, float $most) {
        plansPaid($this, $this->{$from}, $cycle, $left);
        $row = plansApprove($this, plansTransfer($this, $this->{$to}, $next));
        expect((int) $row->plan_version_id)->toBe($this->{$to}->id)->and($row->cycle)->toBe($next)->and($row->status)->toBe('active')
            ->and(plansDays($row))->toBeBetween($least, $most)
            ->and(CarbonImmutable::parse($row->ends_at)->diffInDays(CarbonImmutable::parse($row->grace_ends_at)))->toBe(7.0);
    })->with([
        'eleven months, then one dear month' => ['basic', 'monthly', 330, 'pro', 'monthly', 110.0, 114.0],
        'a year at a discount, then one dear month' => ['basic', 'annual', 330, 'pro', 'monthly', 96.0, 100.5],
        'eleven months, then a dear year' => ['basic', 'monthly', 330, 'pro', 'annual', 463.0, 465.5],
        'a dear plan left early for a cheap one' => ['pro', 'monthly', 20, 'basic', 'monthly', 107.0, 111.5],
        'the last day' => ['basic', 'monthly', 1, 'pro', 'monthly', 28.0, 31.5],
        'the same plan by the year' => ['pro', 'monthly', 30, 'pro', 'annual', 400.0, 402.5],
    ]);

    it('keeps every day when the company only pays for the plan it is on', function (int $left) {
        plansPaid($this, $this->basic, 'monthly', $left);
        $ends = CarbonImmutable::parse(plansRow($this)->ends_at);
        $payment = plansTransfer($this, $this->basic, 'monthly');
        $this->signIntoPanel($this->admin);
        $this->get('http://admin.atelier.test/payments/manual')->assertOk()->assertDontSee('Plan change from');
        expect(plansApprove($this, $payment)->ends_at)->toBe($ends->addMonthNoOverflow()->format('Y-m-d H:i:s'));
    })->with([1, 3, 7]);

    it('tells the SaaS admin before the approval and writes it down', function () {
        plansPaid($this, $this->basic, 'monthly', 330);
        $payment = plansTransfer($this, $this->pro, 'monthly');
        $told = 'Its 330 paid days left become 83 days of Pro (Monthly), worth the same money.';
        $this->signIntoPanel($this->admin);
        $this->get('http://admin.atelier.test/payments/manual')->assertOk()->assertSee('Plan change from Basic. '.$told)->assertSee('data-mp-change="Plan change from Basic', false);
        $ticket = DB::table('support_tickets')->where('id', $payment->support_ticket_id)->sole();
        $this->get('http://admin.atelier.test/support/tickets/'.$ticket->url_reference)->assertOk()->assertSee($told);
        plansApprove($this, $payment);
        expect((string) DB::table('platform_audit_events')->where('action', 'billing.manual.approved')->where('subject', $payment->public_id)->value('changes'))->toContain('330 paid days left become 83 days of Pro');
        $this->get('http://admin.atelier.test/payments/manual')->assertOk()->assertDontSee('Plan change from');
    });

    it('says nothing about days when none were paid for', function (Closure $given) {
        $given($this);
        plansTransfer($this, $this->pro, 'monthly');
        $this->signIntoPanel($this->admin);
        $this->get('http://admin.atelier.test/payments/manual')->assertOk()->assertDontSee('Plan change from');
        $row = plansApprove($this, DB::table('manual_subscription_payments')->where('tenant_id', $this->tenant)->sole());
        expect(plansDays($row))->toBeBetween(27.0, 31.5)->and($row->status)->toBe('active');
    })->with([
        'from a trial' => [fn ($test) => null],
        'after the plan ended' => [fn ($test) => plansPaid($test, $test->basic, 'monthly', -20, 'expired')],
        'from a plan staff gave without a payment' => [fn ($test) => DB::table('tenant_subscriptions')->where('tenant_id', $test->tenant)->update(['status' => 'active', 'plan_version_id' => $test->basic->id, 'plan_id' => $test->basic->plan_id, 'starts_at' => now()->subDays(5)])],
        'from a free plan with days left' => [fn ($test) => app(ManageSubscriptions::class)->startFreePeriod(plansRow($test), $test->free)],
    ]);

    it('gains nothing by going back and forth', function () {
        plansPaid($this, $this->pro, 'monthly', 40);
        plansApprove($this, plansTransfer($this, $this->basic, 'monthly'));
        $row = plansApprove($this, plansTransfer($this, $this->pro, 'monthly'));
        // 40 days of Pro, one month of Basic (a quarter of a month of Pro) and one month of Pro.
        expect(plansDays($row))->toBeBetween(40 + 7 + 28.0, 40 + 7.8 + 31.0);
    });
});

describe('another plan online', function () {
    it('can be bought in the middle of a paid period', function (string $from, string $cycle, int $left, string $to, string $next, float $least, float $most) {
        plansPaid($this, $this->{$from}, $cycle, $left);
        $row = plansBuy($this, $this->{$to}, $next);
        expect((int) $row->plan_version_id)->toBe($this->{$to}->id)->and((int) $row->plan_id)->toBe((int) $this->{$to}->plan_id)->and($row->cycle)->toBe($next)
            ->and($row->status)->toBe('active')->and(plansDays($row))->toBeBetween($least, $most);
        $invoice = DB::table('saas_invoices')->where('tenant_id', $this->tenant)->sole();
        expect((int) $invoice->amount_minor)->toBe($this->{$to}->amountForCycle($next))->and($invoice->plan_name)->toBe($this->{$to}->name);
    })->with([
        'a bigger plan' => ['basic', 'monthly', 20, 'pro', 'monthly', 32.9, 36.1],
        'a bigger plan after paying a year' => ['basic', 'annual', 330, 'pro', 'annual', 446.0, 449.0],
        'eleven months, then one dear month' => ['basic', 'monthly', 330, 'pro', 'monthly', 110.0, 114.0],
        'a smaller plan' => ['pro', 'monthly', 20, 'basic', 'monthly', 107.0, 111.5],
        'the same plan by the year' => ['pro', 'monthly', 30, 'pro', 'annual', 400.0, 402.5],
        'the same plan by three months' => ['pro', 'monthly', 30, 'pro', 'quarterly', 118.0, 122.5],
    ]);

    it('can be bought in a trial, in the grace days and after the end', function (int $left, string $status, bool $paid, float $least, float $most) {
        $paid ? plansPaid($this, $this->basic, 'monthly', $left, $status)
            : DB::table('tenant_subscriptions')->where('tenant_id', $this->tenant)->update(['plan_version_id' => $this->basic->id, 'plan_id' => $this->basic->plan_id]);
        $row = plansBuy($this, $this->pro, 'monthly');
        expect((int) $row->plan_version_id)->toBe($this->pro->id)->and($row->status)->toBe('active')->and(plansDays($row))->toBeBetween($least, $most);
    })->with([
        'trial of a paid plan' => [14, 'trial', false, 27.9, 31.1],
        // The grace days already used belong to the new period, as with a renewal.
        'third grace day' => [-3, 'grace', true, 24.9, 28.1],
        'ended a month ago' => [-30, 'expired', true, 27.9, 31.1],
    ]);

    it('renews the plan the company is on only in its last days', function (int $left, bool $allowed) {
        plansPaid($this, $this->basic, 'monthly', $left);
        $answer = plansOrder($this, $this->basic, 'monthly');
        $allowed ? $answer->assertOk() : $answer->assertConflict()->assertSee('already paid until');
    })->with(['30 days left' => [30, false], '8 days left' => [8, false], '7 days left' => [7, true], '1 day left' => [1, true]]);

    it('stops before any money is taken when the change cannot be made', function (Closure $given, int $status) {
        plansPaid($this, $this->basic, 'monthly', 20);
        $target = $given($this) ?? $this->pro;
        plansOrder($this, $target, 'monthly')->assertStatus($status);
        expect(DB::table('billing_orders')->where('tenant_id', $this->tenant)->count())->toBe(0);
        Http::assertNothingSent();
    })->with([
        'a plan too small for the studio' => [function ($test) {
            DB::table('entitlement_usage')->updateOrInsert(['tenant_id' => $test->tenant, 'resource' => 'seats'], ['used' => 5]);

            return plansOf('Solo', 900, more: ['seat_limit' => 1]);
        }, 409],
        'the free plan' => [fn ($test) => $test->free, 422],
        'a plan not on sale' => [function ($test) {
            $old = plansOf('Old', 700);
            DB::table('plans')->where('id', $old->plan_id)->update(['status' => 'archived']);

            return $old;
        }, 422],
        'a subscription on hold' => [function ($test) {
            DB::table('tenant_subscriptions')->where('tenant_id', $test->tenant)->update(['status' => 'suspended', 'suspended_from' => 'active']);
        }, 409],
        'an automatic payment is still on' => [function ($test) {
            DB::table('billing_mandates')->insert(['tenant_id' => $test->tenant, 'subscription_id' => plansRow($test)->id, 'plan_version_id' => $test->basic->id, 'cycle' => 'monthly', 'currency' => 'INR',
                'amount_minor' => 50000, 'provider_account' => str_repeat('c', 64), 'provider_subscription_id' => 'sub_x', 'provider_plan_id' => 'plan_x', 'state' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }, 409],
        'a bank transfer is being checked' => [function ($test) {
            plansTransfer($test, $test->pro, 'monthly');
        }, 409],
    ]);

    it('has one checkout open at a time, and a cancelled one makes room', function () {
        plansPaid($this, $this->basic, 'monthly', 20);
        $first = plansOrder($this, $this->pro, 'monthly')->assertOk()->json('data.id');
        expect(plansOrder($this, $this->pro, 'monthly')->assertOk()->json('data.id'))->toBe($first);
        plansOrder($this, $this->pro, 'annual')->assertConflict();
        $this->get(PLANS_PAGE)->assertOk()->assertSee('Upgrade checkout in progress')->assertSee('Continue existing upgrade')->assertSee('Cancel pending order');
        $this->postJson(PLANS_ORDERS.'/'.$first.'/cancel')->assertOk();
        expect(plansOrder($this, $this->pro, 'annual')->assertOk()->json('data.id'))->not->toBe($first);
    });

    it('applies one payment once', function () {
        plansPaid($this, $this->basic, 'monthly', 330);
        $order = plansOrder($this, $this->pro, 'monthly')->assertOk()->json('data.id');
        plansVerify($this, $order)->assertOk();
        $ends = plansRow($this)->ends_at;
        plansVerify($this, $order)->assertOk();
        expect(plansRow($this)->ends_at)->toBe($ends)->and(DB::table('saas_invoices')->where('tenant_id', $this->tenant)->count())->toBe(1);
    });

    it('does not guess when staff moved the company in the meantime', function () {
        plansPaid($this, $this->basic, 'monthly', 20);
        $order = plansOrder($this, $this->pro, 'monthly')->assertOk()->json('data.id');
        plansPaid($this, plansOf('Other', 900), 'monthly', 20);
        plansVerify($this, $order)->assertConflict();
        expect(DB::table('billing_captures')->where('tenant_id', $this->tenant)->count())->toBe(0)->and(DB::table('billing_orders')->where('public_id', $order)->value('status'))->toBe('ready');
    });

    it('is offered on Plan & Billing with what happens to the days left', function () {
        plansPaid($this, $this->basic, 'monthly', 330);
        $this->signIntoPanel($this->owner);
        $this->get(PLANS_PAGE)->assertOk()->assertSee('Upgrade to Pro')->assertSee('Upgrade with Razorpay test checkout')
            ->assertSee('Your Basic plan is paid for 330 more days. That money is not lost.')->assertSee('Monthly: 83 days + 1 month, until about')->assertSee('Yearly: 99 days + 12 months')
            ->assertDontSee('Self-serve online upgrade')->assertDontSee('cannot be changed online');
        DB::table('tenant_subscriptions')->where('tenant_id', $this->tenant)->update(['status' => 'suspended', 'suspended_from' => 'active']);
        $this->get(PLANS_PAGE)->assertOk()->assertDontSee('Upgrade with Razorpay');
    });
});

describe('a company that paid before and is on Free now', function () {
    it('buys a plan online again and starts today', function (Closure $given, string $plan, string $cycle) {
        plansPaid($this, $this->basic, 'monthly', -1, 'expired');
        $given($this);
        $this->signIntoPanel($this->owner);
        $this->get(PLANS_PAGE)->assertOk()->assertSee('Upgrade with Razorpay test checkout')->assertDontSee('That money is not lost');
        $row = plansBuy($this, $this->{$plan}, $cycle);
        $expected = CarbonImmutable::instance(BillingCycle::addPeriod(CarbonImmutable::now('UTC'), $cycle));
        expect((int) $row->plan_version_id)->toBe($this->{$plan}->id)->and($row->status)->toBe('active')
            ->and(abs(CarbonImmutable::parse($row->ends_at, 'UTC')->diffInSeconds($expected)))->toBeLessThan(120.0)
            ->and(abs(CarbonImmutable::parse($row->starts_at, 'UTC')->diffInSeconds(now())))->toBeLessThan(120.0);
    })->with([
        'it switched to Free itself' => [function ($test) {
            plansSignIn($test, $test->owner);
            $test->post(PLANS_PAGE.'/switch-to-free')->assertSessionHasNoErrors()->assertRedirect();
        }],
        'the free period was renewed since' => [function ($test) {
            app(ManageSubscriptions::class)->startFreePeriod(plansRow($test), $test->free);
            DB::table('tenant_subscriptions')->where('tenant_id', $test->tenant)->update(['starts_at' => now()->subDays(40), 'ends_at' => now()->subDays(9), 'grace_ends_at' => now()->subDay()]);
            app(ManageSubscriptions::class)->refreshTenant($test->tenant);
        }],
        'staff put it on Free while paid days were left' => [fn ($test) => DB::table('tenant_subscriptions')->where('tenant_id', $test->tenant)
            ->update(['plan_id' => $test->free->plan_id, 'plan_version_id' => $test->free->id, 'status' => 'active', 'starts_at' => now()->subDays(5), 'ends_at' => now()->addDays(25), 'grace_ends_at' => now()->addDays(32)])],
    ])->with([['basic', 'monthly'], ['pro', 'annual']]);
});

afterEach(fn () => app(TenantContext::class)->clear());
