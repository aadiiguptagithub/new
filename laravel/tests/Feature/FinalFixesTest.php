<?php

use App\Domain\Billing\ProRenewal;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\QuotationDelivery;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('paid plan grace days come from the SaaS admin setting and fall back to 7', function () {
    ['actor' => $admin] = $this->entitlementFixture();
    DB::table('platform_settings')->where('section', 'general')->delete();
    expect(ProRenewal::graceDays())->toBe(7);

    $this->signIntoPanel($admin);
    $url = 'http://admin.atelier.test/settings/general';
    $this->from($url)->patch($url, [
        'request_key' => (string) Str::uuid(),
        'revision' => 0,
        'support_email' => 'desk@atelier.test',
        'display_timezone' => 'Asia/Kolkata',
        'default_currency' => 'INR',
        'default_trial_days' => 14,
        'default_grace_days' => 12,
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($url);

    expect(ProRenewal::graceDays())->toBe(12);
    $this->get($url)->assertOk()->assertSee('Every paid plan gets these grace days after its period ends.');
});

test('a plan marked BOQ as PDF only cannot create or send a client web link', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    app(TenantContext::class)->set($fixture['tenant']->id);
    $revision = (int) DB::table('boq_templates')->where('public_id', $state['scope']['document'])->value('revision');
    $version = app(BoqWorkspace::class)->mutate($fixture['user'], $state['scope']['document'], 'snapshot', [
        'revision' => $revision, 'request_key' => (string) Str::uuid(),
    ])['version'];
    $quote = app(BoqQuotations::class)->create($fixture['user'], $version, ['request_key' => (string) Str::uuid()]);
    $row = app(BoqQuotations::class)->find($quote['quotation']);
    $delivery = app(QuotationDelivery::class);

    expect(IntegrationPlan::pdfOnly($fixture['tenant']->id))->toBeFalse();
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['boq_pdf_only' => true]);
    expect(IntegrationPlan::pdfOnly($fixture['tenant']->id))->toBeTrue();

    expect(fn () => $delivery->request($fixture['user'], $quote['quotation'], 'link', ['request_key' => (string) Str::uuid(), 'revision' => (int) $row->revision]))
        ->toThrow(PlanConflict::class, 'PDF only');
    foreach (['both', 'weblink'] as $include) {
        expect(fn () => $delivery->shareDirect($fixture['user'], $quote['quotation'], ['channel' => 'email', 'include' => $include, 'recipient_email' => 'client@example.test']))
            ->toThrow(PlanConflict::class, 'PDF only');
    }
    expect(fn () => $delivery->ensureActiveWebLink($fixture['user'], $quote['quotation']))->toThrow(PlanConflict::class, 'PDF only');
    expect(DB::table('boq_quotation_deliveries')->where('quotation_id', $row->id)->count())->toBe(0)
        ->and(app(BoqQuotations::class)->find($quote['quotation'])->status)->toBe('draft');
    app(TenantContext::class)->clear();

    $this->signIntoPanel($fixture['user']);
    $this->get('http://app.atelier.test/quotations/'.$quote['quotation'])
        ->assertOk()
        ->assertSee('Your current plan sends quotations as a PDF only.')
        ->assertSee('PDF attachment only')
        ->assertDontSee('Web link only')
        ->assertDontSee('Create &amp; Enable Web Link', false);

    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['boq_pdf_only' => false]);
    $this->get('http://app.atelier.test/quotations/'.$quote['quotation'])
        ->assertOk()
        ->assertSee('Web link only')
        ->assertSee('Create &amp; Enable Web Link', false);
});

test('a site visit cannot be booked when the plan does not include Site Visits', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $api = 'http://app.atelier.test/api/v1/leads';
    $lead = $this->postJson($api, ['name' => 'Visit gate lead', 'phone' => '+919876500011', 'source' => 'manual', 'request_key' => (string) Str::uuid()])
        ->assertCreated()->json('data.id');
    $visit = ['kind' => 'site_visit', 'starts_at' => now()->addDays(2)->format('Y-m-d\TH:i'), 'location' => 'North entrance',
        'assignee' => DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->value('public_id')];

    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['site_visit' => false]);
    $this->postJson($api.'/'.$lead.'/tasks', $visit + ['request_key' => (string) Str::uuid()])
        ->assertForbidden()->assertJsonPath('code', 'ENTITLEMENT_DENIED');
    expect(DB::table('lead_tasks')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(0);

    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['site_visit' => true]);
    $this->postJson($api.'/'.$lead.'/tasks', $visit + ['request_key' => (string) Str::uuid()])->assertCreated();
});

