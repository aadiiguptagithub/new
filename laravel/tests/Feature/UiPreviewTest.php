<?php

use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\UiCatalogue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, PlanCatalogue::class);

test('client workspace list keeps the workspace shell and there is no account security page', function () {
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $tenant = Tenant::create(['name' => 'Client shell fixture', 'slug' => 'client-shell-'.Str::lower((string) Str::ulid())]);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => 'owner', 'status' => 'active']);
    $this->withCredentials();
    $this->signIntoPanel($user);
    $response = $this->get('http://app.atelier.test/account/workspaces');
    expect($response->status())->toBe(200, $response->exception?->getMessage() ?? 'Client workspace list');
    $response->assertSee('Studio Access')->assertSee('Client shell fixture')->assertDontSee('Account security')->assertDontSee('Account Security');
    $this->get('http://app.atelier.test/security')->assertNotFound();
    $this->get('http://app.atelier.test/account/security')->assertNotFound();
    $this->delete('http://app.atelier.test/security/sessions')->assertNotFound();
});

test('both authenticated panels route every legacy screen to a live destination', function () {
    $this->planActor();
    foreach (app(UiCatalogue::class)->screens(Panel::Platform) as $screen) {
        $response = $this->get('http://admin.atelier.test/ui/'.$screen['id'])->assertRedirect()->assertHeader('Cache-Control', 'no-store, private');
        expect(parse_url($response->headers->get('Location'), PHP_URL_HOST))->toBe('admin.atelier.test');
        $this->get($response->headers->get('Location'))->assertOk()->assertDontSee('Backend pending');
    }
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $tenant = Tenant::create(['name' => 'UI fixture company', 'slug' => 'ui-'.Str::ulid()]);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => 'owner', 'status' => 'active']);
    $this->signIntoPanel($user);
    foreach (app(UiCatalogue::class)->screens(Panel::Workspace) as $screen) {
        $response = $this->get('http://app.atelier.test/ui/'.$screen['id'])->assertRedirect();
        expect(parse_url($response->headers->get('Location'), PHP_URL_HOST))->toBe('app.atelier.test');
        $this->get($response->headers->get('Location'))->assertOk()->assertDontSee('Backend pending');
    }
    $this->post('http://app.atelier.test/leads/statuses', ['status_name' => 'Awaiting floor plan', 'stage' => 'active', 'from_statuses' => 1])
        ->assertRedirect('http://app.atelier.test/settings/lead-statuses');
    $this->get('http://app.atelier.test/settings/lead-statuses')->assertOk()->assertSee('Awaiting floor plan');
});

test('presentation routes cannot mutate business records or accept untrusted hosts and screen paths', function () {
    $this->getJson('http://admin.atelier.test/ui/companies')->assertUnauthorized();
    $this->get('http://forms.atelier.test/ui/companies')->assertNotFound();
    $this->get('http://untrusted.test/ui/companies')->assertNotFound();
    $this->planActor();
    $before = DB::table('tenants')->count();
    $this->post('http://admin.atelier.test/ui/companies', ['name' => 'Must not save'])->assertStatus(405);
    $this->get('http://admin.atelier.test/ui/unknown-screen')->assertNotFound();
    $this->get('http://admin.atelier.test/ui/companies?tenant_id=123&name=NoWrite')->assertRedirect('http://admin.atelier.test/companies');
    expect(DB::table('tenants')->count())->toBe($before);
    $this->assertDatabaseMissing('tenants', ['name' => 'Must not save']);
});

test('preview role matrix fails closed without granting platform settings or tenant access', function () {
    $this->planActor('support');
    $this->get('http://admin.atelier.test/ui/tickets')->assertRedirect('http://admin.atelier.test/tickets');
    $this->get('http://admin.atelier.test/ui/general')->assertForbidden();
    $this->get('http://admin.atelier.test/ui/companies')->assertForbidden();
    $this->planActor('finance');
    $this->get('http://admin.atelier.test/ui/invoices')->assertRedirect('http://admin.atelier.test/invoices');
    $this->get('http://admin.atelier.test/ui/staff')->assertForbidden();
    $catalogue = app(UiCatalogue::class);
    expect($catalogue->allowed(Panel::Workspace, 'unknown', $catalogue->screens(Panel::Workspace)['dashboard']))->toBeFalse();
    expect($catalogue->allowed(Panel::Platform, 'unknown', $catalogue->screens(Panel::Platform)['dashboard']))->toBeFalse();
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    // An account that belongs to no studio cannot pass the workspace token step, so it is never signed in.
    $this->signIntoPanel($user);
    $this->get('http://app.atelier.test/ui/leads')->assertRedirect('http://app.atelier.test/login');
});

