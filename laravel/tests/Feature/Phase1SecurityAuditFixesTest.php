<?php

use App\Domain\Billing\BillingOrder;
use App\Domain\Billing\PrepareBillingOrder;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadWork;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Actions\VerifyLoginCaptcha;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Workspace\LeadIntegrationsController;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, PlanCatalogue::class);

function phase1CreateWorkspaceMember(Tenant $tenant, string $email, string $role = 'sales', ?array $permissions = null): array
{
    $user = User::factory()->create([
        'name' => 'Member '.Str::upper(Str::random(4)),
        'email' => $email,
        'password' => Hash::make('acceptance-test-passphrase'),
    ]);

    $customRoleId = null;
    if ($permissions !== null) {
        $name = 'Custom '.Str::random(5);
        $customRoleId = DB::table('workspace_roles')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $tenant->id,
            'slug' => Str::slug($name),
            'name' => $name,
            'description' => 'Phase 1 test custom role',
            'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $membershipPublicId = (string) Str::ulid();
    $membershipId = DB::table('memberships')->insertGetId([
        'public_id' => $membershipPublicId,
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'role' => $role,
        'custom_role_id' => $customRoleId,
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return ['user' => $user, 'membership_id' => $membershipId, 'membership_public_id' => $membershipPublicId, 'custom_role_id' => $customRoleId];
}

test('A-04 and A-10 harden site capture against paused connectors/client is_test and fail-closed empty Meta/Google form allowlists', function () {
    $fixture = $this->entitlementFixture(false);
    $tenant = $fixture['tenant'];
    $siteKey = 'ssk_'.Str::lower(Str::random(20));

    $connId = DB::table('integration_connections')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'provider' => 'website',
        'name' => 'Paused Studio Site',
        'status' => 'paused',
        'site_key' => $siteKey,
        'external_account_id' => 'https://studio-paused.example.test',
        'settings' => json_encode(['capture_forms' => true], JSON_THROW_ON_ERROR),
        'credentials_encrypted' => Crypt::encryptString(json_encode(['webhook_secret' => 'sec_test_123'], JSON_THROW_ON_ERROR)),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // A-04: Paused connector must reject submission even when client injects is_test=true
    $this->withHeaders(['Origin' => 'https://studio-paused.example.test'])
        ->postJson("http://forms.atelier.test/lead-capture/{$siteKey}", [
            'is_test' => true,
            'form_key' => 'contact',
            'page_url' => 'https://studio-paused.example.test/contact',
            'fields' => [
                'name' => 'Attacker Test',
                'phone' => '+919876500001',
                'email' => 'attacker@example.test',
            ],
        ])
        ->assertStatus(403);

    expect(DB::table('leads')->where('tenant_id', $tenant->id)->count())->toBe(0);

    // A-10: Google Ads webhook with configured form_id allowlist must reject payload missing form_id
    $googleConnPublicId = (string) Str::ulid();
    $googleKey = 'gads_secret_'.Str::random(16);
    DB::table('integration_connections')->insert([
        'public_id' => $googleConnPublicId,
        'tenant_id' => $tenant->id,
        'provider' => 'google_ads',
        'name' => 'Google Ads Lead Forms',
        'status' => 'connected',
        'external_account_id' => 'google-form-only-123',
        'settings' => json_encode(['form_id' => 'google-form-only-123'], JSON_THROW_ON_ERROR),
        'credentials_encrypted' => Crypt::encryptString(json_encode(['google_key' => $googleKey], JSON_THROW_ON_ERROR)),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->postJson("http://forms.atelier.test/webhooks/lead-intake/google-ads/{$googleConnPublicId}", [
        'google_key' => $googleKey,
        'lead_id' => 'glead_empty_form_1',
        'user_column_data' => [
            ['column_id' => 'FULL_NAME', 'string_value' => 'Forged Google Lead'],
            ['column_id' => 'PHONE_NUMBER', 'string_value' => '+919876500002'],
        ],
    ])->assertForbidden();

    expect(DB::table('leads')->where('tenant_id', $tenant->id)->count())->toBe(0);
    expect($connId)->toBeGreaterThan(0);
});

test('A-05 verifies expected captcha action for register vs login', function () {
    config(['platform_settings.captcha_login_enabled' => true]);

    $admin = PlatformUser::factory()->create();
    $settings = app(PlatformSettings::class);
    $captcha = $settings->display('captcha');
    $settings->update('captcha', $captcha['revision'], array_merge($captcha['values'], [
        'captcha_provider' => 'turnstile',
        'protect_workspace_login' => true,
        'captcha_site_key' => '1x00000000000000000000AA',
        'captcha_secret' => '1x0000000000000000000000000000000AA',
    ]), $admin->id, app(RecordPlatformAudit::class));

    Http::fake([
        'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::sequence()
            ->push(['success' => true, 'hostname' => 'app.atelier.test', 'action' => 'register'], 200)
            ->push(['success' => true, 'hostname' => 'app.atelier.test', 'action' => 'login'], 200),
    ]);

    $reqOk = Request::create('http://app.atelier.test/register', 'POST', [
        'cf-turnstile-response' => 'valid-token-register',
    ]);
    app(VerifyLoginCaptcha::class)->verify($reqOk, Panel::Workspace, 'register');

    $reqMismatch = Request::create('http://app.atelier.test/register', 'POST', [
        'cf-turnstile-response' => 'valid-token-wrong-action',
    ]);
    expect(fn () => app(VerifyLoginCaptcha::class)->verify($reqMismatch, Panel::Workspace, 'register'))
        ->toThrow(ValidationException::class);
});

test('PR-01, PR-02, PR-05 and PR-06 isolate lead activities, questionnaire shares, ping, reassignment and duplicate merge across sales reps', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture(true);
    $tenant = $fixture['tenant'];

    $salesPerms = [
        Permission::ReadWorkspace->value,
        Permission::EditLeads->value,
    ];
    $repA = phase1CreateWorkspaceMember($tenant, 'repa@phase1.test', 'sales', $salesPerms);
    $repB = phase1CreateWorkspaceMember($tenant, 'repb@phase1.test', 'sales', $salesPerms);

    app(TenantContext::class)->set($tenant->id);
    $leadB = app(LeadDirectory::class)->record(
        [
            'name' => 'Rep B Private Client',
            'phone' => '+919811223344',
            'email' => 'private.b@example.test',
            'source' => 'manual',
            'assignee_id' => $repB['membership_id'],
        ],
        'manual:'.Str::uuid(),
        $repB['user']->id
    );
    $leadA = app(LeadDirectory::class)->record(
        [
            'name' => 'Rep A Own Client',
            'phone' => '+919811223399',
            'email' => 'own.a@example.test',
            'source' => 'manual',
            'assignee_id' => $repA['membership_id'],
        ],
        'manual:'.Str::uuid(),
        $repA['user']->id
    );
    $taskB = app(LeadWork::class)->schedule($leadB->public_id, [
        'request_key' => (string) Str::uuid(),
        'kind' => 'site_visit',
        'title' => 'Private Villa Measurement',
        'starts_at' => now()->addDay()->format('Y-m-d\TH:i'),
        // A Sales member schedules the visit without a visitor; the Site Visitor Lead assigns it.
        'location' => 'South Delhi',
        'notes' => 'Confidential client walkthrough',
    ], $repB['user']->id);
    $taskBPublicId = (string) $taskB->public_id;
    $form = app(LeadForms::class)->publish([
        'kind' => 'lead',
        'title' => 'Design Intake',
        'theme' => 'light',
        'origins' => ['https://studio.example.test'],
        'fields' => [['key' => 'city', 'label' => 'City', 'type' => 'text', 'required' => false, 'options' => []]],
    ]);
    app(TenantContext::class)->clear();

    // Sign in as Rep A (no ViewAllLeads)
    $this->signIntoPanel($repA['user']);

    // PR-01: Rep A cannot finish, reschedule, open drawer, or share questionnaire for Rep B's lead/task
    $this->patch("http://app.atelier.test/leads/{$leadB->public_id}/tasks/{$taskBPublicId}", [
        'state' => 'done',
    ])->assertForbidden();

    $this->patch("http://app.atelier.test/leads/{$leadB->public_id}/tasks/{$taskBPublicId}/reschedule", [
        'starts_at' => now()->addDays(2)->format('Y-m-d\TH:i'),
    ])->assertForbidden();

    $this->get("http://app.atelier.test/site-visits/{$leadB->public_id}/{$taskBPublicId}/drawer")
        ->assertForbidden();

    $this->post("http://app.atelier.test/leads/{$leadB->public_id}/questionnaires", [
        'form' => $form->public_id,
    ])->assertForbidden();

    // PR-02: X-Lead-Table-Ping must tell Rep A about their own leads only: a change of Rep B's lead leaves the mark as it is
    $ping = fn (): string => (string) $this->withHeaders(['X-Lead-Table-Ping' => '1'])->getJson('http://app.atelier.test/leads')->assertOk()->json('sig');
    $pingSig = $ping();
    expect($pingSig)->not->toBe('');
    DB::table('leads')->where('id', $leadB->id)->update(['revision' => 9, 'updated_at' => now()->addMinute()]);
    expect($ping())->toBe($pingSig);
    DB::table('leads')->where('id', $leadA->id)->update(['updated_at' => now()->addMinute()]);
    expect($ping())->not->toBe($pingSig);

    // PR-05: Rep A cannot reassign their own lead to Rep B via PATCH /leads/{lead}
    $newStatusPublicId = (string) DB::table('lead_statuses')
        ->where('tenant_id', $tenant->id)
        ->where('code', 'new')
        ->value('public_id');
    $this->patchJson("http://app.atelier.test/api/v1/leads/{$leadA->public_id}", [
        'revision' => 1,
        'status' => $newStatusPublicId,
        'assignee' => $repB['membership_public_id'],
    ])->assertForbidden();

    // PR-06: Rep A submitting a duplicate phone via web form belonging to Rep B must be rejected and NOT mutate Rep B's lead
    $this->post('http://app.atelier.test/leads', [
        'name' => 'Overwrite Attempt',
        'phone' => '+919811223344',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertStatus(409);

    expect(DB::table('leads')->where('id', $leadB->id)->value('name'))->toBe('Rep B Private Client');
});

test('PR-03 prevents non-owner ManageTeam user from escalating privileges via WorkspaceRoles', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture(false);
    $tenant = $fixture['tenant'];

    $manager = phase1CreateWorkspaceMember($tenant, 'team-mgr@phase1.test', 'manager', [
        Permission::ReadWorkspace->value,
        Permission::ManageTeam->value,
        Permission::EditLeads->value,
    ]);
    $coworker = phase1CreateWorkspaceMember($tenant, 'coworker@phase1.test', 'sales', [
        Permission::ReadWorkspace->value,
        Permission::EditLeads->value,
    ]);

    // Owner creates a higher-privilege custom role containing ManageCompany
    $this->signIntoPanel($fixture['user']);
    $this->postJson('http://app.atelier.test/team/roles', [
        'name' => 'Studio Finance',
        'description' => 'Owner-only high-privilege role',
        'permissions' => [Permission::ManageCompany->value, Permission::EditLeads->value],
    ])->assertCreated();
    $highRole = DB::table('workspace_roles')
        ->where('tenant_id', $tenant->id)
        ->where('name', 'Studio Finance')
        ->firstOrFail();

    // Sign in as non-owner manager (holds ManageTeam, does NOT hold ManageCompany)
    $this->post('http://app.atelier.test/logout');
    $this->signIntoPanel($manager['user']);

    // Creating a role with ManageCompany (which manager does not hold) must fail with 403
    $this->post('http://app.atelier.test/team/roles', [
        'name' => 'Shadow Admin',
        'permissions' => [Permission::ManageCompany->value],
    ])->assertForbidden();

    // Editing own custom role must fail with 403
    $ownRolePublicId = (string) DB::table('workspace_roles')->where('id', $manager['custom_role_id'])->value('public_id');
    $this->patch("http://app.atelier.test/team/roles/{$ownRolePublicId}", [
        'name' => 'Self Edit',
        'permissions' => [Permission::ManageTeam->value],
    ])->assertForbidden();

    // Assigning a higher-privilege role (created by owner) to a coworker must fail with 403
    $this->patch("http://app.atelier.test/team/members/{$coworker['membership_public_id']}", [
        'role_choice' => 'custom:'.$highRole->public_id,
        'status' => 'active',
    ])->assertForbidden();
});

test('PR-04 allows workspace owner to cancel an open pending billing order and refuses cancelling settled orders', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture(true);
    $owner = $fixture['user'];
    $tenant = $fixture['tenant'];
    $plan = Plan::query()->findOrFail($fixture['plan']->id);
    $sub = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->firstOrFail();

    $this->signIntoPanel($owner);

    app(TenantContext::class)->set($tenant->id);
    $order = new BillingOrder;
    $order->forceFill([
        'public_id' => (string) Str::ulid(),
        'plan_version_id' => $plan->published_version_id,
        'cycle' => 'monthly',
        'request_key_hash' => hash('sha256', (string) Str::uuid()),
        'currency' => 'INR',
        'amount_minor' => 99900,
        'provider_account' => hash('sha256', 'rzp_test_account'),
        'provider_mode' => 'test',
        'provider_order_id' => 'order_phase1_'.Str::random(10),
        'status' => 'ready',
        'upgrade_from_subscription_id' => $sub->id,
        'upgrade_from_version_id' => $sub->plan_version_id,
        'upgrade_from_revision' => $sub->revision,
    ])->save();

    $settled = new BillingOrder;
    $settled->forceFill([
        'public_id' => (string) Str::ulid(),
        'plan_version_id' => $plan->published_version_id,
        'cycle' => 'annual',
        'request_key_hash' => hash('sha256', (string) Str::uuid()),
        'currency' => 'INR',
        'amount_minor' => 999000,
        'provider_account' => hash('sha256', 'rzp_test_account'),
        'provider_mode' => 'test',
        'provider_order_id' => 'order_phase1_settled_'.Str::random(8),
        'status' => 'settled',
        'upgrade_from_subscription_id' => $sub->id,
        'upgrade_from_version_id' => $sub->plan_version_id,
        'upgrade_from_revision' => $sub->revision,
    ])->save();
    app(TenantContext::class)->clear();

    $this->post("http://app.atelier.test/billing/orders/{$order->public_id}/cancel", [
        'password' => 'acceptance-test-passphrase',
    ])->assertRedirect('http://app.atelier.test/billing');

    expect(DB::table('billing_orders')->where('id', $order->id)->value('status'))->toBe('cancelled');

    app(TenantContext::class)->set($tenant->id);
    try {
        expect(fn () => app(PrepareBillingOrder::class)->cancel($settled))
            ->toThrow(PlanConflict::class);
    } finally {
        app(TenantContext::class)->clear();
    }
});

test('U-01 blocks private, loopback, custom-port and userinfo URLs in LeadIntegrationsController SSRF guard', function () {
    Http::fake();
    $controller = app(LeadIntegrationsController::class);

    $normalize = new ReflectionMethod(LeadIntegrationsController::class, 'normalizeOrigin');
    $normalize->setAccessible(true);
    expect(fn () => $normalize->invoke($controller, 'https://user:pass@studio.example.com'))->toThrow(ValidationException::class);
    expect($normalize->invoke($controller, 'https://studio.example.com/contact'))->toBe('https://studio.example.com');

    $verify = new ReflectionMethod(LeadIntegrationsController::class, 'verifyLiveSiteScript');
    $verify->setAccessible(true);

    foreach ([
        'https://user:pass@studio.example.com',
        'https://studio.example.com:8443',
        'https://169.254.169.254',
        'https://127.0.0.1',
        'https://10.0.0.1',
        'http://localhost:8000',
    ] as $ssrfOrigin) {
        $result = $verify->invoke($controller, $ssrfOrigin, 'ssk_test1234567890abcd');
        expect($result['ok'])->toBeFalse();
    }

    Http::assertNothingSent();
});

test('S-02, S-03, S-04 and S-05 enforce SaaS platform RBAC and 5-minute credential reveal TTL', function () {
    $this->withCredentials();

    $owner = PlatformUser::factory()->create(['role' => 'owner']);
    $ops = PlatformUser::factory()->create(['role' => 'operations']);
    $finance = PlatformUser::factory()->create(['role' => 'finance']);

    $paidPlan = Plan::factory()->create();
    $paidPlan->forceFill(['status' => 'published', 'published_version_id' => $paidPlan->latest_version_id])->save();
    DB::table('plan_versions')->where('id', $paidPlan->latest_version_id)->update([
        'monthly_amount_minor' => 99900,
        'annual_amount_minor' => 999000,
    ]);

    $tenant = Tenant::create(['name' => 'Protected Studio', 'slug' => 'protected-'.strtolower((string) Str::ulid())]);
    $subId = DB::table('tenant_subscriptions')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'plan_id' => $paidPlan->id,
        'plan_version_id' => $paidPlan->published_version_id,
        'status' => 'active',
        'cycle' => 'monthly',
        'starts_at' => now()->subDays(10),
        'ends_at' => now()->addDays(20),
        'grace_ends_at' => now()->addDays(27),
        'revision' => 1,
        'created_by' => $owner->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $subPublicId = (string) DB::table('tenant_subscriptions')->where('id', $subId)->value('public_id');

    $invoiceNumber = 'ABQ-MN-'.strtoupper(substr((string) Str::ulid(), -16));
    DB::table('saas_invoices')->insert([
        'tenant_id' => $tenant->id,
        'plan_version_id' => (int) $paidPlan->published_version_id,
        'number' => $invoiceNumber,
        'source' => 'manual',
        'source_id' => random_int(100000, 999999),
        'channel' => 'bank_transfer',
        'company_name' => $tenant->name,
        'plan_name' => 'Studio Pro',
        'cycle' => 'monthly',
        'currency' => 'INR',
        'amount_minor' => 99900,
        'issued_at' => now(),
    ]);

    // Sign in as operations
    $this->signIntoPanel($ops, 'test-only-long-passphrase');

    // S-02: operations cannot delete a company
    $this->delete("http://admin.atelier.test/companies/{$tenant->public_id}", [
        'password' => 'test-only-long-passphrase',
        'confirm_name' => $tenant->name,
    ])->assertForbidden();
    expect(Tenant::query()->whereKey($tenant->id)->exists())->toBeTrue();

    // S-03: operations cannot renew a paid subscription
    $this->post("http://admin.atelier.test/subscriptions/{$subPublicId}/status", [
        'request_key' => (string) Str::uuid(),
        'revision' => 1,
        'action' => 'renew',
    ])->assertForbidden();

    // S-04: finance cannot void/cancel an invoice
    $this->post('http://admin.atelier.test/logout');
    $this->signIntoPanel($finance, 'test-only-long-passphrase');

    $this->post("http://admin.atelier.test/invoices/{$invoiceNumber}/cancel", [
        'request_key' => (string) Str::uuid(),
        'cancel_reason' => 'Unauthorized finance void attempt',
    ])->assertForbidden();
    expect(DB::table('saas_invoices')->where('number', $invoiceNumber)->value('cancelled_at'))->toBeNull();

    // S-04 (positive) + S-05: owner CAN cancel invoice idempotently, and stale reveal_company_access is auto-cleared
    $this->post('http://admin.atelier.test/logout');
    $this->signIntoPanel($owner, 'test-only-long-passphrase');

    $cancelKey = (string) Str::uuid();
    $this->post("http://admin.atelier.test/invoices/{$invoiceNumber}/cancel", [
        'request_key' => $cancelKey,
        'cancel_reason' => 'Duplicate billing entry voided',
    ])->assertRedirect();
    expect(DB::table('saas_invoices')->where('number', $invoiceNumber)->value('cancelled_at'))->not->toBeNull();

    // Replay with same request_key succeeds idempotently
    $this->post("http://admin.atelier.test/invoices/{$invoiceNumber}/cancel", [
        'request_key' => $cancelKey,
        'cancel_reason' => 'Duplicate billing entry voided',
    ])->assertRedirect();

    // S-05: expired reveal_company_access session entry must be cleared and NOT rendered
    $this->withSession([
        'reveal_company_access' => [
            'company' => $tenant->public_id,
            'expires_at' => now()->subMinute()->timestamp,
        ],
        'auth.password_confirmed_at' => now()->timestamp,
    ])->get("http://admin.atelier.test/companies/{$tenant->public_id}?tab=access")
        ->assertOk()
        ->assertSessionMissing('reveal_company_access');
});