test('the audit log shows plain labels and opens each event in a details drawer', function () {
    ['actor' => $admin, 'tenant' => $tenant] = $this->entitlementFixture();
    $this->signIntoPanel($admin);
    DB::table('platform_audit_events')->delete();
    app(RecordPlatformAudit::class)->handle($admin->id, 'company.suspended', $tenant->public_id, tenant: $tenant->id, changes: ['reason' => 'Payment overdue']);

    $this->get('http://admin.atelier.test/audit')
        ->assertOk()
        ->assertSee('What happened')
        ->assertSee('Company suspended')
        ->assertSee('View details (1)')
        ->assertSee('Payment overdue')
        ->assertSee('data-dialog-open="audit-event-0"', false)
        ->assertSee('id="audit-event-0"', false)
        ->assertSee('What changed')
        ->assertSee($tenant->name);
});

test('company delete asks for the password even when the SaaS password check is switched off', function () {
    $owner = PlatformUser::factory()->create(['role' => 'owner', 'password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($owner);
    $settings = 'http://admin.atelier.test/settings/captcha';
    $this->patch($settings, ['request_key' => (string) Str::uuid(), 'revision' => 0, 'captcha_provider' => 'disabled', 'require_platform_password' => 0])
        ->assertRedirect($settings);
    $tenant = Tenant::create(['name' => 'Password gate studio', 'slug' => 'password-gate-'.Str::lower((string) Str::ulid())]);
    $company = 'http://admin.atelier.test/companies/'.$tenant->public_id;
    $this->travel(6)->minutes();
    $this->withCredentials();

    // An everyday change goes through without the password while the check is off.
    $this->postJson($company.'/status', ['request_key' => (string) Str::uuid(), 'revision' => $tenant->fresh()->revision, 'status' => 'suspended'])->assertOk();

    // Deleting cannot be taken back: it still needs the password.
    $delete = fn (array $extra) => $this->deleteJson($company, ['request_key' => (string) Str::uuid(), 'revision' => $tenant->fresh()->revision] + $extra);
    $delete([])->assertForbidden()->assertJsonPath('message', 'Recent password confirmation required.');
    $this->assertDatabaseHas('tenants', ['id' => $tenant->id]);
    $delete(['admin_password' => 'wrong-password-entirely'])->assertUnprocessable();
    $this->assertDatabaseHas('tenants', ['id' => $tenant->id]);
    $delete(['admin_password' => 'acceptance-test-passphrase'])->assertSuccessful();
    $this->assertDatabaseMissing('tenants', ['id' => $tenant->id]);

    $this->get('http://admin.atelier.test/plans')->assertOk()->assertSee('quick-delete-plan-admin-password', false);
});

test('only the SaaS owner can suspend a company; operations staff can still reactivate it', function () {
    $tenant = Tenant::create(['name' => 'Suspend gate studio', 'slug' => 'suspend-gate-'.Str::lower((string) Str::ulid())]);
    $url = 'http://admin.atelier.test/companies/'.$tenant->public_id;
    $status = fn (string $to) => $this->postJson($url.'/status', ['request_key' => (string) Str::uuid(), 'revision' => $tenant->fresh()->revision, 'status' => $to]);
    $this->withCredentials();

    $operations = PlatformUser::factory()->create(['role' => 'operations', 'password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($operations);
    $status('suspended')->assertForbidden();
    expect($tenant->fresh()->status)->toBe('active');
    $this->get($url)->assertOk()->assertDontSee('Suspend company');

    $owner = PlatformUser::factory()->create(['role' => 'owner', 'password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($owner);
    $this->get($url)->assertOk()->assertSee('Suspend company');
    $status('suspended')->assertOk();
    expect($tenant->fresh()->status)->toBe('suspended');

    $this->signIntoPanel($operations);
    $this->get($url)->assertOk()->assertSee('Reactivate company');
    $status('active')->assertOk();
    expect($tenant->fresh()->status)->toBe('active');
});

test('a plan with a BOQ limit is not shown as unlimited', function () {
    expect(PlanVersion::boqAllowanceLabel((object) ['boq_limit' => 0, 'boq_pdf_only' => false]))->toBe('Yes')
        ->and(PlanVersion::boqAllowanceLabel((object) ['boq_limit' => 0, 'boq_pdf_only' => true]))->toBe('PDF')
        ->and(PlanVersion::boqAllowanceLabel((object) ['boq_limit' => 10, 'boq_pdf_only' => false]))->toBe('No · up to 10')
        ->and(PlanVersion::boqAllowanceLabel((object) ['boq_limit' => 10, 'boq_pdf_only' => true]))->toBe('No · up to 10 (PDF)');
});

test('a view is found under the same real path the warm view cache was built from', function () {
    $path = app('view.finder')->find('errors.404');

    expect($path)->toBe(realpath($path));
    if (DIRECTORY_SEPARATOR === '\\') {
        expect($path)->not->toContain('/');
    }
});
