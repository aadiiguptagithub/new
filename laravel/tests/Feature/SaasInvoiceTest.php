<?php

use App\Domain\Identity\Models\PlatformUser;
use App\Infrastructure\Billing\RazorpayAccount;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('B03 manual approval snapshots one invoice and finance approves bounded partial and full refunds', function () {
    $this->withCredentials();
    ['actor' => $maker, 'tenant' => $tenant] = $this->entitlementFixture();
    $this->signIntoPanel($maker);
    $manualUrl = 'http://admin.atelier.test/payments/manual';
    $this->post($manualUrl, ['company' => $tenant->public_id, 'method' => 'cash', 'request_key' => (string) Str::uuid()])->assertRedirect();
    $payment = DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)->firstOrFail();
    $this->assertDatabaseMissing('saas_invoices', ['tenant_id' => $tenant->id]);

    $reviewer = PlatformUser::factory()->create(['role' => 'finance', 'password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($reviewer);
    $this->post($manualUrl.'/'.$payment->public_id.'/review', ['decision' => 'approve'])->assertRedirect();
    $this->post($manualUrl.'/'.$payment->public_id.'/review', ['decision' => 'approve'])->assertRedirect();
    $number = 'ABQ-MN-'.$payment->public_id;
    $url = 'http://admin.atelier.test/invoices/'.$number;
    $invoice = DB::table('saas_invoices')->where('number', $number)->firstOrFail();
    $this->assertDatabaseHas('saas_email_outbox', ['tenant_id' => $tenant->id, 'template' => 'subscription-invoice', 'event_key' => $number, 'state' => 'pending']);
    expect($invoice->company_name)->toBe($tenant->name)->and((int) $invoice->amount_minor)->toBe(10000)
        ->and($invoice->cycle)->toBe('monthly');
    expect(DB::table('saas_invoices')->where('tenant_id', $tenant->id)->count())->toBe(1);
    DB::table('tenants')->where('id', $tenant->id)->update(['name' => 'A changed company name']);
    $this->get($url)->assertOk()->assertSee('Subscription invoice')->assertSee($number)
        ->assertSee($invoice->company_name)->assertDontSee('A changed company name');

    $refund = ['refund_reference' => 'cash-receipt-01', 'amount' => '30.50', 'request_key' => (string) Str::uuid()];
    $this->post($url.'/refunds', $refund)->assertRedirect($url);
    $this->post($url.'/refunds', $refund)->assertRedirect($url);
    $this->postJson($url.'/refunds', array_replace($refund, ['amount' => '30.51']))->assertConflict();
    $this->postJson($url.'/refunds', array_replace($refund, ['request_key' => (string) Str::uuid(), 'refund_reference' => 'CASH-RECEIPT-01']))->assertConflict();
    $this->postJson($url.'/refunds', array_replace($refund, ['request_key' => (string) Str::uuid(), 'refund_reference' => 'over-budget', 'amount' => '69.51']))->assertConflict();
    $first = DB::table('saas_refunds')->where('invoice_id', $invoice->id)->firstOrFail();
    expect($first->reference)->not->toBe($refund['refund_reference'])->and(Crypt::decryptString($first->reference))->toBe($refund['refund_reference']);
    $reviewUrl = $url.'/refunds/'.$first->public_id.'/review';
    $this->postJson($reviewUrl, ['decision' => 'approve'])->assertConflict();

    $this->signIntoPanel($maker);
    $dashboard = $this->get('http://admin.atelier.test/')->assertOk();
    expect(array_sum($dashboard->viewData('revenue')))->toBeGreaterThanOrEqual(10000);
    $dashboard->assertSee('Customer workspaces')->assertSee('Company / owner')->assertSee('Renewal / expiry');
    $this->post($reviewUrl, ['decision' => 'approve'])->assertRedirect($url);
    $this->post($reviewUrl, ['decision' => 'approve'])->assertRedirect($url);
    $this->postJson($reviewUrl, ['decision' => 'reject'])->assertConflict();
    $this->assertDatabaseHas('saas_refunds', ['id' => $first->id, 'amount_minor' => 3050, 'state' => 'approved']);
    expect(DB::table('platform_audit_events')->where('subject', $first->public_id)->where('action', 'billing.refund.approved')->count())->toBe(1);

    config(['boq.chromium_binary' => false]);
    $pdf = $this->get($url.'/pdf?download=1')->assertOk()->assertDownload()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-');
    $csv = $this->get('http://admin.atelier.test/invoices/export?q='.$number)->assertOk()->streamedContent();
    expect($csv)->toContain('partially_refunded');

    $ledger = 'http://admin.atelier.test/invoices?q='.$number.'&status=';
    foreach (['paid' => [0, 0, 0], 'refunded' => [1, 10000, 3050], 'cancelled' => [0, 0, 0]] as $status => $expected) {
        $totals = $this->get($ledger.$status)->assertOk()->viewData('totals');
        expect([(int) $totals->invoices, (int) $totals->received, (int) $totals->refunded])->toBe($expected);
    }

    $reservation = ['refund_reference' => 'cash-receipt-rejected', 'amount' => '69.50', 'request_key' => (string) Str::uuid()];
    $this->postJson($url.'/refunds', array_replace($reservation, ['amount' => '0.00']))->assertConflict();
    $this->postJson($url.'/refunds', array_replace($reservation, ['amount' => '69.501']))->assertUnprocessable();
    $this->post($url.'/refunds', $reservation)->assertRedirect();
    $reserved = DB::table('saas_refunds')->where('invoice_id', $invoice->id)->where('state', 'pending')->firstOrFail();
    $this->signIntoPanel($reviewer);
    $this->post($url.'/refunds/'.$reserved->public_id.'/review', ['decision' => 'reject'])->assertRedirect();
    $this->assertDatabaseHas('saas_refunds', ['id' => $reserved->id, 'state' => 'rejected']);

    $this->signIntoPanel($maker);
    $this->post($url.'/refunds', ['refund_reference' => 'cash-receipt-02', 'amount' => '69.50', 'request_key' => (string) Str::uuid()])->assertRedirect();
    $remaining = DB::table('saas_refunds')->where('invoice_id', $invoice->id)->where('state', 'pending')->firstOrFail();
    $this->signIntoPanel($reviewer);
    $this->post($url.'/refunds/'.$remaining->public_id.'/review', ['decision' => 'approve'])->assertRedirect();
    $this->get($url)->assertOk()->assertSee('INR 0.00')->assertDontSee('Record a completed refund');
    $this->get('http://admin.atelier.test/payments')->assertOk()->assertSee($number);
    $this->get('http://admin.atelier.test/refunds')->assertOk()->assertSee($number);
    $export = $this->get('http://admin.atelier.test/invoices/export?company='.$tenant->public_id)->assertOk()->assertDownload('saas-settlements.csv');
    expect($export->streamedContent())->toContain($number, $invoice->company_name, ',10000,10000,INR');
    $emptyExport = $this->get('http://admin.atelier.test/invoices/export?company='.Str::ulid())->assertOk();
    expect($emptyExport->streamedContent())->not->toContain($number);
    expect((int) DB::table('saas_refunds')->where('invoice_id', $invoice->id)->where('state', 'approved')->sum('amount_minor'))->toBe(10000)
        ->and((int) DB::table('saas_invoices')->where('id', $invoice->id)->value('amount_minor'))->toBe(10000)
        ->and(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1);
});

test('the invoice list of one company can be exported whichever address the page has', function (string $address) {
    ['actor' => $maker, 'tenant' => $tenant] = $this->entitlementFixture();
    DB::table('tenants')->where('id', $tenant->id)->update(['url_reference' => 'a-long-named-interior-studio-'.Str::lower(Str::random(6))]);
    $this->signIntoPanel($maker);
    $company = DB::table('tenants')->where('id', $tenant->id)->first(['id', 'public_id', 'url_reference']);
    $sent = ['name' => $company->url_reference, 'id' => $company->public_id, 'nobody' => 'a-studio-that-does-not-exist-anywhere', 'none' => null][$address];

    $this->get('http://admin.atelier.test/invoices/export'.($sent === null ? '' : '?company='.$sent))->assertOk()->assertDownload('saas-settlements.csv');
    $known = in_array($address, ['name', 'id'], true);
    $this->assertDatabaseHas('platform_audit_events', ['actor_id' => $maker->id, 'action' => 'billing.ledger.exported',
        'subject' => $known ? $company->public_id : $maker->public_id, 'tenant_id' => $known ? $company->id : null]);
})->with(['name', 'id', 'nobody', 'none']);

test('B03 only the original merchant and processed provider refund match an invoice', function () {
    $this->withCredentials();
    ['actor' => $maker, 'tenant' => $tenant, 'plan' => $plan, 'user' => $customer] = $this->entitlementFixture();
    $source = (string) Str::ulid();
    $number = 'ABQ-RZ-'.$source;
    $invoiceId = DB::table('saas_invoices')->insertGetId([
        'number' => $number, 'tenant_id' => $tenant->id, 'plan_version_id' => $plan->published_version_id,
        'company_name' => $tenant->name, 'plan_name' => $plan->name, 'source' => 'checkout', 'source_id' => 900000000,
        'channel' => 'razorpay', 'cycle' => 'monthly', 'amount_minor' => 10000, 'currency' => 'INR', 'issued_at' => now(),
        'provider_account' => RazorpayAccount::merchantFingerprint('acc_invoiceFixture'), 'provider_payment_id' => 'pay_invoiceFixture',
    ]);
    $url = 'http://admin.atelier.test/invoices/'.$number;
    $payload = ['refund_reference' => 'rfnd_invoiceFixture', 'request_key' => (string) Str::uuid()];
    $this->signIntoPanel($customer);
    $this->get('http://app.atelier.test/invoices/'.$number)->assertNotFound();

    $support = PlatformUser::factory()->create(['role' => 'support', 'password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($support);
    $this->get($url)->assertForbidden();
    $this->get('http://admin.atelier.test/invoices/export')->assertForbidden();
    $this->postJson($url.'/refunds', $payload)->assertForbidden();
    $this->signIntoPanel($maker);

    config(['billing.razorpay_test_checkout' => true]);
    $checkoutAccount = static function (string $merchant): void {
        DB::table('platform_settings')->updateOrInsert(['section' => 'gateway'], ['revision' => 1, 'sealed_value' => Crypt::encryptString(json_encode([
            'gateway_mode' => 'test', 'key_id' => 'rzp_test_invoiceFixture', 'gateway_secret' => 'invoice-fixture-only',
            'gateway_account_id' => $merchant, 'webhook_secret' => 'invoice-webhook-fixture-only',
        ], JSON_THROW_ON_ERROR)), 'updated_at' => now()]);
    };
    Http::preventStrayRequests();
    $checkoutAccount('acc_foreignFixture');
    $providerRefund = ['id' => 'rfnd_invoiceFixture', 'entity' => 'refund', 'status' => 'processed', 'amount' => 10000,
        'payment_id' => 'pay_invoiceFixture', 'currency' => 'INR'];
    Http::fake(['https://api.razorpay.com/v1/refunds/rfnd_invoiceFixture' => Http::sequence()
        ->push(array_replace($providerRefund, ['status' => 'pending']))
        ->push(array_replace($providerRefund, ['payment_id' => 'pay_wrongFixture']))
        ->push(array_replace($providerRefund, ['currency' => 'USD']))
        ->push($providerRefund)
        ->push(array_replace($providerRefund, ['amount' => 5000]))
        ->push($providerRefund),
    ]);
    $this->postJson($url.'/refunds', $payload)->assertConflict();
    Http::assertNothingSent();

    $checkoutAccount('acc_invoiceFixture');
    $this->postJson($url.'/refunds', $payload + ['amount' => '1.00'])->assertUnprocessable();
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $this->postJson($url.'/refunds', $payload)->assertConflict();
    }
    $this->assertDatabaseMissing('saas_refunds', ['invoice_id' => $invoiceId]);
    $this->post($url.'/refunds', $payload)->assertRedirect($url);
    $refund = DB::table('saas_refunds')->where('invoice_id', $invoiceId)->firstOrFail();
    $other = 'ABQ-RZ-'.Str::ulid();
    $copy = (array) DB::table('saas_invoices')->where('id', $invoiceId)->firstOrFail();
    unset($copy['id']);
    DB::table('saas_invoices')->insert(array_replace($copy, ['number' => $other, 'source_id' => 900000001, 'provider_payment_id' => 'pay_otherFixture']));

    $this->signIntoPanel(PlatformUser::factory()->create(['role' => 'finance', 'password' => 'acceptance-test-passphrase']));
    $this->postJson('http://admin.atelier.test/invoices/'.$other.'/refunds/'.$refund->public_id.'/review', ['decision' => 'approve'])->assertNotFound();
    $this->postJson($url.'/refunds/'.$refund->public_id.'/review', ['decision' => 'approve'])->assertConflict();
    $this->assertDatabaseHas('saas_refunds', ['id' => $refund->id, 'state' => 'pending']);
    $this->post($url.'/refunds/'.$refund->public_id.'/review', ['decision' => 'approve'])->assertRedirect($url);
    $this->assertDatabaseHas('saas_refunds', ['id' => $refund->id, 'state' => 'approved', 'amount_minor' => 10000]);
    Http::assertSentCount(6);
    expect(Http::recorded(fn (Request $request) => $request->method() !== 'GET'))->toBeEmpty();
});
