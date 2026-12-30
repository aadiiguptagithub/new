<?php

use App\Domain\Billing\KeptInvoices;
use App\Domain\Billing\SaasFinanceReport;
use App\Domain\Identity\Models\PlatformUser;
use App\Infrastructure\Billing\RazorpayAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const KEPT_ADMIN = 'http://admin.atelier.test';

/** The number of a paid invoice of this company: by bank, UPI or cash with its payment record, or by Razorpay. */
function keptInvoice(object $test, string $channel, int $rupees = 1180, array $more = []): string
{
    $id = (string) Str::ulid();
    $online = $channel === 'razorpay';
    $source = random_int(900_000_000, 999_999_999);
    if (! $online) {
        $source = DB::table('manual_subscription_payments')->insertGetId([
            'public_id' => $id, 'tenant_id' => $test->company->id, 'subscription_id' => $test->subscription->id, 'plan_version_id' => $test->version,
            'subscription_revision' => 1, 'method' => $channel, 'state' => 'approved', 'amount_minor' => $rupees * 100, 'currency' => 'INR', 'cycle' => 'annual',
            'transaction_reference' => $channel === 'cash' ? null : Crypt::encryptString('UTR'.$id), 'transaction_digest' => $channel === 'cash' ? null : hash('sha256', $id),
            'proof_path' => $channel === 'cash' ? null : 'proofs/'.$id.'.png', 'proof_digest' => $channel === 'cash' ? null : hash('sha256', 'proof'.$id),
            'recorded_by' => $test->admin->id, 'reviewed_by' => $test->second->id, 'request_key_hash' => hash('sha256', (string) Str::uuid()), 'reviewed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    DB::table('saas_invoices')->insert($more + [
        'number' => ($online ? 'ABQ-RZ-' : 'ABQ-MN-').$id, 'tenant_id' => $test->company->id, 'plan_version_id' => $test->version, 'company_name' => $test->company->name,
        'plan_name' => 'Studio', 'source' => $online ? 'checkout' : 'manual', 'source_id' => $source, 'channel' => $channel, 'cycle' => 'annual', 'amount_minor' => $rupees * 100, 'currency' => 'INR',
        'provider_account' => $online ? (new RazorpayAccount('rzp_test_kept', '', 'acc_kept', null))->fingerprint() : null, 'provider_payment_id' => $online ? 'pay_'.substr($id, 0, 14).random_int(100, 999) : null, 'issued_at' => now()->subDays(3),
    ]);

    return ($online ? 'ABQ-RZ-' : 'ABQ-MN-').$id;
}

function keptRefund(object $test, string $number, int $rupees, string $state): string
{
    $id = (string) Str::ulid();
    $invoice = DB::table('saas_invoices')->where('number', $number)->sole();
    DB::table('saas_refunds')->insert(['public_id' => $id, 'tenant_id' => $invoice->tenant_id, 'invoice_id' => $invoice->id, 'reference' => Crypt::encryptString('REF-'.$id),
        'reference_hash' => hash('sha256', $id), 'amount_minor' => $rupees * 100, 'state' => $state, 'recorded_by' => $test->second->id, 'request_key_hash' => hash('sha256', (string) Str::uuid()),
        'reviewed_by' => $state === 'pending' ? null : $test->admin->id, 'reviewed_at' => $state === 'pending' ? null : now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function keptDelete(object $test): void
{
    $test->deleteJson(KEPT_ADMIN.'/companies/'.$test->company->public_id, [
        'request_key' => (string) Str::uuid(), 'revision' => DB::table('tenants')->where('id', $test->company->id)->value('revision'), 'admin_password' => 'acceptance-test-passphrase',
    ])->assertOk()->assertJsonPath('deleted', true);
    expect(DB::table('tenants')->where('id', $test->company->id)->exists())->toBeFalse();
}

/** What the finance report says this company paid and got back, in rupees. */
function keptTotals(object $test): array
{
    $sum = fn (string $kind): int => (int) app(SaasFinanceReport::class)->activity(CarbonImmutable::now('UTC')->subDays(30), CarbonImmutable::now('UTC')->addDay(), null, $kind)
        ->where('company_name', $test->company->name)->sum('amount_minor');

    return [$sum('paid') / 100, $sum('refunded') / 100];
}

beforeEach(function () {
    $this->withCredentials();
    Storage::fake('local');
    config(['boq.chromium_binary' => false]);
    $fixture = $this->entitlementFixture();
    $this->admin = $fixture['actor'];
    $this->second = PlatformUser::factory()->create(['role' => 'owner', 'password' => 'acceptance-test-passphrase']);
    $this->version = $fixture['plan']->latest_version_id;
    DB::table('tenants')->where('id', $fixture['tenant']->id)->update([
        'name' => 'Kept Interiors '.Str::random(6), 'contact_name' => 'Asha Verma', 'contact_email' => 'accounts@kept.example', 'phone' => '9811100022',
        'city' => 'Jaipur', 'business_address' => '14 Civil Lines', 'gstin' => '08ABCDE1234F1Z5',
    ]);
    $this->company = $fixture['tenant']->fresh();
    $this->subscription = DB::table('tenant_subscriptions')->where('tenant_id', $this->company->id)->sole();
    $this->signIntoPanel($this->admin);
});

test('an invoice keeps the company and payment details it shows', function (string $channel, bool $details) {
    if (! $details) {
        DB::table('tenants')->where('id', $this->company->id)->update(['phone' => null, 'city' => null, 'business_address' => null, 'gstin' => null]);
    }
    $number = keptInvoice($this, $channel);
    $before = $this->get(KEPT_ADMIN.'/invoices/'.$number)->assertOk()->assertDontSee('Company deleted');
    $shown = $before->viewData('paper')['payment']['Payment ID'];
    keptDelete($this);

    $page = $this->get(KEPT_ADMIN.'/invoices/'.$number)->assertOk()->assertSee('Company deleted')->assertSee($this->company->name)->assertSee('Asha Verma')->assertSee('accounts@kept.example')->assertSee('Paid');
    expect($page->viewData('paper')['payment']['Payment ID'])->toBe($shown)->not->toBeNull();
    $details
        ? $page->assertSee('08ABCDE1234F1Z5')->assertSee('14 Civil Lines, Jaipur')->assertSee('9811100022')
        : $page->assertDontSee('GSTIN');
    in_array($channel, ['upi', 'bank_transfer'], true)
        ? $page->assertSee('Transaction ID')->assertSee('UTR'.substr($number, 7))
        : $page->assertDontSee('Transaction ID');
    expect((string) DB::table('saas_invoices')->where('number', $number)->value('deleted_company'))->not->toContain('UTR');

    $pdf = $this->get(KEPT_ADMIN.'/invoices/'.$number.'/pdf?download=1')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-');
})->with([
    'bank transfer' => ['bank_transfer', true], 'UPI' => ['upi', true], 'cash' => ['cash', true], 'Razorpay' => ['razorpay', true],
    'bank transfer, few details' => ['bank_transfer', false], 'Razorpay, few details' => ['razorpay', false],
]);

test('totals are the same before and after, and counted once', function (array $invoices, array $refunds, array $expected) {
    $numbers = array_map(fn (array $row): string => keptInvoice($this, $row[0], $row[1], ($row[2] ?? null) === 'cancelled'
        ? ['cancelled_at' => now(), 'cancelled_by' => $this->admin->id, 'cancel_reason' => 'Entered twice'] : []), $invoices);
    foreach ($refunds as [$at, $rupees, $state]) {
        keptRefund($this, $numbers[$at], $rupees, $state);
    }
    $dashboard = fn (): array => array_map('intval', (array) DB::table('saas_invoices')->whereNull('cancelled_at')->selectRaw('SUM(amount_minor) AS paid, COUNT(*) AS invoices')->first());
    $all = $dashboard();
    expect(keptTotals($this))->toEqual($expected);

    keptDelete($this);

    expect(keptTotals($this))->toEqual($expected)
        ->and($dashboard())->toBe($all)
        ->and(DB::table('saas_invoices')->where('tenant_id', $this->company->id)->count())->toBe(count($invoices))
        ->and(DB::table('saas_refunds')->where('tenant_id', $this->company->id)->count())->toBe(count($refunds))
        ->and(DB::table('saas_revenue_archive')->where('company_name', $this->company->name)->exists())->toBeFalse()
        ->and(DB::table('manual_subscription_payments')->where('tenant_id', $this->company->id)->exists())->toBeFalse();
    $this->get(KEPT_ADMIN.'/')->assertOk();
})->with([
    'nothing paid yet' => [[], [], [0, 0]],
    'one payment' => [[['upi', 1000]], [], [1000, 0]],
    'three payments' => [[['upi', 1000], ['cash', 500], ['razorpay', 2000]], [], [3500, 0]],
    'part refunded' => [[['bank_transfer', 1000]], [[0, 400, 'approved']], [1000, 400]],
    'refund refused' => [[['bank_transfer', 1000]], [[0, 400, 'rejected']], [1000, 0]],
    'refund waiting' => [[['bank_transfer', 1000]], [[0, 400, 'pending']], [1000, 0]],
    'refunds of two invoices' => [[['upi', 1000], ['razorpay', 700]], [[0, 100, 'approved'], [0, 200, 'approved'], [1, 700, 'approved']], [1700, 1000]],
    'a cancelled invoice' => [[['upi', 1000], ['cash', 900, 'cancelled']], [], [1000, 0]],
]);

test('every finance list still opens and names the deleted company', function () {
    $paid = keptInvoice($this, 'upi', 1000);
    $refunded = keptInvoice($this, 'razorpay', 700);
    keptRefund($this, $refunded, 100, 'approved');
    keptRefund($this, $paid, 50, 'pending');
    keptDelete($this);

    foreach (['/invoices?q='.$paid, '/payments?method=upi&per_page=100'] as $path) {
        $this->get(KEPT_ADMIN.$path)->assertOk()->assertSee($paid)->assertSee('Company deleted');
    }
    $this->get(KEPT_ADMIN.'/refunds')->assertOk()->assertSee($this->company->name);
    $this->get(KEPT_ADMIN.'/reports?per_page=100')->assertOk()->assertSee($paid)->assertSee('Company deleted');
    expect($this->get(KEPT_ADMIN.'/invoices/export?q='.$paid)->assertOk()->streamedContent())->toContain($this->company->name);
    expect($this->get(KEPT_ADMIN.'/invoices?q='.urlencode($this->company->name))->assertOk()->viewData('totals')->invoices)->toEqual(2);
    expect($this->get(KEPT_ADMIN.'/audit')->status())->toBeLessThan(500);
});

test('other companies are never marked as deleted', function () {
    $number = keptInvoice($this, 'upi');
    $this->get(KEPT_ADMIN.'/invoices?q='.$number)->assertOk()->assertSee($number)->assertDontSee('Company deleted');
    $this->get(KEPT_ADMIN.'/reports?per_page=100')->assertOk()->assertSee($number);
    expect(KeptInvoices::among(DB::table('saas_invoices')->where('number', $number)->pluck('id')))->toBe([])
        ->and(KeptInvoices::among(collect()))->toBe([])->and(KeptInvoices::among(collect([null])))->toBe([]);
});

test('a refund can still be recorded and closed for a deleted company', function (string $decision, string $state) {
    $number = keptInvoice($this, 'bank_transfer', 1000);
    keptDelete($this);
    $url = KEPT_ADMIN.'/invoices/'.$number;
    $emails = DB::table('saas_email_outbox')->count();

    $this->signIntoPanel($this->second);
    $this->post($url.'/refunds', ['refund_reference' => 'BANK-REFUND-1', 'amount' => '250', 'request_key' => (string) Str::uuid(), 'admin_password' => 'acceptance-test-passphrase'])->assertRedirect($url);
    $refund = DB::table('saas_refunds')->where('tenant_id', $this->company->id)->sole();
    expect($refund->state)->toBe('pending')->and((int) $refund->amount_minor)->toBe(25000);

    $this->signIntoPanel($this->admin);
    $this->post($url.'/refunds/'.$refund->public_id.'/review', ['decision' => $decision, 'admin_password' => 'acceptance-test-passphrase'])->assertRedirect($url);
    expect(DB::table('saas_refunds')->where('id', $refund->id)->value('state'))->toBe($state)
        ->and(DB::table('platform_audit_events')->where('subject', $refund->public_id)->whereNull('tenant_id')->count())->toBe(2)
        ->and(DB::table('saas_email_outbox')->count())->toBe($emails)
        ->and(keptTotals($this))->toEqual([1000, $state === 'approved' ? 250 : 0]);
})->with(['approved' => ['approve', 'approved'], 'refused' => ['reject', 'rejected']]);

test('a refund that was waiting when the company was deleted can be closed', function () {
    $number = keptInvoice($this, 'upi', 1000);
    $refund = keptRefund($this, $number, 300, 'pending');
    keptDelete($this);
    $this->post(KEPT_ADMIN.'/invoices/'.$number.'/refunds/'.$refund.'/review', ['decision' => 'approve', 'admin_password' => 'acceptance-test-passphrase'])->assertRedirect();
    expect(DB::table('saas_refunds')->where('public_id', $refund)->value('state'))->toBe('approved')->and(keptTotals($this))->toEqual([1000, 300]);
});

test('an online refund of a deleted company is still checked with Razorpay', function () {
    config(['billing.razorpay_test_checkout' => true]);
    DB::table('platform_settings')->updateOrInsert(['section' => 'gateway'], ['revision' => 1, 'sealed_value' => Crypt::encryptString(json_encode([
        'gateway_mode' => 'test', 'key_id' => 'rzp_test_kept', 'gateway_secret' => 'payment-fixture-only', 'gateway_account_id' => 'acc_kept', 'webhook_secret' => 'webhook-fixture-only',
    ], JSON_THROW_ON_ERROR)), 'updated_at' => now()]);
    $number = keptInvoice($this, 'razorpay', 1000);
    $payment = (string) DB::table('saas_invoices')->where('number', $number)->value('provider_payment_id');
    keptDelete($this);
    Http::fake(['api.razorpay.com/v1/refunds/rfnd_kept1' => Http::response(['id' => 'rfnd_kept1', 'entity' => 'refund', 'amount' => 40000, 'currency' => 'INR', 'payment_id' => $payment, 'status' => 'processed'])]);
    $this->post(KEPT_ADMIN.'/invoices/'.$number.'/refunds', ['refund_reference' => 'rfnd_kept1', 'request_key' => (string) Str::uuid(), 'admin_password' => 'acceptance-test-passphrase'])->assertRedirect();
    expect((int) DB::table('saas_refunds')->where('tenant_id', $this->company->id)->value('amount_minor'))->toBe(40000);
});

test('an invoice of a deleted company can be cancelled', function () {
    $number = keptInvoice($this, 'cash', 1000);
    $other = keptInvoice($this, 'cash', 400);
    keptDelete($this);
    $this->post(KEPT_ADMIN.'/invoices/'.$number.'/cancel', ['request_key' => (string) Str::uuid(), 'cancel_reason' => 'Entered twice', 'admin_password' => 'acceptance-test-passphrase'])->assertRedirect();
    expect(DB::table('saas_invoices')->where('number', $number)->value('cancelled_at'))->not->toBeNull()
        ->and(DB::table('platform_audit_events')->where('action', 'billing.invoice.cancelled')->whereNull('tenant_id')->where('subject', substr($number, -26))->count())->toBe(1)
        ->and(keptTotals($this))->toEqual([400, 0]);
    $this->get(KEPT_ADMIN.'/invoices/'.$other)->assertOk()->assertSee('Company deleted');
});

test('two deleted companies with the same name keep their own invoices', function () {
    $first = $this->company;
    $a = keptInvoice($this, 'upi', 1000);
    keptDelete($this);

    $fixture = $this->entitlementFixture();
    DB::table('tenants')->where('id', $fixture['tenant']->id)->update(['name' => $first->name, 'contact_email' => 'second@kept.example']);
    $this->company = $fixture['tenant']->fresh();
    $this->subscription = DB::table('tenant_subscriptions')->where('tenant_id', $this->company->id)->sole();
    $b = keptInvoice($this, 'upi', 500);
    $this->signIntoPanel($this->admin);
    keptDelete($this);

    $this->get(KEPT_ADMIN.'/invoices/'.$a)->assertOk()->assertSee('accounts@kept.example')->assertDontSee('second@kept.example');
    $this->get(KEPT_ADMIN.'/invoices/'.$b)->assertOk()->assertSee('second@kept.example')->assertDontSee('accounts@kept.example');
    expect(keptTotals($this))->toEqual([1500, 0]);
});

test('a database without the update keeps the totals as before', function () {
    $number = keptInvoice($this, 'upi', 1000);
    keptRefund($this, $number, 200, 'approved');
    $this->partialMock(KeptInvoices::class)->shouldReceive('available')->andReturnFalse();
    keptDelete($this);
    expect(DB::table('saas_invoices')->where('tenant_id', $this->company->id)->exists())->toBeFalse()
        ->and(DB::table('saas_revenue_archive')->where('company_name', $this->company->name)->count())->toBe(2)
        ->and(keptTotals($this))->toEqual([1000, 200]);
    $this->get(KEPT_ADMIN.'/reports?per_page=100')->assertOk()->assertSee('Company deleted');
});

test('the delete window says that invoices stay, and only a super admin can delete', function () {
    $number = keptInvoice($this, 'upi');
    $this->get(KEPT_ADMIN.'/companies/'.$this->company->public_id)->assertOk()->assertSee('Its invoices and refunds stay in your billing records.');
    foreach (['finance', 'support', 'sales'] as $role) {
        $this->signIntoPanel(PlatformUser::factory()->create(['role' => $role, 'password' => 'acceptance-test-passphrase']));
        $this->deleteJson(KEPT_ADMIN.'/companies/'.$this->company->public_id, ['request_key' => (string) Str::uuid(), 'revision' => $this->company->revision, 'admin_password' => 'acceptance-test-passphrase'])->assertForbidden();
    }
    expect(DB::table('saas_invoices')->where('number', $number)->value('deleted_company'))->toBeNull()
        ->and((new KeptInvoices)->available())->toBe(Schema::hasColumn('saas_invoices', 'deleted_company'))->toBeTrue();
});
