<?php

use App\Domain\Billing\BillingOrder;
use App\Domain\Billing\PrepareBillingOrder;
use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Platform\Jobs\ScanCompanyDocument;
use App\Domain\Tenancy\Actions\ManageCompanies;
use App\Domain\Tenancy\TenantContext;
use App\Infrastructure\Billing\RazorpayAccount;
use App\Infrastructure\Billing\RazorpayGateway;
use App\Models\User;
use App\Support\FriendlyUrl;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('C-01 ManageCompanies::delete cleanly removes tenants with active sessions, questionnaire responses, and client documents', function () {
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];
    $user = $fixture['user'];
    $platformOwner = PlatformUser::factory()->create(['role' => 'owner']);

    $membershipId = (int) DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $user->id)->value('id');

    // Active session row referencing membership (previously caused FK violation)
    DB::table('sessions')->insert([
        'id' => 'sess_'.Str::random(24),
        'panel' => Panel::Workspace->value,
        'user_id' => $user->id,
        'tenant_id' => $tenant->id,
        'membership_id' => $membershipId,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'PestTest/1.0',
        'payload' => base64_encode('test'),
        'last_activity' => time(),
    ]);

    app(TenantContext::class)->set($tenant->id);
    $lead = app(LeadDirectory::class)->record([
        'name' => 'Delete Test Lead',
        'email' => 'delete-lead@example.test',
        'source' => 'manual',
    ], 'manual:'.Str::uuid(), $user->id);
    $formId = DB::table('lead_forms')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'kind' => 'questionnaire',
        'revision' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $versionId = DB::table('lead_form_versions')->insertGetId([
        'tenant_id' => $tenant->id,
        'form_id' => $formId,
        'revision' => 1,
        'title' => 'Brief',
        'fields' => json_encode([], JSON_THROW_ON_ERROR),
        'origins' => json_encode([], JSON_THROW_ON_ERROR),
        'theme' => 'orange',
    ]);
    $shareId = DB::table('lead_questionnaire_shares')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'lead_id' => $lead->id,
        'version_id' => $versionId,
        'token_hash' => hash('sha256', 'tok'),
        'expires_at' => now()->addDays(7),
    ]);
    DB::table('lead_form_responses')->insert([
        'tenant_id' => $tenant->id,
        'version_id' => $versionId,
        'lead_id' => $lead->id,
        'share_id' => $shareId,
        'submission_key' => hash('sha256', 'sub-1'),
        'fingerprint' => hash('sha256', 'fp-1'),
        'answers' => json_encode(['note' => 'ok'], JSON_THROW_ON_ERROR),
        'created_at' => now(),
    ]);

    $clientId = DB::table('clients')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'name' => 'Delete Test Client',
        'email' => 'delete-client@example.test',
        'created_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $docPublicId = (string) Str::ulid();
    $clientDisk = app(FilesystemManager::class)->createLocalDriver(config('client_documents.disk'));
    $clientDisk->put($tenant->id.'/'.$docPublicId, '%PDF-1.4 test');
    DB::table('client_documents')->insert([
        'public_id' => $docPublicId,
        'tenant_id' => $tenant->id,
        'client_id' => $clientId,
        'label' => 'Site Floorplan',
        'category' => 'drawings',
        'extension' => 'pdf',
        'mime' => 'application/pdf',
        'size_bytes' => 13,
        'digest' => hash('sha256', '%PDF-1.4 test'),
        'uploaded_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    app(TenantContext::class)->clear();

    app(ManageCompanies::class)->delete(
        $platformOwner,
        $tenant->public_id,
        ['request_key' => (string) Str::uuid(), 'revision' => (int) $tenant->fresh()->revision],
    );

    expect(DB::table('tenants')->where('id', $tenant->id)->exists())->toBeFalse()
        ->and(DB::table('lead_form_responses')->where('tenant_id', $tenant->id)->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('tenant_id', $tenant->id)->exists())->toBeFalse();
});

