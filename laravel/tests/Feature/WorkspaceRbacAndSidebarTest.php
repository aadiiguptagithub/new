<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\UiCatalogue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class);

function makeRoleMember(int $tenantId, string $name, string $role): object
{
    $user = User::factory()->create([
        'name' => $name,
        'email' => strtolower(Str::slug($name)).'+'.Str::random(6).'@example.test',
        'password' => 'acceptance-test-passphrase',
    ]);
    $pub = (string) Str::ulid();
    $id = DB::table('memberships')->insertGetId([
        'public_id' => $pub,
        'tenant_id' => $tenantId,
        'user_id' => $user->id,
        'role' => $role,
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return (object) ['id' => $id, 'public_id' => $pub, 'user' => $user];
}

test('sales sidebar has Clients and Projects for their own leads, and no costing, admin, forms or archive screens and no account group', function () {
    $groups = app(UiCatalogue::class)->groups(Panel::Workspace, 'sales');

    // A sales member asks the BOQ team for a BOQ from the lead page and reads the quotations there: no costing screens.
    expect(array_keys($groups))->toBe(['Overview', 'Sales', 'Support & Updates']);
    expect(array_column($groups['Overview'], 'label'))->toBe(['Dashboard', 'Today’s Work', 'Follow-ups & Tasks', 'Activity Log', 'Reports & Analytics']);
    // Clients & Projects are there for reading what became of their own leads.
    expect(array_column($groups['Sales'], 'label'))->toBe(['My Leads', 'Worked Leads', 'Clients', 'Projects', 'My Completions']);
    expect($groups)->not->toHaveKey('Costing & quotations');
    expect($groups)->not->toHaveKey('Forms & Widgets');
    expect($groups)->not->toHaveKey('Integrations');
    expect($groups)->not->toHaveKey('Studio Settings');
    expect($groups)->not->toHaveKey('Account & Billing');

    $ownerGroups = app(UiCatalogue::class)->groups(Panel::Workspace, 'owner');
    expect(array_column($ownerGroups['Account & Billing'], 'label'))->toBe(['Plan & Billing']);
    expect(array_column($ownerGroups['Sales'], 'label'))->toContain('Leads', 'Clients', 'Projects', 'Archive', 'Auto Distribution');
});

test('sales user is blocked from direct template, catalogue, documents, forms, archive, export and entitlements URLs', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;

    $sales = makeRoleMember($tenantId, 'Restricted Sales', 'sales');
    $this->signIntoPanel($sales->user);

    // BOQ Builder and Quotations belong to the BOQ team; a sales member reads the quotations of their own
    // leads on the lead page (LeadMemberBoqTest).
    foreach ([
        '/boqs',
        '/quotations',
        '/reports/cost-margins',
        '/boq-templates',
        '/catalogue',
        '/taxonomy',
        '/documents',
        '/lead-forms',
        '/call-questionnaires',
        '/archive',
        '/leads/export.csv',
        '/api/v1/entitlements',
        '/integrations',
        '/settings/team-and-roles',
        '/account/billing',
    ] as $path) {
        $this->get('http://app.atelier.test'.$path)->assertForbidden();
    }
    // Clients and Projects open for reading: only those of the member's own leads are listed (ClientScopeTest).
    foreach (['/clients', '/projects'] as $path) {
        $this->get('http://app.atelier.test'.$path)->assertOk();
    }
});

test('sales user can only access own assigned leads and cannot archive, delete, or reassign leads', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;

    $salesA = makeRoleMember($tenantId, 'Sales Alpha', 'sales');
    $salesB = makeRoleMember($tenantId, 'Sales Beta', 'sales');

    app(TenantContext::class)->set($tenantId);
    $leads = app(LeadDirectory::class);
    $leadA = $leads->record(['name' => 'Alpha Lead', 'phone' => '+919890000101', 'source' => 'manual', 'assignee_id' => $salesA->id], 'rbac:a:1', $fixture['user']->id);
    $leadB = $leads->record(['name' => 'Beta Secret Lead', 'phone' => '+919890000102', 'source' => 'manual', 'assignee_id' => $salesB->id], 'rbac:b:1', $fixture['user']->id);
    app(TenantContext::class)->clear();

    $this->signIntoPanel($salesA->user);

    // Directory only shows own lead, hides Export button
    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('Alpha Lead')
        ->assertDontSee('Beta Secret Lead')
        ->assertDontSee('Export Leads (CSV)');

    // Can view & complete own lead
    $this->get('http://app.atelier.test/leads/'.$leadA->url_reference)->assertOk()->assertSee('Alpha Lead');
    $this->post('http://app.atelier.test/leads/'.$leadA->public_id.'/complete', ['delay_reason' => 'on_time', 'closing_notes' => 'Closed cleanly'])->assertRedirect();

    // Cannot archive, delete, or reassign even own lead
    $this->patch('http://app.atelier.test/leads/'.$leadA->public_id.'/archive')->assertForbidden();
    $this->delete('http://app.atelier.test/leads/'.$leadA->public_id)->assertForbidden();
    $this->patch('http://app.atelier.test/leads/'.$leadA->public_id.'/assign', ['assignee' => $salesB->public_id])->assertForbidden();

    // Cannot access, edit, complete, or log call on Beta's lead
    $this->get('http://app.atelier.test/leads/'.$leadB->public_id)->assertForbidden();
    $this->post('http://app.atelier.test/leads/'.$leadB->public_id.'/complete', ['delay_reason' => 'on_time'])->assertForbidden();
    $this->post('http://app.atelier.test/leads/'.$leadB->public_id.'/conversations', ['body' => 'Sneaky note', 'request_key' => (string) Str::uuid()])->assertForbidden();

    // Cannot view archived view via query param
    $this->get('http://app.atelier.test/leads?view=archived')->assertForbidden();

    // Can view My Completions page, cannot create rules
    $this->get('http://app.atelier.test/lead-distribution')->assertOk()->assertSee('My Completions');
    $this->post('http://app.atelier.test/lead-distribution/rules', [
        'name' => 'Unauthorized Rule',
        'method' => 'round_robin',
        'targets' => [['member' => $salesA->public_id]],
    ])->assertForbidden();

    // Owner still sees both leads and can export CSV & delete
    $this->signIntoPanel($fixture['user']);
    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('Alpha Lead')
        ->assertSee('Beta Secret Lead');
    $this->get('http://app.atelier.test/leads/export.csv')->assertOk();
    $this->delete('http://app.atelier.test/leads/'.$leadB->public_id)->assertRedirect();
});

