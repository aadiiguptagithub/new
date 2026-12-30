<?php

use App\Domain\Crm\ConvertLead;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ConversionFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

beforeEach(function () {
    $this->studio = $this->entitlementFixture();
    $state = ConversionFixture::make($this->studio);
    app(TenantContext::class)->set($this->studio['tenant']->id);
    $this->links = app(ConvertLead::class)->convert($this->studio['user'], $state['quote'], $state['input']);
    app(TenantContext::class)->clear();
    $this->withCredentials();
    $this->signIntoPanel($this->studio['user']);
});

test('D5-B real directories details metadata and original commercial links work', function () {
    $base = 'http://app.atelier.test';
    $this->get($base.'/clients')->assertOk()->assertSee('BOQ enquiry');
    $this->get($base.'/projects')->assertOk()->assertSee('Confirmed interior project');
    $project = $this->get($base.'/projects/'.$this->links['project'])->assertOk()
        ->assertSeeText('Enquiry, BOQ & accepted quotation')->assertSeeText('Open BOQ');
    $scope = $project->viewData('scopes')->firstWhere('status', 'active');
    $boqUrl = route('workspace.boq.show', $scope->url_reference ?? $scope->public_id);
    $project->assertSee($boqUrl);
    $this->followingRedirects()->get($boqUrl)->assertOk()->assertSeeText('Living room');
    $this->get($base.'/clients/'.$this->links['client'])->assertOk()->assertSee('Client projects');
    $url = $base.'/projects/'.$this->links['project'];
    $data = ['name' => 'Project <safe>', 'address' => 'Test location', 'city' => 'Delhi', 'project_type' => 'Home', 'revision' => 1];
    $this->patchJson($url, $data)->assertOk();
    $this->patchJson($url, $data)->assertConflict();
    $this->get($url)->assertOk()->assertSee('Project &lt;safe&gt;', false);
    $this->getJson($url)->assertOk()->assertJsonMissingPath('data.tenant_id')->assertJsonPath('data.city', 'Delhi');
    $this->patchJson($url, $data + ['quotation_id' => 1])->assertUnprocessable();
});

test('D5-B selected client owns its project and stale cross-company context is cleared', function () {
    $base = 'http://app.atelier.test';
    $this->post($base.'/context/project', ['client' => $this->links['client'], 'project' => $this->links['project']])->assertRedirect($base.'/projects');
    $this->get($base.'/projects')->assertOk()->assertSee('Confirmed interior project');
    $client = DB::table('clients')->where('public_id', $this->links['client'])->value('id');
    $project = DB::table('projects')->where('public_id', $this->links['project'])->value('id');
    $selected = $this->post($base.'/context/project', ['client' => $this->links['client'], 'project' => $this->links['project']]);
    $selected->assertRedirect();
    $this->withCookie(Panel::Workspace->cookie(), $selected->getCookie(Panel::Workspace->cookie())->getValue());
    $selectedPage = $this->get($base.'/projects')->assertOk();
    $document = new DOMDocument;
    @$document->loadHTML($selectedPage->getContent());
    $xpath = new DOMXPath($document);
    expect($xpath->evaluate('string(//section[@aria-label="Active workspace context"]/div[3]//span)'))->toBe('Confirmed interior project');
    $other = Tenant::create(['name' => 'Other context', 'slug' => 'context-'.Str::ulid()]);
    $foreign = (string) Str::ulid();
    DB::table('clients')->insert(['tenant_id' => $other->id, 'public_id' => $foreign, 'name' => 'Foreign client', 'created_by' => $this->studio['user']->id, 'created_at' => now(), 'updated_at' => now()]);
    $this->post($base.'/context/project', ['client' => $foreign, 'project' => $this->links['project']])->assertNotFound();
    $this->post($base.'/context/project', ['project' => $this->links['project']])->assertNotFound();
    $this->withSession(['client_id' => 99999999, 'project_id' => $project]);
    $this->get($base.'/')->assertOk()->assertSessionMissing('project_id')->assertSessionMissing('client_id');
});

test('D5-B foreign records and staff edits are denied', function () {
    $other = $this->entitlementFixture();
    $this->signIntoPanel($other['user']);
    foreach (['clients' => 'client', 'projects' => 'project'] as $kind => $key) {
        $this->getJson('http://app.atelier.test/'.$kind.'/'.$this->links[$key])->assertNotFound();
        $this->patchJson('http://app.atelier.test/'.$kind.'/'.$this->links[$key], ['name' => 'No', 'revision' => 1])->assertNotFound();
    }
    $this->signIntoPanel($this->studio['user']);
    DB::table('memberships')->where('tenant_id', $this->studio['tenant']->id)->update(['role' => 'viewer']);
    $this->getJson('http://app.atelier.test/projects')->assertOk();
    $this->patchJson('http://app.atelier.test/projects/'.$this->links['project'], ['name' => 'No', 'revision' => 1])->assertForbidden();
});

test('D5-B client directory uses constant bounded queries with one and fifty records and indexed prefix search', function () {
    $tenant = $this->studio['tenant']->id;
    $counts = [];
    foreach ([1, 50] as $count) {
        if ($count === 50) {
            for ($i = 0; $i < 49; $i++) {
                DB::table('clients')->insert(['tenant_id' => $tenant, 'public_id' => (string) Str::ulid(), 'name' => 'Extra '.$i, 'created_by' => $this->studio['user']->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson('http://app.atelier.test/clients')->assertOk()->assertJsonCount(min(25, $count), 'data.data');
        $counts[] = count(array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], 'from `clients`')));
        DB::disableQueryLog();
    }
    expect($counts[0])->toBe($counts[1])->toBeLessThanOrEqual(4);
    $plan = DB::select('EXPLAIN SELECT public_id,name FROM clients WHERE tenant_id=? AND name LIKE ? ORDER BY name,id LIMIT 25', [$tenant, 'Extra%']);
    expect($plan[0]->possible_keys)->toContain('clients_name_index');
    $this->getJson('http://app.atelier.test/clients?search=BOQ')->assertOk()->assertJsonCount(1, 'data.data');
    $this->getJson('http://app.atelier.test/clients?page=10001')->assertUnprocessable();
});
