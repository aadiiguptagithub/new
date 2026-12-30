<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use App\Support\TaskAssignees;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\ConversionFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** An existing client of the studio, as a finished earlier project would have left it. */
function journeyClient(array $fixture, string $name = 'Returning Client'): object
{
    $id = DB::table('clients')->insertGetId([
        'tenant_id' => $fixture['tenant']->id, 'public_id' => (string) Str::ulid(), 'name' => $name,
        'phone' => '+919890000777', 'created_by' => $fixture['user']->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return DB::table('clients')->where('id', $id)->first();
}

test('pages on the public forms host send their own address as the form origin', function () {
    // With "no-referrer" the browser posts a hosted enquiry form with "Origin: null" and the form is refused.
    $this->get('http://forms.atelier.test/quotation/'.Str::ulid())
        ->assertOk()
        ->assertHeader('Referrer-Policy', 'same-origin');
});

test('a follow-up or site visit form lists only the people the save accepts', function () {
    $team = collect(['self', 'owner', 'other', 'kept'])->map(fn (string $id): object => (object) ['public_id' => $id, 'name' => ucfirst($id)]);

    // A member who cannot see every lead: themselves, the lead's owner and the person a task already has.
    Gate::shouldReceive('allows')->andReturn(false);
    expect(TaskAssignees::options($team, 'follow_up', 'self', 'owner')->pluck('public_id')->all())->toBe(['self', 'owner'])
        ->and(TaskAssignees::options($team, 'site_visit', 'self', 'owner', 'kept')->pluck('public_id')->all())->toBe(['self', 'owner', 'kept'])
        ->and(TaskAssignees::options($team, 'follow_up', 'self')->pluck('public_id')->all())->toBe(['self']);
});

test('an admin may give a follow-up or site visit to anyone in the team', function () {
    $team = collect(['self', 'owner', 'other'])->map(fn (string $id): object => (object) ['public_id' => $id]);
    Gate::shouldReceive('allows')->andReturn(true);

    expect(TaskAssignees::options($team, 'site_visit', 'self')->pluck('public_id')->all())->toBe(['self', 'owner', 'other']);
});

test('a new lead of an existing client is shown as that client\'s next enquiry', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $client = journeyClient($fixture);
    DB::table('leads')->where('id', $state['lead']->id)->update(['client_id' => $client->id]);
    app(TenantContext::class)->set($fixture['tenant']->id);
    $second = app(LeadDirectory::class)->record(['name' => 'Returning Client', 'phone' => '+919890000778', 'source' => 'manual'], 'manual:'.Str::uuid(), $fixture['user']->id);
    app(TenantContext::class)->clear();
    DB::table('leads')->where('public_id', $second->public_id)->update(['client_id' => $client->id]);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$second->public_id)
        ->assertOk()
        ->assertSee('2nd enquiry')
        ->assertSee('Repeat client')
        ->assertDontSee('1st enquiry');
    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$state['lead']->public_id)
        ->assertOk()
        ->assertSee('1st enquiry');
});

test('converting a repeat enquiry offers its existing client and adds the project under that client', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $client = journeyClient($fixture);
    DB::table('leads')->where('id', $state['lead']->id)->update(['client_id' => $client->id]);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    $this->get('http://app.atelier.test/quotations/'.$state['quote'].'/convert-to-project')
        ->assertOk()
        ->assertSee('Returning Client (existing client of this enquiry)')
        ->assertSee('no second client is created')
        ->assertDontSee('Create client from this enquiry');

    $result = $this->postJson('http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion', $state['input'])->assertCreated()->json();
    expect($result['client'])->toBe($client->public_id)
        ->and(DB::table('clients')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(1)
        ->and(DB::table('projects')->where('tenant_id', $fixture['tenant']->id)->where('client_id', $client->id)->count())->toBe(1);
    $this->get('http://app.atelier.test/conversions/'.$result['conversion'])
        ->assertOk()
        ->assertSee('IST')
        ->assertDontSee('1970');
});

test('a first enquiry still offers to create its client', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    $this->get('http://app.atelier.test/quotations/'.$state['quote'].'/convert-to-project')
        ->assertOk()
        ->assertSee('Create client from this enquiry')
        ->assertDontSee('existing client of this enquiry');
});

test('the projects page lists each client once with its projects inside, and the client tab carries no number', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $result = $this->postJson('http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion', $state['input'])->assertCreated()->json();
    $client = DB::table('clients')->where('public_id', $result['client'])->first();

    $page = $this->get('http://app.atelier.test/projects')->assertOk()
        ->assertSee('project-client-group', false)
        ->assertSee($client->name)
        ->assertSee('1 project')
        ->assertSee('View client')
        ->assertSee('Confirmed interior project');
    expect(substr_count($page->getContent(), 'class="card project-client-group"'))->toBe(1)
        ->and($page->viewData('rows')->first()->projects)->toHaveCount(1);

    // The API keeps its flat list of projects.
    $this->getJson('http://app.atelier.test/projects')->assertOk()->assertJsonPath('data.data.0.name', 'Confirmed interior project');

    $lead = $this->followingRedirects()->get('http://app.atelier.test/leads/'.$state['lead']->public_id)->assertOk()->assertSee('Client profile');
    expect(preg_match('/Client profile\s*<span aria-hidden="true">/', $lead->getContent()))->toBe(0)
        ->and(preg_match('/Project &amp; files\s*<span aria-hidden="true">0</', $lead->getContent()))->toBe(0);
});
