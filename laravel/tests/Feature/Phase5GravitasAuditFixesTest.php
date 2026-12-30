<?php

use App\Domain\Billing\BillingOrder;
use App\Domain\Billing\PrepareBillingOrder;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Permission;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Tenancy\TenantContext;
use App\Infrastructure\Billing\RazorpayAccount;
use App\Infrastructure\Billing\RazorpayGateway;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('H-04 and H-05 block non-owner team managers from granting team.manage or suspending equal team-manager peers', function () {
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];

    $hrA = User::factory()->create(['password' => Hash::make('acceptance-test-passphrase')]);
    $hrB = User::factory()->create(['password' => Hash::make('acceptance-test-passphrase')]);

    $hrRoleId = DB::table('workspace_roles')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'slug' => 'hr-lead-a',
        'name' => 'HR Lead A',
        'permissions' => json_encode([Permission::ReadWorkspace->value, Permission::ManageTeam->value], JSON_THROW_ON_ERROR),
        'is_system' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $siblingHrRolePublic = (string) Str::ulid();
    DB::table('workspace_roles')->insert([
        'public_id' => $siblingHrRolePublic,
        'tenant_id' => $tenant->id,
        'slug' => 'hr-lead-b',
        'name' => 'HR Lead B',
        'permissions' => json_encode([Permission::ReadWorkspace->value, Permission::ManageTeam->value], JSON_THROW_ON_ERROR),
        'is_system' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'user_id' => $hrA->id,
        'role' => 'viewer',
        'custom_role_id' => $hrRoleId,
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $hrBMemberPublic = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $hrBMemberPublic,
        'tenant_id' => $tenant->id,
        'user_id' => $hrB->id,
        'role' => 'viewer',
        'custom_role_id' => $hrRoleId,
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withCredentials();
    $this->signIntoPanel($hrA);

    // Cannot create a role granting team.manage
    $this->post('http://app.atelier.test/team/roles', [
        'name' => 'Rogue Team Admin',
        'permissions' => [Permission::ReadWorkspace->value, Permission::ManageTeam->value],
    ])->assertForbidden();

    // Cannot suspend equal peer holding team.manage
    $this->patch("http://app.atelier.test/team/members/{$hrBMemberPublic}", [
        'role_choice' => 'viewer',
        'status' => 'suspended',
    ])->assertForbidden();

    // Cannot edit or delete sibling custom role holding team.manage
    $this->patch("http://app.atelier.test/team/roles/{$siblingHrRolePublic}", [
        'name' => 'Gutted HR',
        'permissions' => [Permission::ReadWorkspace->value],
    ])->assertForbidden();
    $this->delete("http://app.atelier.test/team/roles/{$siblingHrRolePublic}")->assertForbidden();
});

test('H-07 public location lookup endpoints never invoke billable Google Maps API for unauthenticated callers', function () {
    config(['services.google_maps.key' => 'test-billable-google-key']);
    Http::fake([
        'https://maps.googleapis.com/*' => Http::response(['results' => []], 500),
    ]);
    $this->getJson('http://forms.atelier.test/location/search?q=Delhi')->assertOk();
    $this->getJson('http://forms.atelier.test/location/reverse?lat=28.6139&lng=77.2090')->assertOk();
    Http::assertNotSent(static fn ($req) => str_contains($req->url(), 'maps.googleapis.com'));
});

test('H-13 operations staff can edit company profile without owner_mfa_required 403 trap, and H-18 payments CSV keeps refunded payments', function () {
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];

    $ops = PlatformUser::factory()->create(['role' => 'operations', 'password' => Hash::make('acceptance-test-passphrase')]);
    $finance = PlatformUser::factory()->create(['role' => 'finance', 'password' => Hash::make('acceptance-test-passphrase')]);

    $this->withCredentials();
    $this->signIntoPanel($ops);

    // Company show page for operations must NOT render owner_mfa_required hidden input
    $this->get("http://admin.atelier.test/companies/{$tenant->public_id}")
        ->assertOk()
        ->assertDontSee('name="owner_mfa_required"', escape: false);

    // Operations staff editing company profile without owner_mfa_required succeeds (302, not 403)
    $this->patch("http://admin.atelier.test/companies/{$tenant->public_id}", [
        'request_key' => (string) Str::uuid(),
        'revision' => (int) $tenant->fresh()->revision,
        'name' => 'Updated By Ops Studio',
        'contact_name' => 'Studio Contact',
        'contact_email' => 'ops-edit@example.test',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect();

    expect(DB::table('tenants')->where('id', $tenant->id)->value('name'))->toBe('Updated By Ops Studio');

    // H-18: /payments CSV export includes refunded settled payment and excludes cancelled invoice
    $paidInvId = DB::table('saas_invoices')->insertGetId([
        'number' => 'INV-REF-'.Str::upper(Str::random(6)),
        'tenant_id' => $tenant->id,
        'plan_version_id' => $fixture['plan']->published_version_id,
        'company_name' => 'Updated By Ops Studio',
        'plan_name' => 'Studio Pro',
        'cycle' => 'monthly',
        'source' => 'manual',
        'source_id' => random_int(100000, 999999),
        'channel' => 'upi',
        'currency' => 'INR',
        'amount_minor' => 99900,
        'issued_at' => now(),
    ]);
    DB::table('saas_refunds')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'invoice_id' => $paidInvId,
        'request_key_hash' => hash('sha256', 'rk-ref-1'),
        'reference' => Crypt::encryptString('REF-PARTIAL-1'),
        'reference_hash' => hash('sha256', 'REF-PARTIAL-1'),
        'amount_minor' => 20000,
        'state' => 'approved',
        'recorded_by' => $finance->id,
        'reviewed_by' => $ops->id,
        'reviewed_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $cancelledNumber = 'INV-VOID-'.Str::upper(Str::random(6));
    DB::table('saas_invoices')->insert([
        'number' => $cancelledNumber,
        'tenant_id' => $tenant->id,
        'plan_version_id' => $fixture['plan']->published_version_id,
        'company_name' => 'Updated By Ops Studio',
        'plan_name' => 'Studio Pro',
        'cycle' => 'monthly',
        'source' => 'manual',
        'source_id' => random_int(100000, 999999),
        'channel' => 'upi',
        'currency' => 'INR',
        'amount_minor' => 99900,
        'cancelled_at' => now(),
        'cancel_reason' => 'Duplicate entry',
        'issued_at' => now(),
    ]);

    $this->signIntoPanel($finance);
    $csvResponse = $this->get(route('platform.saas-invoices.export', ['payments_ledger' => 1, 'company' => $tenant->public_id]))
        ->assertOk();
    $csv = $csvResponse->streamedContent();
    expect($csv)->toContain('20000')
        ->and($csv)->not->toContain($cancelledNumber);
});

test('H-15 CompanyDocumentScanner::available respects COMPANY_SCAN_REQUIRED toggle for Hostinger shared hosting', function () {
    config([
        'company_documents.scanner' => null,
        'company_documents.definitions' => null,
        'company_documents.required' => true,
    ]);
    expect(app(CompanyDocumentScanner::class)->available())->toBeFalse();

    config(['company_documents.required' => false]);
    expect(app(CompanyDocumentScanner::class)->available())->toBeTrue();
});

test('H-09 PrepareBillingOrder::reconcile never resurrects a cancelled order back to ready', function () {
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];
    $account = new RazorpayAccount('rzp_test_key123', 'rzp_secret', 'acc_123', 'wh_sec', [], 'test');

    app(TenantContext::class)->set($tenant->id);
    try {
        $order = new BillingOrder;
        $order->forceFill([
            'tenant_id' => $tenant->id,
            'public_id' => (string) Str::ulid(),
            'plan_version_id' => $fixture['plan']->published_version_id,
            'cycle' => 'monthly',
            'request_key_hash' => hash('sha256', 'cancelled-race-key'),
            'amount_minor' => 99900,
            'currency' => 'INR',
            'provider_account' => $account->fingerprint(),
            'provider_mode' => 'test',
            'provider_order_id' => null,
            'status' => 'cancelled',
        ])->save();

        $gatewayMock = Mockery::mock(RazorpayGateway::class);
        $gatewayMock->shouldReceive('reconcile')->once()->andReturn('order_LateCreate999');
        app()->instance(RazorpayGateway::class, $gatewayMock);

        $refreshed = app(PrepareBillingOrder::class)->reconcile($account, $order);
        expect($refreshed->status)->toBe('cancelled')
            ->and($refreshed->provider_order_id)->toBe('order_LateCreate999');
    } finally {
        app(TenantContext::class)->clear();
    }
});

test('H-10 AiConnectController::apply validates lead contact fields, clamps extreme rates, and handles nested category arrays safely', function () {
    $fixture = $this->entitlementFixture(true);
    $owner = $fixture['user'];
    $tenant = $fixture['tenant'];
    config(['services.ai.enabled' => true]);

    $this->withCredentials();
    $this->signIntoPanel($owner);

    // Missing phone + email on create_lead must 422 (never silently create broken lead)
    $this->postJson('http://app.atelier.test/api/v1/ai/apply', [
        'action' => 'create_lead',
        'items' => [['name' => 'No Contact Lead']],
    ])->assertUnprocessable();

    // Extreme material_rate + nested subcategory array must never 500
    $this->postJson('http://app.atelier.test/api/v1/ai/apply', [
        'action' => 'create_catalogue_items',
        'items' => [[
            'name' => 'Italian Marble Flooring',
            'category' => 'Flooring',
            'unit' => 'sqft',
            'material_rate' => 999999999999999,
            'labour_rate' => -50,
        ]],
    ])->assertOk();

    $this->postJson('http://app.atelier.test/api/v1/ai/apply', [
        'action' => 'create_categories',
        'items' => [[
            'name' => 'Lighting',
            'subcategories' => ['Cove Lights', ['nested' => 'bad']],
        ]],
    ])->assertOk();

    // Expired subscription blocked with 403
    DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update([
        'status' => 'active',
        'starts_at' => now()->subDays(40),
        'ends_at' => now()->subDays(10),
        'grace_ends_at' => now()->subDays(5),
    ]);
    $this->postJson('http://app.atelier.test/api/v1/ai/apply', [
        'action' => 'create_categories',
        'items' => [['name' => 'Blocked Category']],
    ])->assertForbidden();
});

test('M-ViewerShareUrl hides decrypted quotation bearer link from read-only viewer and M-UpdateTemplate revokes stale PDF deliveries', function () {
    $fixture = $this->entitlementFixture(true);
    $owner = $fixture['user'];
    $tenant = $fixture['tenant'];
    $viewer = User::factory()->create(['password' => Hash::make('acceptance-test-passphrase')]);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'user_id' => $viewer->id,
        'role' => 'viewer',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withCredentials();
    $this->signIntoPanel($owner);

    $leadPublic = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Template Quote Lead',
        'email' => 'tpl-lead@example.test',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');
    BoqWorkspaceFixture::boqOn($leadPublic);
    $this->post("http://app.atelier.test/leads/{$leadPublic}/boq", [
        'name' => 'Scope Template Test',
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect();

    $leadId = (int) DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $leadPublic)->value('id');
    $scope = DB::table('boq_templates')->where('tenant_id', $tenant->id)->where('lead_id', $leadId)->firstOrFail();
    $verId = DB::table('boq_workspace_versions')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'template_id' => $scope->id,
        'scope_revision' => $scope->revision,
        'snapshot' => json_encode(['ready' => true, 'name' => 'Scope Template Test', 'lead' => ['name' => 'Template Quote Lead', 'email' => 'tpl-lead@example.test', 'phone' => null], 'lines' => [], 'charge_label' => null, 'totals' => ['subtotal_minor' => 1000, 'discount_minor' => 0, 'taxable_minor' => 1000, 'tax_minor' => 0, 'total_minor' => 1000, 'additional_charge_minor' => 0, 'charge_tax_minor' => 0, 'grand_total_minor' => 1000]], JSON_THROW_ON_ERROR),
        'snapshot_hash' => hash('sha256', 'vtpl'),
        'created_by' => $owner->id,
        'created_at' => now(),
    ]);
    $snapshot = [
        'number' => 'Q-2026-000099',
        'edition' => 1,
        'date' => '2026-12-20',
        'currency' => 'INR',
        'company' => ['name' => $tenant->name, 'tagline' => null, 'address' => null, 'gstin' => null, 'email' => $tenant->contact_email, 'phone' => null],
        'recipient' => ['name' => 'Template Quote Lead', 'email' => 'tpl-lead@example.test', 'phone' => null],
        'title' => 'Scope Template Test',
        'lines' => [],
        'charge_label' => null,
        'totals' => ['subtotal_minor' => 1000, 'discount_minor' => 0, 'taxable_minor' => 1000, 'tax_minor' => 0, 'total_minor' => 1000, 'additional_charge_minor' => 0, 'charge_tax_minor' => 0, 'grand_total_minor' => 1000],
    ];
    app(TenantContext::class)->set($tenant->id);
    $snapHash = app(BoqQuotations::class)->fingerprint($snapshot);
    $quotePublic = (string) Str::ulid();
    $quoteId = DB::table('boq_quotations')->insertGetId([
        'public_id' => $quotePublic,
        'tenant_id' => $tenant->id,
        'template_id' => $scope->id,
        'workspace_version_id' => $verId,
        'lead_id' => $leadId,
        'number' => 'Q-2026-000099',
        'edition' => 1,
        'source_revision' => $scope->revision,
        'status' => 'sent',
        'sent_at' => now(),
        'revision' => 2,
        'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        'snapshot_hash' => $snapHash,
        'created_by' => $owner->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $secretToken = bin2hex(random_bytes(32));
    DB::table('boq_quotation_deliveries')->insert([
        [
            'tenant_id' => $tenant->id, 'quotation_id' => $quoteId, 'public_id' => (string) Str::ulid(),
            'requested_by' => $owner->id, 'request_hash' => hash('sha256', 'link1'), 'payload_hash' => hash('sha256', 'p1'),
            'mode' => 'link', 'status' => 'accepted', 'token_hash' => hash('sha256', $secretToken),
            'encrypted_token' => Crypt::encryptString($secretToken), 'expires_at' => now()->addDays(15),
            'dispatched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ],
        [
            'tenant_id' => $tenant->id, 'quotation_id' => $quoteId, 'public_id' => (string) Str::ulid(),
            'requested_by' => $owner->id, 'request_hash' => hash('sha256', 'pdf1'), 'payload_hash' => hash('sha256', 'p2'),
            'mode' => 'pdf', 'status' => 'ready', 'token_hash' => hash('sha256', 't2'),
            'encrypted_token' => Crypt::encryptString('t2'), 'expires_at' => now()->addDays(15),
            'dispatched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ],
    ]);
    app(TenantContext::class)->clear();

    // Owner updating template revokes stale mode='pdf' delivery and returns incremented revision
    $this->patchJson("http://app.atelier.test/api/v1/quotations/{$quotePublic}/template", [
        'template' => 'minimal',
        'revision' => 2,
    ])->assertOk()->assertJsonPath('revision', 3);

    expect(DB::table('boq_quotation_deliveries')->where('quotation_id', $quoteId)->where('mode', 'pdf')->whereNull('revoked_at')->count())->toBe(0);

    // Read-only viewer must NOT see decrypted bearer token on quotation show page
    $this->signIntoPanel($viewer);
    $this->get("http://app.atelier.test/quotations/{$quotePublic}")
        ->assertOk()
        ->assertDontSee($secretToken);
});
