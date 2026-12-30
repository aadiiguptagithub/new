<?php

// Cancelling (voiding) a SaaS invoice from the SaaS Admin.
//  1. The SaaS owner can cancel any settled invoice, whatever its number looks like (manual ABQ-MN-…, checkout
//     ABQ-RZ-…, mandate ABQ-RC-…): the invoice is marked cancelled with the reason, once, and the audit trail gets
//     one entry. It never ends in a server error.
//  2. The reason must be 5 to 300 characters.
//  3. An invoice that is already cancelled, or has a pending or approved refund, is refused with the reason on the form.
//  4. Only the SaaS owner cancels: finance, support and operations are refused.
// Every rule is checked with several cases.

use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const INVOICE_ADMIN = 'http://admin.atelier.test/invoices/';

/** A settled invoice of the given kind for the company of an entitlement fixture; returns [the SaaS owner, the invoice row]. */
function settledInvoice(array $company, string $kind = 'manual'): array
{
    ['actor' => $owner, 'tenant' => $tenant, 'plan' => $plan] = $company;
    $reference = (string) Str::ulid();
    $sourceId = random_int(900_000_000, 999_999_999);
    [$number, $source, $channel] = match ($kind) {
        'manual' => ['ABQ-MN-'.$reference, 'manual', 'cash'],
        'bank transfer' => ['ABQ-MN-'.$reference, 'manual', 'bank_transfer'],
        'checkout' => ['ABQ-RZ-'.$reference, 'checkout', 'razorpay'],
        'mandate' => ['ABQ-RC-'.$sourceId, 'mandate', 'razorpay'],
    };
    DB::table('saas_invoices')->insert(['number' => $number, 'tenant_id' => $tenant->id, 'plan_version_id' => $plan->latest_version_id,
        'company_name' => $tenant->name, 'plan_name' => 'Studio Pro', 'source' => $source, 'source_id' => $sourceId, 'channel' => $channel,
        'cycle' => 'monthly', 'amount_minor' => 499900, 'currency' => 'INR', 'issued_at' => now()->subDay(),
        'provider_account' => $channel === 'razorpay' ? hash('sha256', 'test-merchant') : null, 'provider_payment_id' => $channel === 'razorpay' ? 'pay_'.Str::random(14) : null]);

    return [$owner, DB::table('saas_invoices')->where('number', $number)->first()];
}

function invoiceRefund(object $invoice, string $state, int $recordedBy): void
{
    DB::table('saas_refunds')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $invoice->tenant_id, 'invoice_id' => $invoice->id,
        'reference' => encrypt('refund-'.$state), 'reference_hash' => hash('sha256', 'refund-'.$state.$invoice->id), 'amount_minor' => 1000, 'state' => $state,
        'recorded_by' => $recordedBy, 'request_key_hash' => hash('sha256', (string) Str::uuid()), 'created_at' => now(), 'updated_at' => now(),
        'reviewed_by' => $state === 'pending' ? null : PlatformUser::factory()->create(['role' => 'finance'])->id, 'reviewed_at' => $state === 'pending' ? null : now()]);
}

it('cancels a settled invoice whatever its number looks like', function (string $kind): void {
    [$owner, $invoice] = settledInvoice($this->entitlementFixture(), $kind);
    $this->signIntoPanel($owner);
    $url = INVOICE_ADMIN.$invoice->number;
    $form = ['request_key' => (string) Str::uuid(), 'cancel_reason' => 'Duplicate entry recorded in error'];

    $this->from($url)->followingRedirects()->post($url.'/cancel', $form)
        ->assertOk()->assertSee('Invoice cancelled and excluded from active revenue totals.')->assertSee('Duplicate entry recorded in error');
    // The same form sent again (double click) changes nothing more.
    $this->from($url)->post($url.'/cancel', $form)->assertRedirect();

    $after = DB::table('saas_invoices')->where('id', $invoice->id)->first();
    $audit = DB::table('platform_audit_events')->where('action', 'billing.invoice.cancelled')->where('tenant_id', $invoice->tenant_id)->get();
    expect($after->cancelled_at)->not->toBeNull()
        ->and($after->cancel_reason)->toBe('Duplicate entry recorded in error')
        ->and((int) $after->cancelled_by)->toBe((int) $owner->id)
        ->and($audit)->toHaveCount(1)
        ->and(strlen($audit[0]->subject))->toBeLessThanOrEqual(26)
        ->and(str_ends_with($invoice->number, $audit[0]->subject))->toBeTrue()
        ->and(json_decode($audit[0]->changes, true))->toMatchArray(['invoice' => $invoice->number, 'reason' => 'Duplicate entry recorded in error', 'amount_minor' => 499900]);
    // A cancelled invoice no longer offers the cancel form.
    $this->get($url)->assertOk()->assertDontSee('cancel-invoice-form');
})->with(['manual' => ['manual'], 'bank transfer' => ['bank transfer'], 'checkout' => ['checkout'], 'mandate' => ['mandate']]);

