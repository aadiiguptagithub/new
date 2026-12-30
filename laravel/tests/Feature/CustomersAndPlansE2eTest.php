<?php

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use App\Support\FriendlyUrl;
use App\Support\ReadableId;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class);

test('Customers & Plans end-to-end: Plans, Companies, and Subscriptions work across UI & backend with inline admin password and zero MFA prompt', function () {
    Notification::fake();

    $actor = PlatformUser::factory()->create([
        'role' => 'owner',
        'password' => 'acceptance-test-passphrase',
    ]);
    $this->withCredentials();
    $this->signIntoPanel($actor);

    $admin = 'http://admin.atelier.test';
    $planCode = 'studio-e2e-'.strtolower(Str::random(6));

    // Expire recent session confirmation (> 5 min) so inline admin_password is exercised end-to-end
    $this->travel(6)->minutes();

    // 1. PLANS & PRICING — index, create draft, add price version, publish, verify live on public website, archive
    $this->get($admin.'/plans')
        ->assertOk()
        ->assertSee('Total plans')
        ->assertSee('Published plans')
        ->assertSee('name="admin_password"', false);

    $createPlanRes = $this->from($admin.'/plans')->post($admin.'/plans', [
        'request_key' => (string) Str::uuid(),
        'form' => 'create-plan',
        'name' => 'Atelier Studio Elite',
        'code' => $planCode,
        'description' => 'Full turnkey interior estimation tier.',
        'currency' => 'INR',
        'monthly_price' => '2499.00',
        'annual_price' => '23990.00',
        'seat_limit' => 8,
        'project_limit' => 40,
        'storage_limit_gb' => '25',
        'meta_integration' => '1',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect();

    $plan = Plan::query()->where('code', $planCode)->with('latestVersion')->firstOrFail();
    $friendlyPlan = FriendlyUrl::id($plan->public_id, $plan->code);
    $createPlanRes->assertRedirect($admin.'/plans/'.$plan->public_id);

    $this->get($admin.'/plans/'.$friendlyPlan)
        ->assertOk()
        ->assertSee('Atelier Studio Elite')
        ->assertSee('Publish latest draft')
        ->assertSee('Price version history');

    // Add price version v2 & publish after another timeout using inline admin password only (no MFA)
    $this->travel(6)->minutes();
    $this->from($admin.'/plans/'.$plan->public_id)->post($admin.'/plans/'.$plan->public_id.'/versions', [
        'request_key' => (string) Str::uuid(),
        'form' => 'version-plan',
        'revision' => $plan->revision,
        'currency' => 'INR',
        'monthly_price' => '2999.00',
        'annual_price' => '28990.00',
        'seat_limit' => 12,
        'project_limit' => 60,
        'storage_limit_gb' => '50',
        'meta_integration' => '1',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/plans/'.$plan->public_id);

    $plan->refresh()->load('latestVersion');
    expect($plan->latestVersion->version)->toBe(2);

    $this->post($admin.'/plans/'.$plan->public_id.'/publish', [
        'request_key' => (string) Str::uuid(),
        'form' => 'publish-plan',
        'revision' => $plan->revision,
        'version' => $plan->latestVersion->public_id,
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/plans/'.$plan->public_id);

    // Published plan appears live on public pricing website
    $this->get(route('website.software.show', 'interior-design-crm'))
        ->assertOk()
        ->assertSee('Atelier Studio Elite')
        ->assertSee('2,999');

    // 2. COMPANIES — directory, onboard company with published plan, verify all 6 tabs, edit, suspend, reactivate, manage member
    $this->travel(6)->minutes();
    $this->get($admin.'/companies')
        ->assertOk()
        ->assertSee('Total companies')
        ->assertSee('Company directory')
        ->assertSee('name="admin_password"', false);

    $companySlug = 'aura-e2e-'.strtolower(Str::random(6));
    $companyEmail = 'owner-'.strtolower(Str::random(8)).'@example.test';

    $this->from($admin.'/companies')->post($admin.'/companies', [
        'request_key' => (string) Str::uuid(),
        'form' => 'new-company',
        'name' => 'Aura Design House E2E',
        'business_type' => 'interior-design',
        'contact_name' => 'Meera Sharma',
        'contact_email' => $companyEmail,
        'phone' => '+91 98200 11223',
        'city' => 'Mumbai',
        'slug' => $companySlug,
        'plan' => $plan->public_id,
        'cycle' => 'monthly',
        'initial_status' => 'trial',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect();

    $company = Tenant::query()->where('slug', $companySlug)->firstOrFail();
    $friendlyCompany = FriendlyUrl::id($company->public_id, $company->name);

    foreach (['overview', 'documents', 'access', 'subscription', 'billing', 'support'] as $tab) {
        $this->get($admin.'/companies/'.$friendlyCompany.'?tab='.$tab)
            ->assertOk()
            ->assertSee('Aura Design House E2E');
    }

    // Edit company profile, suspend, and reactivate using inline password after 6-min expiry
    $this->travel(6)->minutes();
    $this->from($admin.'/companies/'.$company->public_id)->patch($admin.'/companies/'.$company->public_id, [
        'request_key' => (string) Str::uuid(),
        'form' => 'edit-company',
        'revision' => $company->revision,
        'name' => 'Aura Design House E2E',
        'contact_name' => 'Meera Sharma',
        'contact_email' => $companyEmail,
        'city' => 'Bengaluru',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/companies/'.DB::table('tenants')->where('id', $company->id)->value('url_reference'));

    $company->refresh();
    expect($company->city)->toBe('Bengaluru');

    $this->post($admin.'/companies/'.$company->public_id.'/status', [
        'request_key' => (string) Str::uuid(),
        'form' => 'company-status',
        'revision' => $company->revision,
        'status' => 'suspended',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/companies/'.DB::table('tenants')->where('id', $company->id)->value('url_reference'));
    expect($company->fresh()->status)->toBe('suspended');

    $company->refresh();
    $this->post($admin.'/companies/'.$company->public_id.'/status', [
        'request_key' => (string) Str::uuid(),
        'form' => 'company-status',
        'revision' => $company->revision,
        'status' => 'active',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/companies/'.DB::table('tenants')->where('id', $company->id)->value('url_reference'));
    expect($company->fresh()->status)->toBe('active');

    // Member role update via inline admin password
    $memberUser = User::factory()->create(['status' => 'active']);
    $memberPublicId = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $memberPublicId,
        'tenant_id' => $company->id,
        'user_id' => $memberUser->id,
        'role' => 'sales',
        'status' => 'active',
    ]);
    $company->refresh();
    $this->patch($admin.'/companies/'.$company->public_id.'/members/'.$memberPublicId, [
        'request_key' => (string) Str::uuid(),
        'form' => 'membership-edit',
        'revision' => $company->revision,
        'role' => 'estimator',
        'status' => 'active',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/companies/'.DB::table('tenants')->where('id', $company->id)->value('url_reference'));
    $this->assertDatabaseHas('memberships', ['public_id' => $memberPublicId, 'role' => 'estimator']);

    // 3. SUBSCRIPTIONS — KPIs, search by plan name, start trial for unsubscribed company, suspend/resume via FriendlyUrl
    $secondCompany = Tenant::create([
        'name' => 'Verdant Spaces E2E',
        'slug' => 'verdant-e2e-'.strtolower(Str::random(6)),
        'status' => 'active',
    ]);

    $this->travel(6)->minutes();
    $this->get($admin.'/subscriptions?search='.rawurlencode('Atelier Studio Elite'))
        ->assertOk()
        ->assertSee('Total subscriptions')
        ->assertSee('Active trials')
        ->assertSee('Aura Design House E2E')
        ->assertSee('name="admin_password"', false);

    $this->from($admin.'/subscriptions')->post($admin.'/subscriptions', [
        'request_key' => (string) Str::uuid(),
        'form' => 'start-trial',
        'tenant' => $secondCompany->public_id,
        'plan' => $plan->public_id,
        'cycle' => 'annual',
        'assignment' => 'trial',
        'trial_days' => 14,
        'grace_days' => 7,
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/subscriptions');

    $sub = DB::table('tenant_subscriptions')->where('tenant_id', $secondCompany->id)->firstOrFail();

    // Suspend & resume subscription via inline admin password after timeout
    $this->travel(6)->minutes();
    $this->from($admin.'/subscriptions')->post($admin.'/subscriptions/'.$sub->public_id.'/status', [
        'request_key' => (string) Str::uuid(),
        'form' => 'subscription-action',
        'revision' => $sub->revision,
        'action' => 'suspend',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/subscriptions');
    expect(DB::table('tenant_subscriptions')->where('id', $sub->id)->value('status'))->toBe('suspended');

    $sub = DB::table('tenant_subscriptions')->where('id', $sub->id)->firstOrFail();
    $this->post($admin.'/subscriptions/'.$sub->public_id.'/status', [
        'request_key' => (string) Str::uuid(),
        'form' => 'subscription-action',
        'revision' => $sub->revision,
        'action' => 'resume',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/subscriptions');
    expect(DB::table('tenant_subscriptions')->where('id', $sub->id)->value('status'))->toBe('trial');

    // Archive plan cleanly via inline password
    $plan->refresh();
    $this->post($admin.'/plans/'.$plan->public_id.'/archive', [
        'request_key' => (string) Str::uuid(),
        'form' => 'archive-plan',
        'revision' => $plan->revision,
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/plans/'.$plan->public_id);
    expect($plan->fresh()->status->value)->toBe('archived');

    // The confirmation page is available directly. Protected actions can still confirm inline.
    $this->travel(6)->minutes();
    $this->get($admin.'/confirm-access')->assertOk()->assertSeeText('Confirm secure access');
    $this->get($admin.'/companies/'.$company->public_id.'/reveal-access')->assertStatus(405);
    $this->post($admin.'/companies/'.$company->public_id.'/reveal-access', [
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/companies/'.$company->public_id.'?tab=access&reveal=1');
    $this->get($admin.'/companies/export')->assertOk();
    $this->get($admin.'/reports/export')->assertOk();
    $this->get($admin.'/invoices/export')->assertOk();
    $this->get($admin.'/audit/export')->assertOk();
    // The password was confirmed a moment ago for the reveal, so signing out everywhere goes through and ends this session too.
    $this->from($admin.'/security')->delete($admin.'/security/sessions')->assertRedirect($admin.'/login');

    $this->travelBack();
});

test('Plans & pricing supports Add, Full Edit with instant publish, safe Delete for unused plans, and blocks Delete when linked to subscriptions', function () {
    $actor = PlatformUser::factory()->create([
        'role' => 'owner',
        'password' => 'acceptance-test-passphrase',
    ]);
    $this->withCredentials();
    $this->signIntoPanel($actor);

    $admin = 'http://admin.atelier.test';
    $code = 'delete-me-'.strtolower(Str::random(6));

    // 1. Add plan
    $this->post($admin.'/plans', [
        'request_key' => (string) Str::uuid(),
        'form' => 'create-plan',
        'name' => 'Draft Starter Plan',
        'code' => $code,
        'description' => 'Initial draft',
        'currency' => 'INR',
        'monthly_price' => '299.00',
        'annual_price' => '1499.00',
        'seat_limit' => 2,
        'project_limit' => 10,
        'storage_limit_gb' => '5',
        'meta_integration' => '0',
    ])->assertRedirect();

    $plan = Plan::query()->where('code', $code)->firstOrFail();

    // Verify Edit & Delete triggers appear right on /plans index and plan detail
    $this->get($admin.'/plans')
        ->assertOk()
        ->assertSee('Draft Starter Plan')
        ->assertSee('data-dialog-open="quick-edit-plan"', false)
        ->assertSee('data-dialog-open="quick-delete-plan"', false);

    $this->get($admin.'/plans/'.$plan->public_id)
        ->assertOk()
        ->assertSee('Edit plan')
        ->assertSee('Delete plan');

    // 2. Full Edit + instant publish after 6-min timeout using inline admin password (no MFA)
    $this->travel(6)->minutes();
    $this->patch($admin.'/plans/'.$plan->public_id, [
        'request_key' => (string) Str::uuid(),
        'form' => 'quick-edit-plan',
        'revision' => $plan->revision,
        'name' => 'Updated Studio Tier',
        'description' => 'Updated description & pricing',
        'currency' => 'INR',
        'monthly_price' => '499.00',
        'annual_price' => '4990.00',
        'seat_limit' => 5,
        'project_limit' => 25,
        'storage_limit_gb' => '10',
        'meta_integration' => '1',
        'publish_now' => '1',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/plans/'.$plan->public_id);

    $plan->refresh()->load('publishedVersion');
    expect($plan->name)->toBe('Updated Studio Tier')
        ->and($plan->status->value)->toBe('published')
        ->and($plan->publishedVersion->monthly_amount_minor)->toBe(49900)
        ->and($plan->publishedVersion->seat_limit)->toBe(5)
        ->and($plan->publishedVersion->meta_integration)->toBeTrue();

    // 3. Delete unused plan cleanly via inline admin password (even after 6-min timeout)
    $this->travel(6)->minutes();
    $planId = $plan->id;
    $planPublicId = $plan->public_id;
    $this->delete($admin.'/plans/'.$planPublicId, [
        'request_key' => (string) Str::uuid(),
        'form' => 'quick-delete-plan',
        'revision' => $plan->revision,
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/plans');

    $this->assertDatabaseMissing('plans', ['id' => $planId]);
    $this->assertDatabaseMissing('plan_versions', ['plan_id' => $planId]);
    $this->assertDatabaseHas('platform_audit_events', ['action' => 'plan.deleted', 'subject' => $code]);

    // 4. Plan linked to a company subscription is protected from deletion (409 PlanConflict)
    $usedCode = 'linked-plan-'.strtolower(Str::random(6));
    $this->post($admin.'/plans', [
        'request_key' => (string) Str::uuid(),
        'form' => 'create-plan',
        'name' => 'Active Subscribed Plan',
        'code' => $usedCode,
        'currency' => 'INR',
        'monthly_price' => '999.00',
        'annual_price' => '9990.00',
        'seat_limit' => 5,
        'project_limit' => 20,
        'storage_limit_gb' => '10',
    ])->assertRedirect();
    $usedPlan = Plan::query()->where('code', $usedCode)->with('latestVersion')->firstOrFail();
    $this->post($admin.'/plans/'.$usedPlan->public_id.'/publish', [
        'request_key' => (string) Str::uuid(),
        'revision' => $usedPlan->revision,
        'version' => $usedPlan->latestVersion->public_id,
    ])->assertRedirect();

    $tenant = Tenant::create(['name' => 'Linked Studio', 'slug' => 'linked-'.strtolower(Str::random(6)), 'status' => 'active']);
    $this->post($admin.'/subscriptions', [
        'request_key' => (string) Str::uuid(),
        'tenant' => $tenant->public_id,
        'plan' => $usedPlan->public_id,
        'cycle' => 'monthly',
        'trial_days' => 14,
    ])->assertRedirect();

    $usedPlan->refresh();
    $this->deleteJson($admin.'/api/v1/platform/plans/'.$usedPlan->public_id, [
        'request_key' => (string) Str::uuid(),
        'revision' => $usedPlan->revision,
    ])->assertConflict();
    $this->assertDatabaseHas('plans', ['id' => $usedPlan->id]);

    $this->travelBack();
});

test('Subscriptions, Company detail, and SaaS Invoices render readable IDs, unescaped headings, friendly company filter, and A4 PDF', function () {
    $actor = PlatformUser::factory()->create([
        'role' => 'owner',
        'password' => 'acceptance-test-passphrase',
    ]);
    $this->withCredentials();
    $this->signIntoPanel($actor);

    $admin = 'http://admin.atelier.test';
    $code = 'inv-pdf-'.strtolower(Str::random(6));
    $this->post($admin.'/plans', [
        'request_key' => (string) Str::uuid(),
        'name' => 'PDF Verified Plan',
        'code' => $code,
        'currency' => 'INR',
        'monthly_price' => '1200.00',
        'annual_price' => '12000.00',
        'seat_limit' => 5,
        'project_limit' => 20,
        'storage_limit_gb' => '10',
    ])->assertRedirect();
    $plan = Plan::query()->where('code', $code)->with('latestVersion')->firstOrFail();
    $this->post($admin.'/plans/'.$plan->public_id.'/publish', [
        'request_key' => (string) Str::uuid(),
        'revision' => $plan->revision,
        'version' => $plan->latestVersion->public_id,
    ])->assertRedirect();
    $plan->refresh();

    $tenant = Tenant::create([
        'name' => 'Kaveri Interiors Studio',
        'slug' => 'kaveri-'.strtolower(Str::random(6)),
        'status' => 'active',
        'contact_name' => 'Rohan Kaveri',
        'contact_email' => 'rohan@kaveri.test',
        'city' => 'Pune',
    ]);
    $this->post($admin.'/subscriptions', [
        'request_key' => (string) Str::uuid(),
        'tenant' => $tenant->public_id,
        'plan' => $plan->public_id,
        'cycle' => 'monthly',
        'trial_days' => 14,
    ])->assertRedirect();

    $sub = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->firstOrFail();
    $friendlyCompany = FriendlyUrl::id($tenant->public_id, $tenant->name);
    $companyCode = ReadableId::company($tenant->public_id);

    // 1. Subscriptions table hides raw 26-char ULID and uses clean non-underlined links
    $this->get($admin.'/subscriptions?search=Kaveri')
        ->assertOk()
        ->assertSee('Kaveri Interiors Studio')
        ->assertSee('table-link-clean', false)
        ->assertDontSee('>'.$sub->public_id.'<', false);

    // 2. Company detail shows readable CMP- code, GB storage (not GiB), and properly escaped "Workspace & limits"
    $this->get($admin.'/companies/'.$friendlyCompany)
        ->assertOk()
        ->assertSee($companyCode)
        ->assertSee('Workspace &amp; limits', false)
        ->assertDontSee('Workspace &amp;amp; limits', false)
        ->assertSee('0 MB / 10 GB')
        ->assertDontSee('GiB');

    // 3. SaaS Invoice supports friendly ?company= filter, readable INV-YYYY-NNNN naming, and real PDF/print output
    $invNumber = 'ABQ-MN-'.(string) Str::ulid();
    $invId = DB::table('saas_invoices')->insertGetId([
        'number' => $invNumber,
        'tenant_id' => $tenant->id,
        'plan_version_id' => $plan->published_version_id,
        'company_name' => $tenant->name,
        'plan_name' => $plan->name,
        'source' => 'manual',
        'source_id' => 987654321,
        'channel' => 'upi',
        'cycle' => 'monthly',
        'amount_minor' => 120000,
        'currency' => 'INR',
        'issued_at' => now(),
    ]);
    $readableInv = ReadableId::invoice($invNumber, now(), $invId);

    $this->get($admin.'/invoices?company='.$friendlyCompany)
        ->assertOk()
        ->assertSee('Showing invoices for')
        ->assertSee('Kaveri Interiors Studio')
        ->assertSee($readableInv)
        ->assertSee('PDF');

    $this->get($admin.'/invoices/'.$invNumber)
        ->assertOk()
        ->assertSee('Subscription invoice')
        ->assertSee($readableInv)
        ->assertSee($invNumber)
        ->assertSee('Download PDF')
        ->assertSee('Print / Save PDF');

    $pdfRes = $this->get($admin.'/invoices/'.$invNumber.'/pdf')->assertOk();
    $contentType = (string) $pdfRes->headers->get('Content-Type');
    if (str_contains($contentType, 'application/pdf')) {
        expect(str_starts_with($pdfRes->getContent(), '%PDF-'))->toBeTrue();
    } else {
        $pdfRes->assertSee($readableInv)->assertSee('Kaveri Interiors Studio');
    }
});

test('Billing & Finance pages (Payments, Manual payments, Finance reports) render upgraded KPIs, readable IDs, review drawer, presets, and isolated sidebar active states', function () {
    $maker = PlatformUser::factory()->create([
        'role' => 'owner',
        'password' => 'acceptance-test-passphrase',
    ]);
    $reviewer = PlatformUser::factory()->create([
        'role' => 'finance',
        'password' => 'acceptance-test-passphrase',
    ]);

    $this->withCredentials();
    $this->signIntoPanel($maker);

    $admin = 'http://admin.atelier.test';
    $code = 'fin-ui-'.strtolower(Str::random(6));
    $this->post($admin.'/plans', [
        'request_key' => (string) Str::uuid(),
        'name' => 'Studio Finance Pro',
        'code' => $code,
        'currency' => 'INR',
        'monthly_price' => '1500.00',
        'annual_price' => '15000.00',
        'seat_limit' => 8,
        'project_limit' => 40,
        'storage_limit_gb' => '15',
    ])->assertRedirect();

    $plan = Plan::query()->where('code', $code)->with('latestVersion')->firstOrFail();
    $this->post($admin.'/plans/'.$plan->public_id.'/publish', [
        'request_key' => (string) Str::uuid(),
        'revision' => $plan->revision,
        'version' => $plan->latestVersion->public_id,
    ])->assertRedirect();
    $plan->refresh();

    $tenant = Tenant::create([
        'name' => 'Deccan Atelier Spaces',
        'slug' => 'deccan-'.strtolower(Str::random(6)),
        'status' => 'active',
        'contact_name' => 'Ananya Rao',
        'contact_email' => 'ananya@deccan.test',
        'city' => 'Hyderabad',
    ]);
    $this->post($admin.'/subscriptions', [
        'request_key' => (string) Str::uuid(),
        'tenant' => $tenant->public_id,
        'plan' => $plan->public_id,
        'cycle' => 'monthly',
        'trial_days' => 14,
    ])->assertRedirect();

    // Record a pending manual cash payment as maker
    $this->post($admin.'/payments/manual', [
        'company' => $tenant->public_id,
        'method' => 'cash',
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect($admin.'/payments/manual');

    $manualPayment = DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)->firstOrFail();
    $readablePayment = ReadableId::payment($manualPayment->public_id);

    // Insert a settled invoice for /payments & /reports checks
    $invNumber = 'ABQ-MN-'.(string) Str::ulid();
    $invId = DB::table('saas_invoices')->insertGetId([
        'number' => $invNumber,
        'tenant_id' => $tenant->id,
        'plan_version_id' => $plan->published_version_id,
        'company_name' => $tenant->name,
        'plan_name' => $plan->name,
        'source' => 'manual',
        'source_id' => 987654322,
        'channel' => 'cash',
        'cycle' => 'monthly',
        'amount_minor' => 150000,
        'currency' => 'INR',
        'issued_at' => now(),
    ]);
    $readableInv = ReadableId::invoice($invNumber, now(), $invId);

    // 1. /payments — KPIs, readable INV-YYYY-NNNN, PDF button, and ONLY Payments active in sidebar
    $paymentsPage = $this->get($admin.'/payments')->assertOk();
    $paymentsPage
        ->assertSee('Settled payments')
        ->assertSee('Total received')
        ->assertSee('Approved refunds')
        ->assertSee('Net collections')
        ->assertSee($readableInv)
        ->assertSee($invNumber)
        ->assertSee('Deccan Atelier Spaces')
        ->assertSee('PDF');

    $paymentsHtml = $paymentsPage->getContent();
    expect($paymentsHtml)->toMatch('/href="[^"]*\/payments"\s+aria-current="page"/');
    expect($paymentsHtml)->not->toMatch('/href="[^"]*\/payments\/manual"\s+aria-current="page"/');

    // 2. /payments/manual as second reviewer — KPIs, review drawer trigger, clean Razorpay empty state, ONLY Manual payments active
    $this->signIntoPanel($reviewer);
    $manualPage = $this->get($admin.'/payments/manual')->assertOk();
    $manualPage
        ->assertSee('Manual records')
        ->assertSee('Pending review')
        ->assertSee('Approved collections')
        ->assertSee($readablePayment)
        ->assertSee('data-dialog-open="manual-payment-review-drawer"', false)
        ->assertSee('manual-payment-review-drawer', false)
        ->assertSee('Razorpay payments')
        ->assertSee('No verified Razorpay payments.');

    $manualHtml = $manualPage->getContent();
    expect($manualHtml)->toMatch('/href="[^"]*\/payments\/manual"\s+aria-current="page"/');
    expect($manualHtml)->not->toMatch('/href="[^"]*\/payments"\s+aria-current="page"/');

    // 3. /reports — KPIs, quick range presets, timezone datalist, Reset + Apply filters, readable INV-YYYY-NNNN & PDF link
    $reportsPage = $this->get($admin.'/reports')->assertOk();
    $reportsPage
        ->assertSee('Payments received')
        ->assertSee('Approved refunds')
        ->assertSee('Net collections')
        ->assertSee('Outstanding')
        ->assertSee('Last 7 days')
        ->assertSee('Last 30 days')
        ->assertSee('This month')
        ->assertSee('This quarter')
        ->assertSee('fr-timezone-list', false)
        ->assertSee('Reset')
        ->assertSee('Apply filters')
        ->assertSee($readableInv)
        ->assertSee($invNumber);
});

test('a plan can be deleted whatever the length of its code, and the audit log keeps the code', function (int $length) {
    $this->withCredentials();
    $this->signIntoPanel(PlatformUser::factory()->create(['role' => 'owner', 'password' => 'acceptance-test-passphrase']));
    $admin = 'http://admin.atelier.test';
    $code = 'p'.strtolower(Str::random($length - 1));
    $this->post($admin.'/plans', [
        'request_key' => (string) Str::uuid(), 'form' => 'create-plan', 'name' => 'Plan to delete', 'code' => $code, 'description' => 'Unused', 'currency' => 'INR', 'monthly_price' => '299.00', 'annual_price' => '1499.00',
        'seat_limit' => 2, 'project_limit' => 10, 'storage_limit_gb' => '5', 'meta_integration' => '0',
    ])->assertRedirect()->assertSessionHasNoErrors();
    $plan = Plan::query()->where('code', $code)->firstOrFail();

    $this->delete($admin.'/plans/'.$plan->public_id, [
        'request_key' => (string) Str::uuid(), 'form' => 'quick-delete-plan', 'revision' => $plan->revision, 'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($admin.'/plans');

    $this->assertDatabaseMissing('plans', ['id' => $plan->id]);
    $event = DB::table('platform_audit_events')->where('action', 'plan.deleted')->orderByDesc('id')->first();
    expect($event->subject)->toBe($length <= 26 ? $code : $plan->public_id)
        ->and(json_decode($event->changes, true)['code'])->toBe($code);
    $this->get($admin.'/audit')->assertOk()->assertSee('Plan deleted')->assertSee($code);
})->with(['short' => 3, 'exactly what the log holds' => 26, 'one more' => 27, 'the longest allowed' => 48]);
