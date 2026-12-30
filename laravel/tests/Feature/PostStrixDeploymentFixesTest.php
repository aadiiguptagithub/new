<?php

use App\Domain\Boq\BoqAccess;
use App\Domain\Boq\BoqCalculations;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Entitlements\Actions\ManagePlanCatalogue;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class);

test('widget tolerates legacy http origins on show and accepts browser same-origin null Origin on submit', function () {
    $fixture = $this->entitlementFixture();
    app(TenantContext::class)->set($fixture['tenant']->id);
    $form = app(LeadForms::class)->publish([
        'kind' => 'lead',
        'title' => 'Hosted Enquiry',
        'theme' => 'light',
        'origins' => ['http://localhost:8000'],
        'fields' => [['key' => 'city', 'label' => 'City', 'type' => 'text', 'required' => false, 'options' => []]],
    ]);
    app(TenantContext::class)->clear();

    $this->get('http://forms.atelier.test/widget/'.$form->public_id)
        ->assertOk()
        ->assertSee('Hosted Enquiry');

    $this->withHeaders([
        'Origin' => 'null',
        'Sec-Fetch-Site' => 'same-origin',
    ])->post('http://forms.atelier.test/widget/'.$form->public_id, [
        'request_key' => (string) Str::uuid(),
        'name' => 'Priya Sharma',
        'phone' => '+919876543210',
        'consent' => '1',
    ])->assertRedirect('http://forms.atelier.test/widget/'.$form->public_id.'?submitted=1');
});

test('lead archive and restore honor return_to list and only leads without boq can be deleted', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $this->signIntoPanel($fixture['user']);

    app(TenantContext::class)->set($fixture['tenant']->id);
    $plainLead = app(LeadDirectory::class)->record(
        ['name' => 'Deletable Lead', 'source' => 'manual', 'phone' => '+919911001100'],
        'manual:'.Str::uuid(),
        $fixture['user']->id
    );
    app(TenantContext::class)->clear();

    $boqBundle = BoqWorkspaceFixture::make($fixture);
    $boqLead = $boqBundle['lead'];

    $this->patch('http://app.atelier.test/leads/'.$plainLead->public_id.'/archive', ['return_to' => 'leads'])
        ->assertRedirect('http://app.atelier.test/leads');

    $this->patch('http://app.atelier.test/leads/'.$plainLead->public_id.'/restore', ['return_to' => 'archive'])
        ->assertRedirect('http://app.atelier.test/archive');

    $this->deleteJson('http://app.atelier.test/leads/'.$boqLead->public_id)
        ->assertStatus(409);

    $this->delete('http://app.atelier.test/leads/'.$plainLead->public_id, ['return_to' => 'leads'])
        ->assertRedirect('http://app.atelier.test/leads');

    expect(DB::table('leads')->where('public_id', $plainLead->public_id)->exists())->toBeFalse();
    expect(DB::table('leads')->where('public_id', $boqLead->public_id)->exists())->toBeTrue();
});