it('asks for a reason of 5 to 300 characters', function (string $reason, bool $accepted): void {
    [$owner, $invoice] = settledInvoice($this->entitlementFixture());
    $this->signIntoPanel($owner);
    $url = INVOICE_ADMIN.$invoice->number;

    $page = $this->from($url)->followingRedirects()->post($url.'/cancel', ['request_key' => (string) Str::uuid(), 'cancel_reason' => $reason])->assertOk();

    $accepted ? $page->assertSee('Invoice cancelled and excluded from active revenue totals.') : $page->assertDontSee('Invoice cancelled and excluded from active revenue totals.');
    expect(DB::table('saas_invoices')->where('id', $invoice->id)->value('cancelled_at') !== null)->toBe($accepted)
        ->and(DB::table('platform_audit_events')->where('action', 'billing.invoice.cancelled')->where('tenant_id', $invoice->tenant_id)->count())->toBe($accepted ? 1 : 0);
})->with([
    'empty' => ['', false],
    '4 characters' => ['oops', false],
    '5 characters' => ['wrong', true],
    'Hindi and markup' => ['गलत एंट्री <b>void</b>', true],
    '300 characters' => [str_repeat('a', 300), true],
    '301 characters' => [str_repeat('a', 301), false],
]);

it('refuses an invoice that can no longer be cancelled, on the form', function (string $state, string $reason): void {
    [$owner, $invoice] = settledInvoice($this->entitlementFixture());
    $this->signIntoPanel($owner);
    $url = INVOICE_ADMIN.$invoice->number;
    if ($state === 'already cancelled') {
        DB::table('saas_invoices')->where('id', $invoice->id)->update(['cancelled_at' => now()->subHour(), 'cancelled_by' => $owner->id, 'cancel_reason' => 'First cancellation']);
    } else {
        invoiceRefund($invoice, $state, (int) $owner->id);
    }

    $this->from($url)->followingRedirects()->post($url.'/cancel', ['request_key' => (string) Str::uuid(), 'cancel_reason' => 'Second attempt to void'])
        ->assertOk()->assertSee($reason)->assertDontSee('Invoice cancelled and excluded from active revenue totals.');

    expect(DB::table('saas_invoices')->where('id', $invoice->id)->value('cancel_reason'))->toBe($state === 'already cancelled' ? 'First cancellation' : null)
        ->and(DB::table('platform_audit_events')->where('action', 'billing.invoice.cancelled')->where('tenant_id', $invoice->tenant_id)->count())->toBe(0);
})->with([
    'already cancelled' => ['already cancelled', 'This invoice has already been cancelled.'],
    'a pending refund' => ['pending', 'Invoices with pending or approved refunds cannot be voided.'],
    'an approved refund' => ['approved', 'Invoices with pending or approved refunds cannot be voided.'],
]);

it('still cancels an invoice whose only refund was rejected', function (): void {
    [$owner, $invoice] = settledInvoice($this->entitlementFixture());
    $this->signIntoPanel($owner);
    invoiceRefund($invoice, 'rejected', (int) $owner->id);
    $url = INVOICE_ADMIN.$invoice->number;

    $this->from($url)->followingRedirects()->post($url.'/cancel', ['request_key' => (string) Str::uuid(), 'cancel_reason' => 'Refund was rejected, void it'])
        ->assertOk()->assertSee('Invoice cancelled and excluded from active revenue totals.');
});

it('lets only the SaaS owner cancel', function (string $role): void {
    [, $invoice] = settledInvoice($this->entitlementFixture());
    $this->signIntoPanel(PlatformUser::factory()->create(['role' => $role, 'password' => 'acceptance-test-passphrase']));
    $url = INVOICE_ADMIN.$invoice->number;

    $this->from($url)->post($url.'/cancel', ['request_key' => (string) Str::uuid(), 'cancel_reason' => 'Not mine to cancel'])->assertForbidden();

    expect(DB::table('saas_invoices')->where('id', $invoice->id)->value('cancelled_at'))->toBeNull();
})->with(['finance', 'support', 'operations']);

it('answers an unknown invoice number with not found', function (): void {
    [$owner] = settledInvoice($this->entitlementFixture());
    $this->signIntoPanel($owner);

    $this->post(INVOICE_ADMIN.'ABQ-MN-'.Str::ulid().'/cancel', ['request_key' => (string) Str::uuid(), 'cancel_reason' => 'No such invoice'])->assertNotFound();
});
