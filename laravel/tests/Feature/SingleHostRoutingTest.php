<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;

uses(DatabaseTransactions::class, EntitlementFixture::class);

beforeEach(function () {
    config(['tenancy.single_host' => 'crm.atelier.test', 'tenancy.workspace_host' => 'crm.atelier.test', 'tenancy.platform_host' => 'crm.atelier.test', 'tenancy.forms_host' => 'crm.atelier.test', 'tenancy.website_host' => 'crm.atelier.test']);
    Route::setRoutes(new RouteCollection);
    Route::middleware('web')->group(base_path('routes/web.php'));
    Route::getRoutes()->refreshNameLookups();
    app('url')->setRoutes(Route::getRoutes());
    $this->withCredentials();
});

test('single host serves website and separate panel logins with path scoped cookies and prefixed API rules', function () {
    $this->get('http://crm.atelier.test/')->assertOk();
    $client = $this->get('http://crm.atelier.test/app/login')->assertOk();
    $platform = $this->get('http://crm.atelier.test/saas-admin/login')->assertOk();
    expect($client->getCookie('atelier_workspace_session')->getPath())->toBe('/app');
    expect($platform->getCookie('atelier_platform_session')->getPath())->toBe('/saas-admin');
    expect($platform->getCookie('atelier_platform_session')->getDomain())->toBeNull();
    $this->get('http://crm.atelier.test/app')->assertRedirect('/app/login');
    $this->get('http://crm.atelier.test/saas-admin/companies')->assertRedirect('/saas-admin/login');
    $this->get('http://foreign.atelier.test/app/login')->assertNotFound();
    $this->get('http://crm.atelier.test/saas-admin-other/companies')->assertNotFound();
    $this->getJson('http://crm.atelier.test/app/api/v1/leads')->assertUnauthorized()->assertHeader('X-API-Version', '1');
    $this->getJson('http://crm.atelier.test/saas-admin/api/v1/platform/dashboard')->assertUnauthorized()->assertHeader('X-API-Version', '1');
    $this->call('POST', 'http://crm.atelier.test/saas-admin/api/v1/plans', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{invalid')->assertBadRequest()->assertJsonPath('code', 'INVALID_JSON');
    $public = $this->get('http://crm.atelier.test/forms/widget/'.Str::ulid())->assertNotFound();
    expect($public->getCookie('atelier_platform_session'))->toBeNull()->and($public->getCookie('atelier_workspace_session'))->toBeNull();
    expect(route('workspace.login', [], false))->toBe('/app/login')->and(route('platform.login', [], false))->toBe('/saas-admin/login');
    expect(route('public.questionnaire.show', ['share' => Str::ulid()], false))->toStartWith('/forms/q/');
});

test('single host client session cannot access platform and platform credentials cannot authenticate as a client', function () {
    $fixture = $this->entitlementFixture();
    $other = $this->entitlementFixture();
    app(TenantContext::class)->set($other['tenant']->id);
    $privateLead = app(LeadDirectory::class)->record(['name' => 'Other company enquiry', 'source' => 'manual'], (string) Str::uuid(), $other['user']->id);
    app(TenantContext::class)->clear();
    $login = $this->post('http://crm.atelier.test/app/login', ['email' => $fixture['user']->email, 'password' => 'acceptance-test-passphrase'])->assertRedirect('/app/login/workspace-token');
    $cookie = $login->getCookie('atelier_workspace_session')->getValue();
    $challenge = $this->withCookie('atelier_workspace_session', $cookie)->post('http://crm.atelier.test/app/login/workspace-token', ['workspace_token' => app(WorkspaceDeviceToken::class)->ensureTenantToken($fixture['tenant']->id)['token']])->assertRedirect('/app');
    $cookie = $challenge->getCookie('atelier_workspace_session')->getValue();
    $this->withCookie('atelier_workspace_session', $cookie)->get('http://crm.atelier.test/app/leads')->assertOk();
    $this->withCookie('atelier_workspace_session', $cookie)->getJson('http://crm.atelier.test/app/api/v1/leads/'.$privateLead->public_id)->assertNotFound();
    $this->withCookie('atelier_workspace_session', $cookie)->get('http://crm.atelier.test/saas-admin/companies')->assertRedirect('/saas-admin/login');
    $this->withCookie('atelier_platform_session', $cookie)->get('http://crm.atelier.test/saas-admin/companies')->assertRedirect('/saas-admin/login');
    $this->postJson('http://crm.atelier.test/app/login', ['email' => $fixture['actor']->email, 'password' => 'acceptance-test-passphrase'])->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->postJson('http://crm.atelier.test/saas-admin/login', ['email' => $fixture['user']->email, 'password' => 'acceptance-test-passphrase'])->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->withCookie('atelier_workspace_session', $cookie)->post('http://crm.atelier.test/app/logout')->assertRedirect('/app/login');
});

test('single host platform login and logout keep their prefix and do not create a workspace session', function () {
    $account = PlatformUser::factory()->create();
    $login = $this->post('http://crm.atelier.test/saas-admin/login', ['email' => $account->email, 'password' => 'test-only-long-passphrase'])->assertRedirect('/saas-admin');
    $cookie = $login->getCookie('atelier_platform_session')->getValue();
    $this->withCookie('atelier_platform_session', $cookie)->get('http://crm.atelier.test/saas-admin/security')->assertOk();
    $this->withCookie('atelier_platform_session', $cookie)->get('http://crm.atelier.test/app/leads')->assertRedirect('/app/login');
    $this->withCookie('atelier_platform_session', $cookie)->post('http://crm.atelier.test/saas-admin/logout')->assertRedirect('/saas-admin/login');
    app(TenantContext::class)->clear();
});