test('owner can upload and remove studio brand logo, sales is blocked, and sidebar footer shows logged-in user and role', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    DB::table('tenants')->where('id', $tenantId)->update(['name' => 'Studio Owner Corp']);

    $sales = makeRoleMember($tenantId, 'Priya Verma', 'sales');
    $this->signIntoPanel($sales->user);

    // Sidebar footer displays Priya Verma + Sales (NOT owner/company name)
    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSeeInOrder(['Workspace Modules', 'CRM & Leads', 'Follow-ups & Tasks', 'Reports & Insights', 'Reports & Analytics', 'Activity Log'])
        ->assertSee('Priya Verma')
        ->assertSee('Sales')
        ->assertSee('atelier-brand-logo.jpg');

    // Sales cannot upload or remove logo
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI7wAAAABJRU5ErkJggg==');
    $fakePng = UploadedFile::fake()->createWithContent('logo.png', $pngBytes);
    $this->post('http://app.atelier.test/settings/appearance/logo', ['logo' => $fakePng])->assertForbidden();
    $this->delete('http://app.atelier.test/settings/appearance/logo')->assertForbidden();

    // Owner uploads valid PNG logo
    $this->signIntoPanel($fixture['user']);
    $this->get('http://app.atelier.test/settings/appearance')->assertOk()->assertSee('Studio brand logo');
    $this->post('http://app.atelier.test/settings/appearance/logo', ['logo' => UploadedFile::fake()->createWithContent('brand.png', $pngBytes)])
        ->assertRedirect('http://app.atelier.test/settings/appearance');

    // Logo is served via authenticated route and shown in sidebar
    $this->get('http://app.atelier.test/workspace-brand/logo')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get('http://app.atelier.test/leads')->assertOk()->assertSee('workspace-brand/logo');

    // Remove logo restores default
    $this->delete('http://app.atelier.test/settings/appearance/logo')->assertRedirect('http://app.atelier.test/settings/appearance');
    $this->get('http://app.atelier.test/workspace-brand/logo')->assertNotFound();
    Storage::disk('local')->deleteDirectory('workspace-logos/'.$tenantId);
});