test('platform security navigation and direct routes respect platform role and live policies', function (string $role, string $allowed, string $denied, bool $canReadPlans) {
    $this->planActor($role);
    $base = 'http://admin.atelier.test';
    $link = match ($allowed) {
        'companies', 'invoices', 'tickets' => '/'.$allowed,
        default => '/ui/'.$allowed,
    };
    $deniedLink = match ($denied) {
        'companies', 'invoices' => '/'.$denied,
        'work' => '/renewals',
        default => '/ui/'.$denied,
    };
    $page = $this->get($base.'/security')->assertOk()
        ->assertSee('href="'.$base.$link.'"', false)
        ->assertDontSee('href="'.$base.$deniedLink.'"', false);
    if ($canReadPlans) {
        $page->assertSee('href="'.$base.'/plans"', false)->assertSee('href="'.$base.'/subscriptions"', false);
        $this->get($base.'/plans')->assertOk()->assertDontSee('New plan');
        $this->get($base.'/subscriptions')->assertOk()->assertDontSee('Start company trial');
    } else {
        $page->assertDontSee('href="'.$base.'/plans"', false)->assertDontSee('href="'.$base.'/subscriptions"', false);
        $this->get($base.'/plans')->assertForbidden();
        $this->get($base.'/subscriptions')->assertForbidden();
    }
    $this->get($base.'/ui/'.$allowed)->assertRedirect($base.$link);
    $this->get($base.'/ui/'.$denied)->assertForbidden();
    $this->get($base.$link)->assertOk();
    $this->get($base.$deniedLink)->assertForbidden();
})->with([
    'finance' => ['finance', 'invoices', 'work', true],
    'operations' => ['operations', 'companies', 'invoices', true],
    'support' => ['support', 'tickets', 'companies', false],
]);

test('workspace navigation uses the selected company role and a revoked membership loses its pages', function () {
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $ownerCompany = Tenant::create(['name' => 'Owner navigation fixture', 'slug' => 'ui-'.Str::ulid()]);
    $viewerCompany = Tenant::create(['name' => 'Viewer navigation fixture', 'slug' => 'ui-'.Str::ulid()]);
    foreach ([[$ownerCompany, 'owner'], [$viewerCompany, 'viewer']] as [$tenant, $role]) {
        DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => $role, 'status' => 'active']);
    }
    $this->signIntoPanel($user);
    $base = 'http://app.atelier.test';
    $this->get($base.'/account/workspaces')->assertOk()->assertSee('href="'.$base.'/leads"', false)
        ->assertSee('href="'.$base.'/settings/workspace"', false);
    $this->get($base.'/ui/dashboard')->assertRedirect($base);
    $this->get($base.'/dashboard')->assertOk()->assertSee('Tasks to attend')->assertSee('Recent enquiries')->assertSee('New lead');
    $switch = $this->post($base.'/tenants/switch', ['tenant' => $viewerCompany->public_id])->assertRedirect('/');
    $cookie = Panel::Workspace->cookie();
    $this->withCookie($cookie, $switch->getCookie($cookie)->getValue());
    $this->get($base.'/account/workspaces')->assertOk()->assertSee('Viewer navigation fixture')
        ->assertSee('href="'.$base.'/projects"', false)
        ->assertDontSee('href="'.$base.'/leads"', false)->assertDontSee('href="'.$base.'/boq-builder"', false)
        ->assertDontSee('href="'.$base.'/settings/workspace"', false);
    expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
    $this->get($base.'/projects')->assertOk();
    $this->get($base.'/ui/dashboard')->assertRedirect($base);
    $this->get($base.'/')->assertOk()->assertSee('Viewer navigation fixture')->assertDontSee('New lead');
    $this->get($base.'/ui/leads')->assertForbidden();
    $this->get($base.'/leads')->assertForbidden();
    $this->get($base.'/ui/boq')->assertForbidden();
    $this->get($base.'/settings/workspace')->assertForbidden();

    DB::table('memberships')->where('tenant_id', $viewerCompany->id)->where('user_id', $user->id)->update(['status' => 'suspended']);
    $this->get($base.'/projects')->assertForbidden();
});

test('workspace specialist navigation separates sales and costing access', function (string $role, string $allowed, string $denied) {
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $tenant = Tenant::create(['name' => 'Specialist navigation fixture', 'slug' => 'ui-'.Str::ulid()]);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => $role, 'status' => 'active']);
    $this->signIntoPanel($user);
    $base = 'http://app.atelier.test';
    $destination = $allowed === 'boq' ? '/boq-builder' : '/leads';
    $this->get($base.'/account/workspaces')->assertOk()->assertSee('href="'.$base.$destination.'"', false)
        ->assertDontSee('href="'.$base.'/ui/'.$denied.'"', false);
    $response = $this->get($base.'/ui/'.$allowed);
    if ($allowed === 'boq') {
        $response->assertRedirect($base.'/boqs');
    } else {
        $response->assertRedirect($base.$destination);
    }
    $this->get($base.'/ui/'.$denied)->assertForbidden();
    if ($role !== 'manager') {
        $this->get($base.'/ui/forms')->assertForbidden();
    }
})->with([
    // Forms and widgets are company settings now, so sales keeps to its leads. It builds the BOQ and
    // quotations of those leads, but the rate catalogue stays with the costing roles.
    'sales' => ['sales', 'leads', 'catalogue'],
    'estimator' => ['estimator', 'boq', 'forms'],
    'manager' => ['manager', 'boq', 'project-settings'],
]);
