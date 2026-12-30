<?php

use App\Domain\Billing\SaasFinanceReport;
use App\Domain\Billing\SaleTax;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\WorkspacePlanCards;
use App\Support\GstState;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\PlanStates;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, PlanStates::class);

const GST_ADMIN = 'http://admin.atelier.test';
const GST_APP = 'http://app.atelier.test';
const GST_SELLER = '27ABCDE1234F1Z5';

/** GST as SaaS Admin saved it. */
function gstSet(string $mode, string $rate = '18'): void
{
    DB::table('platform_settings')->updateOrInsert(['section' => 'tax'], ['revision' => 1, 'updated_at' => now(), 'sealed_value' => Crypt::encryptString(json_encode([
        'gst_mode' => $mode, 'gst_rate' => $rate, 'gst_gstin' => GST_SELLER, 'gst_legal_name' => 'Fixture Software Pvt Ltd', 'gst_address' => '1 Marine Drive, Mumbai 400001', 'gst_sac' => '997331',
    ], JSON_THROW_ON_ERROR))]);
}

function gstSignIn(object $test, object $who): void
{
    (fn () => $this->signIntoPanel($who))->call($test);
}

/** Pays online for a plan and returns the invoice. */
function gstPayOnline(object $test, object $version, string $cycle): object
{
    gstSignIn($test, $test->owner);
    $order = $test->withCredentials()->postJson(GST_APP.'/api/v1/billing/orders', ['plan_version' => $version->public_id, 'cycle' => $cycle, 'request_key' => (string) Str::uuid()])->assertOk()->json('data.id');
    $provider = (string) DB::table('billing_orders')->where('public_id', $order)->value('provider_order_id');
    $payment = 'pay_'.Str::after($provider, 'order_');
    $test->postJson(GST_APP.'/api/v1/billing/orders/'.$order.'/verify', ['razorpay_order_id' => $provider, 'razorpay_payment_id' => $payment,
        'razorpay_signature' => hash_hmac('sha256', $provider.'|'.$payment, 'payment-fixture-only')])->assertOk()->assertJsonPath('data.status', 'settled');

    return DB::table('saas_invoices')->where('tenant_id', $test->tenant)->latest('id')->firstOrFail();
}

/** Sends a bank transfer as the owner and returns the payment that waits. */
function gstTransfer(object $test, object $version, string $cycle): object
{
    gstSignIn($test, $test->owner);
    $test->post(GST_APP.'/billing/bank-transfer', ['plan_version' => $version->public_id, 'cycle' => $cycle, 'request_key' => (string) Str::uuid(), 'transaction_id' => 'UTR'.Str::upper(Str::random(12)),
        'proof' => UploadedFile::fake()->createWithContent('paid.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=', true))])
        ->assertSessionHasNoErrors()->assertRedirect();

    return DB::table('manual_subscription_payments')->where('tenant_id', $test->tenant)->where('state', 'pending')->sole();
}

function gstApprove(object $test, object $payment): object
{
    gstSignIn($test, $test->admin);
    $test->post(GST_ADMIN.'/payments/manual/'.$payment->public_id.'/review', ['decision' => 'approve', 'admin_password' => 'acceptance-test-passphrase'])->assertSessionHasNoErrors()->assertRedirect();

    return DB::table('saas_invoices')->where('source', 'manual')->where('source_id', $payment->id)->sole();
}