test('plan boq_limit and quotation_limit can be managed by platform and enforced in workspace', function () {
    $fixture = $this->entitlementFixture();
    $admin = $fixture['actor'];
    $plan = Plan::query()->findOrFail($fixture['plan']->id);

    app(ManagePlanCatalogue::class)->update($admin, $plan, [
        'name' => $plan->name,
        'description' => 'Limited test plan',
        'currency' => 'INR',
        'monthly_price' => '0.00',
        'annual_price' => '0.00',
        'seat_limit' => 2,
        'project_limit' => 3,
        'boq_limit' => 1,
        'quotation_limit' => 1,
        'storage_limit_bytes' => 1000000000,
        'meta_integration' => false,
        'publish_now' => true,
        'revision' => $plan->revision,
        'request_key' => (string) Str::uuid(),
    ]);

    DB::table('tenant_subscriptions')
        ->where('tenant_id', $fixture['tenant']->id)
        ->update(['plan_version_id' => $plan->fresh()->published_version_id]);

    $boqBundle = BoqWorkspaceFixture::make($fixture);
    app(TenantContext::class)->set($fixture['tenant']->id);
    $extraLead = app(LeadDirectory::class)->record(
        ['name' => 'Second Lead', 'source' => 'manual', 'phone' => '+919922002200'],
        'manual:'.Str::uuid(),
        $fixture['user']->id
    );
    BoqWorkspaceFixture::boqOn($extraLead->public_id);

    expect(fn () => app(BoqWorkspace::class)->create($fixture['user'], $extraLead->public_id, [
        'name' => 'Blocked Second BOQ',
        'request_key' => (string) Str::uuid(),
    ]))->toThrow(ValidationException::class);

    $savedVersion = app(BoqWorkspace::class)->mutate($fixture['user'], $boqBundle['scope']['document'], 'snapshot', [
        'request_key' => (string) Str::uuid(),
        'revision' => (int) DB::table('boq_templates')->where('public_id', $boqBundle['scope']['document'])->value('revision'),
    ]);
    app(BoqQuotations::class)->create($fixture['user'], $savedVersion['version'], [
        'request_key' => (string) Str::uuid(),
        'template' => 'minimal',
    ]);

    // The plan counts one quotation per BOQ: a revised version of the same BOQ is not a second one.
    app(BoqQuotations::class)->create($fixture['user'], $savedVersion['version'], [
        'request_key' => (string) Str::uuid(),
        'template' => 'minimal',
    ]);
    expect(DB::table('boq_quotations')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(2)
        ->and(BoqAccess::quotationsUsed($fixture['tenant']->id))->toBe(1);

    // A quotation for a second BOQ is the second one, and the plan allows one.
    DB::table('plan_versions')->where('id', $plan->fresh()->published_version_id)->update(['boq_limit' => 2]);
    $templates = app(BoqTemplateService::class);
    $second = $templates->mutate('create', ['name' => 'Second BOQ', 'kind' => 'scope', 'type' => 'project', 'lead' => $extraLead->public_id, 'request_key' => (string) Str::uuid()]);
    $room = $templates->mutate('group', ['name' => 'Kitchen', 'type' => 'room', 'revision' => 1, 'request_key' => (string) Str::uuid()], $second['document']);
    $rate = BoqCatalogueItem::query()->where('code', 'WORK')->firstOrFail()->currentVersion->public_id;
    $line = $templates->mutate('line', ['group' => $room['group'], 'catalogue_version' => $rate, 'quantity' => '10', 'revision' => 2, 'request_key' => (string) Str::uuid()], $second['document']);
    app(BoqCalculations::class)->save($fixture['user'], $second['document'], $line['line'], ['request_key' => (string) Str::uuid(), 'revision' => 3,
        'method' => 'manual', 'rows' => [['Q' => '10']], 'waste_percent' => '0', 'markup_percent' => '0', 'discount_percent' => '0', 'tax_percent' => '18']);
    $secondVersion = app(BoqWorkspace::class)->mutate($fixture['user'], $second['document'], 'snapshot', ['request_key' => (string) Str::uuid(), 'revision' => 4]);
    expect(fn () => app(BoqQuotations::class)->create($fixture['user'], $secondVersion['version'], [
        'request_key' => (string) Str::uuid(),
        'template' => 'minimal',
    ]))->toThrow(ValidationException::class);
    expect(BoqAccess::quotationsUsed($fixture['tenant']->id))->toBe(1);

    app(TenantContext::class)->clear();
});

test('team member html form handles seat limit gracefully and initial_password activates new coworker', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $admin = $fixture['actor'];
    $plan = Plan::query()->findOrFail($fixture['plan']->id);

    app(ManagePlanCatalogue::class)->update($admin, $plan, [
        'name' => $plan->name,
        'description' => 'Two seat test plan',
        'currency' => 'INR',
        'monthly_price' => '0.00',
        'annual_price' => '0.00',
        'seat_limit' => 2,
        'project_limit' => 3,
        'boq_limit' => 0,
        'quotation_limit' => 0,
        'storage_limit_bytes' => 1000000000,
        'meta_integration' => false,
        'publish_now' => true,
        'revision' => $plan->revision,
        'request_key' => (string) Str::uuid(),
    ]);

    DB::table('tenant_subscriptions')
        ->where('tenant_id', $fixture['tenant']->id)
        ->update(['plan_version_id' => $plan->fresh()->published_version_id]);

    $this->signIntoPanel($fixture['user']);

    $this->post('http://app.atelier.test/team/members', [
        'name' => 'Direct Password Staff',
        'email' => 'direct.staff@example.test',
        'role_choice' => 'sales',
        'initial_password' => 'Studio-Secret-2026!',
    ])->assertRedirect('http://app.atelier.test/settings/team-and-roles');

    $staff = User::query()->where('normalized_email', 'direct.staff@example.test')->firstOrFail();
    expect($staff->email_verified_at)->not->toBeNull();
    expect(Hash::check('Studio-Secret-2026!', (string) $staff->password))->toBeTrue();

    // 3rd member exceeds 2-seat limit -> clean redirect with error on browser form, 403 JSON on API
    $this->followingRedirects()->post('http://app.atelier.test/team/members', [
        'name' => 'Third Seat',
        'email' => 'third.seat@example.test',
        'role_choice' => 'sales',
    ])->assertOk()
        ->assertSee('The subscription seats limit has been reached.');

    $this->postJson('http://app.atelier.test/team/members', [
        'name' => 'Third Seat JSON',
        'email' => 'third.seat.json@example.test',
        'role_choice' => 'sales',
    ])->assertForbidden()->assertJsonPath('code', 'ENTITLEMENT_DENIED');
});

