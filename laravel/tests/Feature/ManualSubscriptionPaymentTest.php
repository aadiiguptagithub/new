<?php

use App\Domain\Billing\ManualSubscriptionPayments;
use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Support\ReadableId;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('finance records cash without proof and another reviewer applies it only once', function () {
    ['actor' => $maker, 'tenant' => $tenant] = $this->entitlementFixture();
    $reviewer = PlatformUser::factory()->create(['role' => 'finance', 'password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($maker);
    config(['company_documents.scanner' => null]);
    $url = 'http://admin.atelier.test/payments/manual';
    $payload = ['company' => $tenant->public_id, 'method' => 'cash', 'request_key' => (string) Str::uuid()];
    $this->withCredentials()->postJson($url, $payload + ['transaction_id' => 'CASH-101'])->assertUnprocessable();
    $this->post($url, $payload)->assertRedirect($url);
    $payment = DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)->firstOrFail();
    expect($payment->state)->toBe('pending')->and($payment->proof_path)->toBeNull()->and($payment->transaction_reference)->toBeNull();
    $this->assertDatabaseMissing('subscription_period_grants', ['tenant_id' => $tenant->id]);
    $this->postJson($url, array_replace($payload, ['request_key' => (string) Str::uuid()]))->assertConflict();
    $this->postJson($url.'/'.$payment->public_id.'/review', ['decision' => 'approve'])->assertConflict();

    $this->signIntoPanel($reviewer);
    $this->get($url)->assertOk()->assertSee('Razorpay payments')->assertSee('Cash');
    $this->post($url.'/'.$payment->public_id.'/review', ['decision' => 'approve'])->assertRedirect($url);
    $this->post($url.'/'.$payment->public_id.'/review', ['decision' => 'approve'])->assertRedirect($url);
    $this->assertDatabaseHas('manual_subscription_payments', ['id' => $payment->id, 'state' => 'approved', 'reviewed_by' => $reviewer->id]);
    expect(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1);
    expect(DB::table('platform_audit_events')->where('subject', $payment->public_id)->where('action', 'billing.manual.approved')->count())->toBe(1);
});

test('bank and UPI require a transaction ID and a clean private screenshot', function (string $method) {
    expect(app(CompanyDocumentScanner::class)->configured())->toBeTrue('Fresh official ClamAV definitions are required for this integration case.');
    Storage::fake('local');
    ['actor' => $actor, 'tenant' => $tenant] = $this->entitlementFixture();
    $this->signIntoPanel($actor);
    $url = 'http://admin.atelier.test/payments/manual';
    $payload = ['company' => $tenant->public_id, 'method' => $method, 'request_key' => (string) Str::uuid()];
    $this->withCredentials()->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors(['transaction_id', 'proof']);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=', true);
    $this->post($url, $payload + ['transaction_id' => 'BANK-UTR-100', 'proof' => UploadedFile::fake()->createWithContent('proof.png', $png)])->assertRedirect($url);
    $payment = DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)->firstOrFail();
    expect($payment->transaction_reference)->not->toBe('BANK-UTR-100');
    expect(Crypt::decryptString($payment->transaction_reference))->toBe('BANK-UTR-100');
    $download = $url.'/'.$payment->public_id.'/proof';
    $this->get($download)->assertOk()->assertDownload('payment-proof-'.ReadableId::payment($payment->public_id).'.png');
    Storage::disk('local')->put($payment->proof_path, 'changed');
    $this->get($download)->assertNotFound();
    $actor->forceFill(['role' => 'operations'])->save();
    $this->get($url)->assertForbidden();
    $this->get($download)->assertForbidden();
})->with(['bank transfer' => 'bank_transfer', 'UPI' => 'upi']);