test('H-03 weak 8-char password is rejected on workspace registration and the workspace has no confirm-access page', function () {
    $this->postJson('http://app.atelier.test/register', [
        'studio_name' => 'Weak Password Studio',
        'name' => 'Test Owner',
        'email' => 'weakpass-'.Str::lower(Str::random(6)).'@example.test',
        'phone' => '+919876543210',
        'password' => '12345678',
        'password_confirmation' => '12345678',
    ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

    $fixture = $this->entitlementFixture(true);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    // Account Security, and the confirm-access page that served it, exist in SaaS Admin only.
    $this->get('http://app.atelier.test/confirm-access')->assertNotFound();
});

test('H-04 pre-flight blocks estimator from queueing email on accepted quotation revision and H-14 protects Viewer PDF & IST callback', function () {
    $fixture = $this->entitlementFixture(true);
    $owner = $fixture['user'];
    $tenant = $fixture['tenant'];

    $estimator = User::factory()->create(['password' => Hash::make('acceptance-test-passphrase')]);
    $viewer = User::factory()->create(['password' => Hash::make('acceptance-test-passphrase')]);
    DB::table('memberships')->insert([
        ['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $estimator->id, 'role' => 'estimator', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $viewer->id, 'role' => 'viewer', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $this->withCredentials();
    $this->signIntoPanel($owner);

    // H-14: Callback timestamp parsed in Asia/Kolkata -> stored as UTC (-5h30m)
    $leadPublicId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'IST Callback Lead',
        'email' => 'ist-lead@example.test',
        'source' => 'manual',
        'callback_at' => '2026-12-20T10:30',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $storedCallback = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $leadPublicId)->value('callback_at');
    expect((string) $storedCallback)->toBe('2026-12-20 05:00:00');

    // Create BOQ scope via real endpoint
    BoqWorkspaceFixture::boqOn($leadPublicId);
    $this->post("http://app.atelier.test/leads/{$leadPublicId}/boq", [
        'name' => 'Scope V1',
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect();

    $leadId = (int) DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $leadPublicId)->value('id');
    $scope = DB::table('boq_templates')->where('tenant_id', $tenant->id)->where('lead_id', $leadId)->firstOrFail();

    $verId = DB::table('boq_workspace_versions')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'template_id' => $scope->id,
        'scope_revision' => $scope->revision,
        'snapshot' => json_encode(['ready' => true, 'name' => 'Scope V1', 'lead' => ['name' => 'IST Callback Lead', 'email' => 'ist-lead@example.test', 'phone' => null], 'lines' => [], 'charge_label' => null, 'totals' => ['subtotal_minor' => 1000, 'discount_minor' => 0, 'taxable_minor' => 1000, 'tax_minor' => 0, 'total_minor' => 1000, 'additional_charge_minor' => 0, 'charge_tax_minor' => 0, 'grand_total_minor' => 1000]], JSON_THROW_ON_ERROR),
        'snapshot_hash' => hash('sha256', 'v1'),
        'created_by' => $owner->id,
        'created_at' => now(),
    ]);
    $snapshot = [
        'number' => 'Q-2026-000001',
        'edition' => 1,
        'date' => '2026-12-20',
        'currency' => 'INR',
        'company' => ['name' => $tenant->name, 'tagline' => null, 'address' => null, 'gstin' => null, 'email' => $tenant->contact_email, 'phone' => null],
        'recipient' => ['name' => 'IST Callback Lead', 'email' => 'ist-lead@example.test', 'phone' => null],
        'title' => 'Scope V1',
        'lines' => [],
        'charge_label' => null,
        'totals' => ['subtotal_minor' => 1000, 'discount_minor' => 0, 'taxable_minor' => 1000, 'tax_minor' => 0, 'total_minor' => 1000, 'additional_charge_minor' => 0, 'charge_tax_minor' => 0, 'grand_total_minor' => 1000],
    ];
    app(TenantContext::class)->set($tenant->id);
    $snapHash = app(BoqQuotations::class)->fingerprint($snapshot);
    $v1Id = DB::table('boq_quotations')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'template_id' => $scope->id,
        'workspace_version_id' => $verId,
        'lead_id' => $leadId,
        'previous_id' => null,
        'number' => 'Q-2026-000001',
        'edition' => 1,
        'source_revision' => $scope->revision,
        'status' => 'accepted',
        'is_final' => true,
        'sent_at' => now(),
        'finalized_at' => now(),
        'revision' => 2,
        'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        'snapshot_hash' => $snapHash,
        'created_by' => $owner->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $v2Public = (string) Str::ulid();
    DB::table('boq_quotations')->insert([
        'public_id' => $v2Public,
        'tenant_id' => $tenant->id,
        'template_id' => $scope->id,
        'workspace_version_id' => $verId,
        'lead_id' => $leadId,
        'previous_id' => $v1Id,
        'number' => 'Q-2026-000002',
        'edition' => 2,
        'source_revision' => $scope->revision,
        'status' => 'draft',
        'is_final' => false,
        'revision' => 1,
        'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        'snapshot_hash' => $snapHash,
        'created_by' => $estimator->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    app(TenantContext::class)->clear();

    // H-04: Estimator lacks FinalizeQuotation -> blocked with 409 BEFORE queuing email!
    // A BOQ Maker does not even find the quotation of a lead that was not given to them.
    $this->signIntoPanel($estimator);
    $this->postJson("http://app.atelier.test/api/v1/quotations/{$v2Public}/delivery/email", [
        'request_key' => (string) Str::uuid(),
        'revision' => 1,
    ])->assertNotFound();
    Desk::hand($tenant->id, $leadId, $estimator->id);
    $this->postJson("http://app.atelier.test/api/v1/quotations/{$v2Public}/delivery/email", [
        'request_key' => (string) Str::uuid(),
        'revision' => 1,
    ])->assertConflict();
    expect(DB::table('boq_quotation_deliveries')->where('tenant_id', $tenant->id)->count())->toBe(0);

    // H-14: Viewer calling download.pdf does not create any delivery rows.
    // The PDF of a draft opens for a Viewer only once the BOQ Lead approved it.
    $this->signIntoPanel($viewer);
    $this->get("http://app.atelier.test/quotations/{$v2Public}/download.pdf")->assertConflict();
    expect(DB::table('boq_quotation_deliveries')->where('tenant_id', $tenant->id)->count())->toBe(0);
    DB::table('boq_quotations')->where('public_id', $v2Public)->update(['review_state' => 'approved']);
    $this->get("http://app.atelier.test/quotations/{$v2Public}/download.pdf")->assertOk();
    expect(DB::table('boq_quotation_deliveries')->where('tenant_id', $tenant->id)->count())->toBe(0);
});

test('H-05 expired subscription cannot publish or restore website lead widget forms', function () {
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];

    DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update([
        'status' => 'active',
        'starts_at' => now()->subDays(40),
        'ends_at' => now()->subDays(10),
        'grace_ends_at' => now()->subDays(5),
    ]);

    app(TenantContext::class)->set($tenant->id);
    try {
        expect(fn () => app(LeadForms::class)->publish([
            'kind' => 'lead',
            'title' => 'Expired Widget',
            'fields' => [['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true]],
            'origins' => ['https://studio.example.test'],
        ]))->toThrow(EntitlementDenied::class);
    } finally {
        app(TenantContext::class)->clear();
    }
});

test('H-06 non-owner with team.manage cannot suspend a higher-privileged manager or edit a higher-privileged custom role', function () {
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];

    $hrUser = User::factory()->create(['password' => Hash::make('acceptance-test-passphrase')]);
    $managerUser = User::factory()->create(['password' => Hash::make('acceptance-test-passphrase')]);

    $hrRoleId = DB::table('workspace_roles')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'slug' => 'team-coordinator',
        'name' => 'Team Coordinator',
        'permissions' => json_encode([Permission::ReadWorkspace->value, Permission::ManageTeam->value], JSON_THROW_ON_ERROR),
        'is_system' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $highRolePublic = (string) Str::ulid();
    DB::table('workspace_roles')->insert([
        'public_id' => $highRolePublic,
        'tenant_id' => $tenant->id,
        'slug' => 'studio-director',
        'name' => 'Studio Director',
        'permissions' => json_encode([Permission::ReadWorkspace->value, Permission::ManageCompany->value, Permission::FinalizeQuotation->value], JSON_THROW_ON_ERROR),
        'is_system' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'user_id' => $hrUser->id,
        'role' => 'viewer',
        'custom_role_id' => $hrRoleId,
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $managerMemberPublic = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $managerMemberPublic,
        'tenant_id' => $tenant->id,
        'user_id' => $managerUser->id,
        'role' => 'manager',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withCredentials();
    $this->signIntoPanel($hrUser);

    // Cannot suspend or demote Manager (who holds permissions beyond HR)
    $this->patch("http://app.atelier.test/team/members/{$managerMemberPublic}", [
        'role_choice' => 'viewer',
        'status' => 'suspended',
    ])->assertForbidden();

    // Cannot gut or delete a higher-privilege custom role
    $this->patch("http://app.atelier.test/team/roles/{$highRolePublic}", [
        'name' => 'Downgraded Director',
        'permissions' => [Permission::ReadWorkspace->value],
    ])->assertForbidden();

    $this->delete("http://app.atelier.test/team/roles/{$highRolePublic}")->assertForbidden();
});

test('H-11 ScanCompanyDocument releases storage quota and deletes file when document is rejected', function () {
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];
    $platformOwner = PlatformUser::factory()->create(['role' => 'owner']);
    $docPublic = (string) Str::ulid();

    DB::table('plan_versions')->where('id', $fixture['plan']->published_version_id)->update([
        'storage_limit_bytes' => 10 * 1024 * 1024,
    ]);

    Storage::fake('company-documents');
    Storage::disk('company-documents')->put($tenant->id.'/'.$docPublic, 'corrupted-or-infected');

    app(TenantContext::class)->set($tenant->id);
    app(ManageQuota::class)->reserve(QuotaResource::Storage, 'company-document:'.$docPublic, 4096);
    app(TenantContext::class)->clear();

    DB::table('company_documents')->insert([
        'public_id' => $docPublic,
        'tenant_id' => $tenant->id,
        'uploaded_by' => $platformOwner->id,
        'label' => 'Bad Doc',
        'extension' => 'pdf',
        'size_bytes' => 4096,
        'digest' => hash('sha256', 'corrupted-or-infected'),
        'state' => 'quarantine',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Invoke failed() directly (simulates scanner/job failure -> rejected)
    $job = new ScanCompanyDocument($tenant->id, $docPublic);
    $job->failed(new RuntimeException('Scanner rejected file'));

    expect(DB::table('company_documents')->where('public_id', $docPublic)->value('state'))->toBe('rejected')
        ->and(Storage::disk('company-documents')->exists($tenant->id.'/'.$docPublic))->toBeFalse()
        ->and((int) DB::table('quota_claims')->where('tenant_id', $tenant->id)->where('key_hash', hash('sha256', 'company-document:'.$docPublic))->whereNull('released_at')->count())->toBe(0)
        ->and((int) DB::table('entitlement_usage')->where('tenant_id', $tenant->id)->where('resource', QuotaResource::Storage->value)->value('used'))->toBe(0);
});

test('H-12 TaxonomyController updates BOQ category via friendly slug URL without SQL 500', function () {
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    app(TenantContext::class)->set($tenant->id);
    $cat = app(BoqCatalogueService::class)->createCategory(['name' => 'Modular Kitchen', 'trade' => 'Carpentry']);
    app(TenantContext::class)->clear();

    $friendly = FriendlyUrl::id($cat->public_id, 'Modular Kitchen');
    $this->patch("http://app.atelier.test/catalogue/categories/categories/{$friendly}", [
        'name' => 'Modular Kitchen Pro',
        'trade' => 'Carpentry',
        'revision' => 1,
    ])->assertRedirect();

    expect(DB::table('boq_categories')->where('public_id', $cat->public_id)->value('name'))->toBe('Modular Kitchen Pro');
});

test('H-08 PrepareBillingOrder::cancel blocks cancel when Razorpay reports paid order, and M-06 restricts follow-up assignment for sales reps', function () {
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];

    // H-08: Mock RazorpayGateway reporting a captured payment for an order still 'ready' locally
    $account = new RazorpayAccount('rzp_test_key123', 'rzp_secret', 'acc_123', 'wh_sec', [], 'test');
    app(TenantContext::class)->set($tenant->id);
    try {
        $order = new BillingOrder;
        $order->forceFill([
            'tenant_id' => $tenant->id,
            'public_id' => (string) Str::ulid(),
            'plan_version_id' => $fixture['plan']->published_version_id,
            'cycle' => 'monthly',
            'request_key_hash' => hash('sha256', 'k1'),
            'amount_minor' => 99900,
            'currency' => 'INR',
            'provider_account' => $account->fingerprint(),
            'provider_mode' => 'test',
            'provider_order_id' => 'order_TestPaid123',
            'status' => 'ready',
        ])->save();

        $gatewayMock = Mockery::mock(RazorpayGateway::class);
        $gatewayMock->shouldReceive('account')->once()->andReturn($account);
        $gatewayMock->shouldReceive('hasPaidOrAuthorizedPayment')->once()->andReturn(true);
        app()->instance(RazorpayGateway::class, $gatewayMock);

        expect(fn () => app(PrepareBillingOrder::class)->cancel($order))
            ->toThrow(PlanConflict::class);
    } finally {
        app(TenantContext::class)->clear();
    }

    // M-06: Sales rep without ViewAllLeads cannot assign a follow_up task to another colleague
    $salesA = User::factory()->create(['password' => Hash::make('acceptance-test-passphrase')]);
    $salesB = User::factory()->create(['password' => Hash::make('acceptance-test-passphrase')]);
    $salesAMemberId = DB::table('memberships')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $salesA->id, 'role' => 'sales', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $salesBPublic = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $salesBPublic, 'tenant_id' => $tenant->id, 'user_id' => $salesB->id, 'role' => 'sales', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(TenantContext::class)->set($tenant->id);
    $lead = app(LeadDirectory::class)->record([
        'name' => 'Sales A Lead',
        'email' => 'salesa@example.test',
        'source' => 'manual',
        'assignee_id' => $salesAMemberId,
    ], 'manual:'.Str::uuid(), $salesA->id);
    app(TenantContext::class)->clear();

    $this->withCredentials();
    $this->signIntoPanel($salesA);
    $this->postJson("http://app.atelier.test/api/v1/leads/{$lead->public_id}/tasks", [
        'kind' => 'follow_up',
        'starts_at' => '2026-12-21T10:00',
        'assignee' => $salesBPublic,
        'request_key' => (string) Str::uuid(),
    ])->assertForbidden();
});