test('widget_limit and meta/google integration gating are enforced from active plan version', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $admin = $fixture['actor'];
    $plan = Plan::query()->findOrFail($fixture['plan']->id);

    app(ManagePlanCatalogue::class)->update($admin, $plan, [
        'name' => $plan->name,
        'description' => 'Free tier check',
        'currency' => 'INR',
        'monthly_price' => '0.00',
        'annual_price' => '0.00',
        'seat_limit' => 3,
        'project_limit' => 3,
        'boq_limit' => 3,
        'quotation_limit' => 10,
        'widget_limit' => 2,
        'storage_limit_bytes' => 250000000,
        'meta_integration' => false,
        'google_integration' => false,
        'publish_now' => true,
        'revision' => $plan->revision,
        'request_key' => (string) Str::uuid(),
    ]);

    DB::table('tenant_subscriptions')
        ->where('tenant_id', $fixture['tenant']->id)
        ->update(['plan_version_id' => $plan->fresh()->published_version_id]);

    app(TenantContext::class)->set($fixture['tenant']->id);
    for ($i = 1; $i <= 2; $i++) {
        app(LeadForms::class)->publish([
            'kind' => 'lead',
            'title' => "Widget {$i}",
            'theme' => 'light',
            'origins' => [],
            'fields' => [['key' => 'city', 'label' => 'City', 'type' => 'text', 'required' => false, 'options' => []]],
        ]);
    }
    expect(fn () => app(LeadForms::class)->publish([
        'kind' => 'lead',
        'title' => 'Widget 3 Blocked',
        'theme' => 'light',
        'origins' => [],
        'fields' => [['key' => 'city', 'label' => 'City', 'type' => 'text', 'required' => false, 'options' => []]],
    ]))->toThrow(ValidationException::class);
    app(TenantContext::class)->clear();

    $this->signIntoPanel($fixture['user']);
    $this->get('http://app.atelier.test/integrations')
        ->assertOk()
        ->assertSee('Website')
        ->assertSee('WordPress')
        ->assertDontSee('Meta Lead Ads')
        ->assertDontSee('Meta Conversions API')
        ->assertDontSee('Google Ads Lead Forms')
        ->assertDontSee('Google Ads Conversions');

    $this->get('http://app.atelier.test/integrations/meta_ads')
        ->assertRedirect('http://app.atelier.test/integrations');

    $this->post('http://app.atelier.test/integrations/meta_ads/save', [
        'name' => 'Blocked Meta',
    ])->assertRedirect('http://app.atelier.test/integrations');

    $this->post('http://app.atelier.test/integrations/google_ads/save', [
        'name' => 'Blocked Google',
    ])->assertRedirect('http://app.atelier.test/integrations');
});

test('platform admin can permanently delete a company with leads, boq, and subscription', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $boqBundle = BoqWorkspaceFixture::make($fixture);
    $tenant = $fixture['tenant']->fresh();
    $admin = $fixture['actor'];

    $this->signIntoPanel($admin);
    $this->deleteJson('http://admin.atelier.test/companies/'.$tenant->public_id, [
        'request_key' => (string) Str::uuid(),
        'revision' => $tenant->revision,
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertOk()->assertJsonPath('deleted', true);

    expect(DB::table('tenants')->where('id', $tenant->id)->exists())->toBeFalse();
    expect(DB::table('leads')->where('id', $boqBundle['lead']->id)->exists())->toBeFalse();
});