test('a payment waiting for review survives a lapsed trial, and a rejected one frees its transaction ID', function () {
    ['actor' => $maker, 'tenant' => $tenant] = $this->entitlementFixture();
    $reviewer = PlatformUser::factory()->create(['role' => 'finance', 'password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($maker);
    $url = 'http://admin.atelier.test/payments/manual';
    $this->post($url, ['company' => $tenant->public_id, 'method' => 'cash', 'request_key' => (string) Str::uuid()])->assertRedirect($url);
    $payment = DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)->firstOrFail();

    // The trial runs out while finance has the payment in review: the nightly refresh moves
    // the subscription to "expired" and bumps its revision.
    DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update([
        'starts_at' => now()->subDays(20), 'ends_at' => now()->subDays(6), 'grace_ends_at' => now()->subDays(3),
    ]);
    expect(app(ManageSubscriptions::class)->refreshTenant($tenant->id))->toBeTrue();
    $this->assertDatabaseHas('tenant_subscriptions', ['tenant_id' => $tenant->id, 'status' => 'expired', 'revision' => 2]);
    // No second entry may be queued for the same money meanwhile.
    $this->withCredentials()->postJson($url, ['company' => $tenant->public_id, 'method' => 'cash', 'request_key' => (string) Str::uuid()])->assertConflict();

    $this->signIntoPanel($reviewer);
    $this->post($url.'/'.$payment->public_id.'/review', ['decision' => 'approve'])->assertRedirect($url);
    $this->assertDatabaseHas('manual_subscription_payments', ['id' => $payment->id, 'state' => 'approved']);
    $this->assertDatabaseHas('tenant_subscriptions', ['tenant_id' => $tenant->id, 'status' => 'active']);
    expect(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1);

    // A rejected bank entry must not block recording the same transfer again.
    $payments = app(ManualSubscriptionPayments::class);
    $first = (string) Str::ulid();
    $payments->record($maker, $first, $tenant->public_id, 'bank_transfer', (string) Str::uuid(), 'UTR-778899', 'manual-payment-proof/'.$first, str_repeat('a', 64));
    $this->post($url.'/'.$first.'/review', ['decision' => 'reject'])->assertRedirect($url);
    $second = (string) Str::ulid();
    $payments->record($maker, $second, $tenant->public_id, 'bank_transfer', (string) Str::uuid(), 'UTR-778899', 'manual-payment-proof/'.$second, str_repeat('b', 64));
    $this->assertDatabaseHas('manual_subscription_payments', ['public_id' => $second, 'state' => 'pending', 'transaction_digest' => hash('sha256', 'UTR-778899')]);
    expect(fn () => $payments->record($maker, (string) Str::ulid(), $tenant->public_id, 'bank_transfer', (string) Str::uuid(), 'UTR-778899', 'manual-payment-proof/x', str_repeat('c', 64)))
        ->toThrow(PlanConflict::class);
});

test('a free workspace upgraded by staff starts its paid period when the payment is approved', function () {
    $fixture = $this->entitlementFixture(false);
    ['actor' => $maker, 'tenant' => $tenant, 'plan' => $paid] = $fixture;
    $reviewer = PlatformUser::factory()->create(['role' => 'finance', 'password' => 'acceptance-test-passphrase']);
    $free = Plan::factory()->create(['name' => 'Free workspace', 'created_by' => $maker->id]);
    $version = new PlanVersion;
    $version->forceFill([
        'plan_id' => $free->id, 'version' => 2, 'name' => 'Free workspace', 'currency' => 'INR',
        'monthly_amount_minor' => 0, 'annual_amount_minor' => 0, 'created_by' => $maker->id,
        'seat_limit' => 3, 'project_limit' => 3, 'storage_limit_bytes' => 100,
    ])->save();
    $free->forceFill(['status' => 'published', 'latest_version_id' => $version->id, 'published_version_id' => $version->id])->save();
    $subscriptions = app(ManageSubscriptions::class);
    $subscriptions->activateFree($maker, ['request_key' => (string) Str::uuid(), 'tenant' => $tenant->public_id, 'plan' => $free->public_id, 'cycle' => 'annual']);
    $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->value('public_id');
    $this->assertDatabaseHas('tenant_subscriptions', ['tenant_id' => $tenant->id, 'status' => 'active']);

    // Staff move the company to the paid plan; the free year is still running.
    $subscriptions->change($maker, $subscription, ['action' => 'change_plan', 'revision' => 1, 'plan' => $paid->public_id, 'cycle' => 'monthly', 'request_key' => (string) Str::uuid()]);

    $this->signIntoPanel($maker);
    $url = 'http://admin.atelier.test/payments/manual';
    $this->post($url, ['company' => $tenant->public_id, 'method' => 'cash', 'request_key' => (string) Str::uuid()])->assertRedirect($url);
    $payment = DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)->firstOrFail();
    $this->signIntoPanel($reviewer);
    $this->post($url.'/'.$payment->public_id.'/review', ['decision' => 'approve'])->assertRedirect($url);

    $this->assertDatabaseHas('manual_subscription_payments', ['id' => $payment->id, 'state' => 'approved']);
    $row = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->firstOrFail();
    expect($row->status)->toBe('active')
        ->and((int) $row->plan_version_id)->toBe((int) $paid->published_version_id)
        ->and(abs(now()->diffInMinutes($row->starts_at)))->toBeLessThan(2)
        ->and(abs(now()->addMonth()->diffInHours($row->ends_at)))->toBeLessThan(26)
        ->and(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1);
});