function gstForm(array $more = []): array
{
    return $more + ['request_key' => (string) Str::uuid(), 'revision' => (int) DB::table('platform_settings')->where('section', 'tax')->value('revision'), 'gst_mode' => 'extra', 'gst_rate' => '18',
        'gst_gstin' => GST_SELLER, 'gst_legal_name' => 'Fixture Software Pvt Ltd', 'gst_address' => '1 Marine Drive, Mumbai 400001', 'gst_sac' => '997331', 'admin_password' => 'acceptance-test-passphrase'];
}

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    config(['billing.razorpay_test_checkout' => true, 'company_documents.scanner' => null, 'company_documents.required' => false, 'boq.chromium_binary' => false]);
    DB::table('platform_settings')->where('section', 'tax')->delete();
    DB::table('platform_settings')->updateOrInsert(['section' => 'gateway'], ['revision' => 1, 'sealed_value' => Crypt::encryptString(json_encode([
        'gateway_mode' => 'test', 'key_id' => 'rzp_test_gstFixture', 'gateway_secret' => 'payment-fixture-only', 'gateway_account_id' => 'acc_gstFixture', 'webhook_secret' => 'webhook-fixture-only',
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
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $this->admin = $fixture['actor'];
    $this->owner = $fixture['user'];
    $this->tenant = $fixture['tenant']->id;
    $this->company = $fixture['tenant']->public_id;
    $this->studio = $this->planOnSale('Gst Studio', 100000)->publishedVersion;
});

describe('the amount', function () {
    it('is worked out to the paisa and never loses one', function (string $mode, string $rate, int $price, int $total, int $tax) {
        gstSet($mode, $rate);
        $sale = app(SaleTax::class);
        $charge = $sale->charge($price);
        expect($sale->total($price))->toBe($total)->and($charge['amount_minor'])->toBe($total);
        if ($mode === 'off') {
            expect($charge)->not->toHaveKey('tax')->and($sale->note())->toBe('')->and($sale->breakup($price))->toBeNull();

            return;
        }
        $saved = SaleTax::recorded((object) $charge);
        expect($saved['tax'])->toBe($tax)->and($saved['tax'] % 2)->toBe(0)->and($saved['price'])->toBe($price)->and($saved['rate'])->toBe($rate)
            ->and(SaleTax::price((object) $charge))->toBe($price)
            ->and((int) DB::selectOne('SELECT '.$sale->sqlTotal('?').' AS total', $mode === 'extra' ? [$price, $price] : [$price])->total)->toBe($total);
    })->with([
        'off' => ['off', '18', 100000, 100000, 0],
        '18% added' => ['extra', '18', 100000, 118000, 18000],
        '18% inside' => ['included', '18', 118000, 118000, 18000],
        '18% inside a round price' => ['included', '18', 100000, 100000, 15254],
        '5% added' => ['extra', '5', 99900, 104896, 4996],
        '12.5% added' => ['extra', '12.5', 100000, 112500, 12500],
        '28% added' => ['extra', '28', 1, 1, 0],
        'one rupee' => ['extra', '18', 100, 118, 18],
        '99 paise prices' => ['extra', '18', 99999, 117999, 18000],
        'the smallest rate' => ['extra', '0.25', 100000, 100250, 250],
        'a big plan' => ['extra', '18', 99999900, 117999882, 17999982],
    ]);

    it('counts as off when the rate is missing or senseless', function (mixed $rate) {
        gstSet('extra', (string) $rate);
        expect(app(SaleTax::class)->on())->toBeFalse()->and(app(SaleTax::class)->total(5000))->toBe(5000);
    })->with(['empty' => '', 'zero' => '0', 'words' => 'eighteen']);

    it('knows the state of a GSTIN', function (?string $gstin, ?string $state) {
        expect(GstState::code($gstin))->toBe($state);
    })->with([
        'Maharashtra' => [GST_SELLER, '27'], 'Delhi' => ['07ABCDE1234F1Z5', '07'], 'Ladakh' => ['38ABCDE1234F2ZA', '38'], 'no such state' => ['55ABCDE1234F1Z5', null],
        'too short' => ['27ABCDE1234F1Z', null], 'small letters' => ['27abcde1234f1z5', null], 'nothing' => [null, null], 'empty' => ['', null],
    ]);
});

describe('the setting', function () {
    it('saves, shows an example and keeps the details when it is switched off', function () {
        gstSignIn($this, $this->admin);
        $url = GST_ADMIN.'/settings/tax';
        $this->get($url)->assertOk()->assertSee('GST on plans')->assertSee('Companies pay the plan price only');
        $this->patch($url, gstForm(['gst_gstin' => ' 27abcde 1234f1z5 ']))->assertSessionHasNoErrors()->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('18%')->assertSee('Maharashtra (27)')->assertSee('₹1,180.00')->assertSee('₹1,000.00 + 18% GST ₹180.00');
        $this->patch($url, gstForm(['gst_mode' => 'included']))->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertSee('incl. 18% GST ₹152.54');
        $this->patch($url, ['gst_mode' => 'off'] + gstForm(['gst_rate' => '', 'gst_gstin' => '', 'gst_sac' => '']))->assertSessionHasNoErrors();
        expect(app(SaleTax::class)->on())->toBeFalse();
        $this->get($url)->assertOk()->assertSee(GST_SELLER)->assertSee('Companies pay the plan price only');
        $this->get(GST_ADMIN.'/settings/gateway')->assertOk()->assertSee('GST on plans');
    });

    it('refuses what a tax invoice cannot carry', function (array $input, string $field) {
        gstSignIn($this, $this->admin);
        $this->patchJson(GST_ADMIN.'/settings/tax', gstForm($input))->assertUnprocessable()->assertJsonValidationErrors($field);
        expect(DB::table('platform_settings')->where('section', 'tax')->exists())->toBeFalse();
    })->with([
        'no rate' => [['gst_rate' => ''], 'gst_rate'], 'a zero rate' => [['gst_rate' => '0'], 'gst_rate'], 'over 99' => [['gst_rate' => '180'], 'gst_rate'], 'a percent sign' => [['gst_rate' => '18%'], 'gst_rate'],
        'a minus' => [['gst_rate' => '-18'], 'gst_rate'], 'three decimals' => [['gst_rate' => '18.125'], 'gst_rate'],
        'no GSTIN' => [['gst_gstin' => ''], 'gst_gstin'], 'a wrong GSTIN' => [['gst_gstin' => '27ABCDE1234'], 'gst_gstin'], 'an unknown state' => [['gst_gstin' => '55ABCDE1234F1Z5'], 'gst_gstin'],
        'no name' => [['gst_legal_name' => ''], 'gst_legal_name'], 'no address' => [['gst_address' => ''], 'gst_address'],
        'no SAC' => [['gst_sac' => ''], 'gst_sac'], 'a goods code' => [['gst_sac' => '8471'], 'gst_sac'], 'an unknown choice' => [['gst_mode' => 'maybe'], 'gst_mode'],
    ]);

    it('is for the platform owner only', function (string $role) {
        gstSignIn($this, PlatformUser::factory()->create(['role' => $role, 'password' => 'acceptance-test-passphrase']));
        $this->get(GST_ADMIN.'/settings/tax')->assertForbidden();
        $this->patchJson(GST_ADMIN.'/settings/tax', gstForm())->assertForbidden();
    })->with(['finance', 'support']);

    it('asks for the database update before it can be switched on', function () {
        gstSignIn($this, $this->admin);
        Schema::partialMock()->shouldReceive('hasColumn')->with('billing_orders', 'tax')->andReturnFalse();
        $this->patchJson(GST_ADMIN.'/settings/tax', gstForm())->assertUnprocessable()->assertJsonValidationErrors('gst_mode');
        $this->patchJson(GST_ADMIN.'/settings/tax', gstForm(['gst_mode' => 'off']))->assertRedirect();
    });
});

describe('paying online', function () {
    it('charges and invoices the same amount', function (string $mode, string $cycle, int $total, ?int $tax, float $days) {
        gstSet($mode);
        $invoice = gstPayOnline($this, $this->studio, $cycle);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.razorpay.com/v1/orders' && $request['amount'] === $total);
        $row = $this->subscriptionOf($this->tenant);
        expect((int) $invoice->amount_minor)->toBe($total)->and($row->status)->toBe('active')
            ->and(CarbonImmutable::now('UTC')->diffInDays(CarbonImmutable::parse($row->ends_at, 'UTC')))->toBeGreaterThan($days);
        $printed = SaleTax::forInvoice($invoice);
        if ($tax === null) {
            expect($printed)->toBeNull();
        } else {
            expect($printed['taxable'] + array_sum(array_column($printed['lines'], 1)))->toBe($total)->and(array_sum(array_column($printed['lines'], 1)))->toBe($tax);
        }
        $this->get(GST_APP.'/billing')->assertOk()->assertSee(number_format($total / 100, 2));
        $pdf = $this->get(GST_APP.'/billing/invoices/'.$invoice->number.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        expect($pdf->getContent())->toStartWith('%PDF-');
    })->with([
        'off, monthly' => ['off', 'monthly', 100000, null, 27], 'off, yearly' => ['off', 'annual', 1000000, null, 360],
        'added, monthly' => ['extra', 'monthly', 118000, 18000, 27], 'added, yearly' => ['extra', 'annual', 1180000, 180000, 360],
        'inside, monthly' => ['included', 'monthly', 100000, 15254, 27], 'inside, yearly' => ['included', 'annual', 1000000, 152542, 360],
    ]);

    it('asks to cancel an open order that was made with other GST', function () {
        gstSignIn($this, $this->owner);
        $order = fn () => $this->postJson(GST_APP.'/api/v1/billing/orders', ['plan_version' => $this->studio->public_id, 'cycle' => 'monthly', 'request_key' => (string) Str::uuid()]);
        $first = $order()->assertOk()->json('data.id');
        expect($order()->assertOk()->json('data.id'))->toBe($first);
        gstSet('extra');
        $order()->assertConflict();
        $this->post(GST_APP.'/billing/orders/'.$first.'/cancel', ['admin_password' => 'acceptance-test-passphrase'])->assertRedirect();
        expect($order()->assertOk()->json('data.amount_minor'))->toBe(118000);
        $page = $this->get(GST_APP.'/billing/orders/'.DB::table('billing_orders')->where('tenant_id', $this->tenant)->latest('id')->value('public_id'))->assertOk();
        $page->assertSee('1,180.00')->assertSee('with 18% GST of 180.00');
        expect(json_encode($order()->json()))->not->toContain('27ABCDE');
    });

    it('refuses an amount Razorpay orders cannot hold', function () {
        $dear = $this->planOnSale('Gst Giant', 90000000)->publishedVersion;
        gstSet('extra');
        gstSignIn($this, $this->owner);
        $this->postJson(GST_APP.'/api/v1/billing/orders', ['plan_version' => $dear->public_id, 'cycle' => 'annual', 'request_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('cycle');
    });
});

describe('paying by bank or at the desk', function () {
    it('asks for the amount with GST and splits it by the state of the company', function (?string $gstin, array $lines, string $supply) {
        gstSet('extra');
        DB::table('tenants')->where('id', $this->tenant)->update(['gstin' => $gstin]);
        gstSignIn($this, $this->owner);
        $this->get(GST_APP.'/billing')->assertOk()->assertSee('₹1,180.00 · Monthly')->assertSee('₹1,000.00 + 18% GST ₹180.00')->assertSee('+ 18% GST');
        $payment = gstTransfer($this, $this->studio, 'monthly');
        expect((int) $payment->amount_minor)->toBe(118000)
            ->and((string) DB::table('support_messages')->where('tenant_id', $this->tenant)->latest('id')->value('body'))->toContain('₹1,180.00 (₹1,000.00 + 18% GST ₹180.00)');
        $invoice = gstApprove($this, $payment);
        $printed = SaleTax::forInvoice($invoice);
        expect($printed['lines'])->toBe($lines)->and($printed['supply'])->toBe($supply)->and($printed['taxable'])->toBe(100000);
        $page = $this->get(GST_ADMIN.'/invoices/'.$invoice->number)->assertOk()->assertSee('Tax Invoice')->assertSee(GST_SELLER)->assertSee('Fixture Software Pvt Ltd')->assertSee('SAC 997331')
            ->assertSee('Taxable value')->assertSee('Place of supply: '.$supply)->assertSee('Tax is not payable on reverse charge.');
        foreach ($lines as [$label]) {
            $page->assertSee($label);
        }
        // What is printed does not move when the company or the setting changes later.
        DB::table('tenants')->where('id', $this->tenant)->update(['gstin' => '29ABCDE1234F1Z5']);
        gstSet('extra', '28');
        expect(SaleTax::forInvoice(DB::table('saas_invoices')->find($invoice->id)))->toBe($printed);
    })->with([
        'the same state' => ['27PQRST6789G1Z2', [['CGST 9%', 9000], ['SGST 9%', 9000]], 'Maharashtra (27)'],
        'another state' => ['07PQRST6789G1Z2', [['IGST 18%', 18000]], 'Delhi (07)'],
        'no GSTIN' => [null, [['CGST 9%', 9000], ['SGST 9%', 9000]], 'Maharashtra (27)'],
        'an old wrong GSTIN' => ['XX', [['CGST 9%', 9000], ['SGST 9%', 9000]], 'Maharashtra (27)'],
    ]);

    it('approves a payment with the GST it was asked with', function (string $then, string $thenRate, string $now, string $nowRate, int $amount, bool $tax) {
        gstSet($then, $thenRate);
        $payment = gstTransfer($this, $this->studio, 'monthly');
        gstSet($now, $nowRate);
        $invoice = gstApprove($this, $payment);
        expect((int) $invoice->amount_minor)->toBe($amount)->and(SaleTax::forInvoice($invoice) !== null)->toBe($tax)->and($this->subscriptionOf($this->tenant)->status)->toBe('active');
    })->with([
        'switched on meanwhile' => ['off', '18', 'extra', '18', 100000, false],
        'switched off meanwhile' => ['extra', '18', 'off', '18', 118000, true],
        'another rate meanwhile' => ['extra', '18', 'extra', '28', 118000, true],
        'inside instead of added' => ['extra', '18', 'included', '18', 118000, true],
    ]);

    it('records the desk payment with GST', function (string $mode, int $amount) {
        gstSet($mode);
        gstSignIn($this, $this->admin);
        $price = 10000;
        $this->get(GST_ADMIN.'/payments/manual')->assertOk()->assertSee('₹'.number_format($amount / 100, 2));
        $label = $this->getJson(route('platform.api.companies.picker', ['scope' => 'paid']).'&q='.urlencode((string) DB::table('tenants')->where('id', $this->tenant)->value('name')))->assertOk()->json('options.0.label');
        expect($label)->toEndWith('₹'.number_format($amount / 100, 2));
        $this->post(GST_ADMIN.'/payments/manual', ['company' => $this->company, 'method' => 'cash', 'request_key' => (string) Str::uuid(), 'admin_password' => 'acceptance-test-passphrase'])->assertSessionHasNoErrors()->assertRedirect();
        $payment = DB::table('manual_subscription_payments')->where('tenant_id', $this->tenant)->sole();
        expect((int) $payment->amount_minor)->toBe($amount)->and(SaleTax::price($payment))->toBe($price);
        gstSignIn($this, $second = PlatformUser::factory()->create(['role' => 'owner', 'password' => 'acceptance-test-passphrase']));
        $this->admin = $second;
        expect((int) gstApprove($this, $payment)->amount_minor)->toBe($amount);
    })->with(['off' => ['off', 10000], 'added' => ['extra', 11800], 'inside' => ['included', 10000]]);

    it('lets the whole amount with GST be refunded, not more', function () {
        gstSet('extra');
        $invoice = gstApprove($this, gstTransfer($this, $this->studio, 'monthly'));
        $url = GST_ADMIN.'/invoices/'.$invoice->number.'/refunds';
        $refund = fn (string $amount) => $this->postJson($url, ['refund_reference' => 'BACK-'.Str::random(6), 'amount' => $amount, 'request_key' => (string) Str::uuid(), 'admin_password' => 'acceptance-test-passphrase']);
        $refund('1180.01')->assertConflict();
        $refund('1180.00')->assertRedirect();
    });
});

describe('everything else', function () {
    it('links an automatic payment only when Razorpay charges the price with GST', function (string $mode, int $charged, bool $linked) {
        gstSet($mode);
        config(['billing.razorpay_test_mandates' => true]);
        $subscription = $this->subscriptionOf($this->tenant)->public_id;
        Http::fake([
            'https://api.razorpay.com/v1/subscriptions/sub_gstFixture' => Http::response(['entity' => 'subscription', 'id' => 'sub_gstFixture', 'plan_id' => 'plan_gstFixture', 'status' => 'active', 'quantity' => 1, 'notes' => ['atelier_subscription' => $subscription]]),
            'https://api.razorpay.com/v1/plans/plan_gstFixture' => Http::response(['entity' => 'plan', 'id' => 'plan_gstFixture', 'interval' => 1, 'period' => 'monthly', 'item' => ['amount' => $charged, 'currency' => 'INR']]),
        ]);
        $this->artisan('billing:link-test-mandate', ['subscription' => $subscription, 'mandate' => 'sub_gstFixture'])->assertExitCode($linked ? 0 : 1);
        $mandate = DB::table('billing_mandates')->where('tenant_id', $this->tenant)->first();
        $linked
            ? expect((int) $mandate->amount_minor)->toBe($charged)->and(SaleTax::price($mandate))->toBe(10000)
            : expect($mandate)->toBeNull();
    })->with([
        'off' => ['off', 10000, true], 'off, but Razorpay adds it' => ['off', 11800, false],
        'added' => ['extra', 11800, true], 'added, but Razorpay does not' => ['extra', 10000, false], 'inside' => ['included', 10000, true],
    ]);

    it('leaves invoices without GST as they were', function () {
        $invoice = gstApprove($this, gstTransfer($this, $this->studio, 'monthly'));
        gstSet('extra');
        expect($invoice->tax)->toBeNull();
        $this->get(GST_ADMIN.'/invoices/'.$invoice->number)->assertOk()->assertSee('Subscription invoice')->assertSee('Subtotal')->assertDontSee('Tax Invoice')->assertDontSee('CGST')->assertDontSee('Place of supply');
    });

    it('says on the website and at sign-up what the price is', function (string $mode, string $note) {
        gstSet($mode);
        $cards = app()->make(WorkspacePlanCards::class)->all();
        $paid = array_values(array_filter($cards, fn (array $card): bool => $card['name'] === 'Gst Studio'));
        expect($paid[0]['gst'])->toBe($note)->and($paid[0]['cycles']['annual']['gst'])->toBe($note)->and($paid[0]['price'])->toBe('₹1,000');
        foreach ($cards as $card) {
            expect($card['price'] === 'Free' ? $card['gst'] : '')->toBe('');
        }
    })->with(['off' => ['off', ''], 'added' => ['extra', '+ 18% GST'], 'inside' => ['included', 'incl. 18% GST']]);

    it('counts a renewal that is owed with its GST', function (string $mode, int $owed) {
        $this->planState($this->tenant, 'over long ago');
        DB::table('subscription_period_grants')->insert(['tenant_id' => $this->tenant, 'subscription_id' => $this->subscriptionOf($this->tenant)->id, 'verification_hash' => hash('sha256', (string) Str::uuid()),
            'payload_hash' => str_repeat('a', 64), 'response' => '{}', 'created_at' => now()]);
        gstSet($mode);
        $row = app(SaasFinanceReport::class)->outstanding()->where('company_name', DB::table('tenants')->where('id', $this->tenant)->value('name'))->sum('amount_minor');
        expect((int) $row)->toBe($owed);
    })->with(['off' => ['off', 10000], 'added' => ['extra', 11800], 'inside' => ['included', 10000]]);

    it('works for a studio that changes its plan: the days left are worth the price without GST', function () {
        gstSet('extra');
        gstPayOnline($this, $this->studio, 'monthly');
        $half = $this->planOnSale('Gst Half', 50000)->publishedVersion;
        gstPayOnline($this, $half, 'monthly');
        $days = CarbonImmutable::now('UTC')->diffInDays(CarbonImmutable::parse($this->subscriptionOf($this->tenant)->ends_at, 'UTC'));
        expect($days)->toBeGreaterThan(82)->toBeLessThan(95);
    });
});
