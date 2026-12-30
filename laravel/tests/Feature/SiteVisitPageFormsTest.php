<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\VisitFormErrors;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\VisitSteps;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, VisitSteps::class);

const VISIT_REQUEST_CARD = 'Unavailable for this visit? Request Admin to reassign';

/** A studio with a visit lead, two visitors, the other roles, and one visit assigned to `visitor`. */
function visitPageFixture(array $fixture, ?string $assignTo = 'visitor'): array
{
    $tenant = (int) $fixture['tenant']->id;
    app(TenantContext::class)->set($tenant);
    $users = ['owner' => $fixture['user']];
    $members = ['owner' => DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->first()];
    foreach (['visitor' => 'site_visitor', 'other' => 'site_visitor', 'head' => 'site_visitor_lead', 'sales' => 'sales', 'manager' => 'manager',
        'boq' => 'boq_lead', 'maker' => 'estimator', 'viewer' => 'viewer'] as $key => $role) {
        $users[$key] = User::factory()->create(['password' => 'acceptance-test-passphrase', 'name' => 'Fixture '.ucfirst($key)]);
        $id = DB::table('memberships')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant,
            'user_id' => $users[$key]->id, 'role' => $role, 'status' => 'active']);
        $members[$key] = DB::table('memberships')->where('id', $id)->first();
    }
    $lead = app(LeadDirectory::class)->record(['name' => 'Visit page client', 'phone' => '+9198'.random_int(10000000, 99999999), 'source' => 'manual'], (string) Str::uuid(), null);
    $task = app(LeadWork::class)->schedule($lead->public_id, array_filter(['kind' => 'site_visit', 'starts_at' => now()->addDay()->toDateTimeString(),
        'assignee' => $assignTo !== null ? $members[$assignTo]->public_id : null, 'location' => 'Interior site', 'request_key' => (string) Str::uuid()]), $fixture['user']->id);
    $url = 'http://app.atelier.test/site-visits/'.$lead->public_id.'/'.$task->public_id;

    return compact('tenant', 'users', 'members', 'lead', 'task', 'url');
}

/** How many refusals the page prints, by the form they are printed at. */
function visitPageErrors(string $html): array
{
    preg_match_all('/data-visit-form-error="([a-z]+)"/', $html, $found);

    return $found[1];
}

// ---- The assigned visitor reaches the reassignment request on the visit page -------------------------------------------------------

test('the assigned visitor finds the reassignment request on the visit page until the visit is started', function (string $view) {
    $this->withCredentials();
    extract(visitPageFixture($this->entitlementFixture()));
    $this->signIntoPanel($users['visitor']);

    $page = $this->get($url.$view)->assertOk()->assertSee(VISIT_REQUEST_CARD)
        ->assertSee('/site-visits/'.$lead->public_id.'/'.$task->public_id.'/reassign-request', false)
        ->assertSee('name="visit_form" value="reassign"', false);
    // The substitute list: the other Site Visitor and the Owner, never the visitor themself or any other role.
    $page->assertSee($members['other']->public_id)->assertSee($members['owner']->public_id)
        ->assertDontSee('value="'.$members['visitor']->public_id.'"', false);
    foreach (['head', 'sales', 'manager', 'boq', 'maker', 'viewer'] as $role) {
        $page->assertDontSee($members[$role]->public_id);
    }

    // Started: a substitute can no longer be asked for, here or on the server.
    $this->confirmVisit($url);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->get($url.$view)->assertOk()->assertDontSee(VISIT_REQUEST_CARD);
    $this->postJson($url.'/reassign-request', ['reason' => 'Too late for a substitute'])->assertUnprocessable();
})->with(['visit page' => [''], 'modal view' => ['?modal=1']]);

test('the reassignment request card is only for the assigned visitor', function (string $actor, ?string $assignTo, int $status, bool $card) {
    $this->withCredentials();
    extract(visitPageFixture($this->entitlementFixture(), $assignTo));
    $this->signIntoPanel($users[$actor]);

    foreach (['', '?modal=1'] as $view) {
        $page = $this->get($url.$view)->assertStatus($status);
        if ($status === 200) {
            $card ? $page->assertSee(VISIT_REQUEST_CARD) : $page->assertDontSee(VISIT_REQUEST_CARD)->assertDontSee('value="reassign"', false);
        }
    }
})->with([
    'assigned visitor' => ['visitor', 'visitor', 200, true],
    'another visitor' => ['other', 'visitor', 404, false],
    'visitor, visit unassigned' => ['visitor', null, 404, false],
    'site visitor lead (assigns directly)' => ['head', 'visitor', 200, false],
    'owner (assigns directly)' => ['owner', 'visitor', 200, false],
    'owner going on the visit' => ['owner', 'owner', 200, false],
    'sales' => ['sales', 'visitor', 403, false],
    'boq lead' => ['boq', 'visitor', 403, false],
    'boq maker' => ['maker', 'visitor', 403, false],
    'viewer' => ['viewer', 'visitor', 403, false],
]);

test('a closed or cancelled visit offers no reassignment request', function (string $state) {
    $this->withCredentials();
    extract(visitPageFixture($this->entitlementFixture()));
    DB::table('lead_tasks')->where('id', $task->id)->update(['state' => $state, 'finished_at' => now()]);
    $this->signIntoPanel($users['visitor']);

    $this->get($url)->assertOk()->assertDontSee(VISIT_REQUEST_CARD);
    $this->postJson($url.'/reassign-request', ['reason' => 'Asking on a closed visit'])->assertStatus(409);
})->with(['cancelled', 'complete']);

test('the visitor sends the request from the visit page and sees where it stands', function () {
    $this->withCredentials();
    extract(visitPageFixture($this->entitlementFixture()));
    $this->signIntoPanel($users['visitor']);

    // Refused: the reason is printed once, in the request card, and what was typed stays.
    $this->from($url)->followingRedirects()->post($url.'/reassign-request', ['visit_form' => 'reassign', 'return_to' => 'visit', 'reason' => 'ab'])
        ->assertOk()->assertSee('value="ab"', false)
        ->tap(fn ($page) => expect(visitPageErrors($page->getContent()))->toBe(['reassign']));
    expect(DB::table('lead_tasks')->where('id', $task->id)->value('reassign_request_state'))->toBeNull();

    // Sent, twice: one pending request, the visit stays with the visitor.
    foreach ([1, 2] as $attempt) {
        $this->from($url)->followingRedirects()->post($url.'/reassign-request', ['visit_form' => 'reassign', 'return_to' => 'visit',
            'requested_assignee' => $members['other']->public_id, 'reason' => 'Down with fever'])
            ->assertOk()->assertSee('Reassignment request sent to admin.')->assertSee('Waiting for approval')->assertSee('suggested: Fixture Other');
    }
    $saved = DB::table('lead_tasks')->where('id', $task->id)->first();
    expect($saved->reassign_request_state)->toBe('pending')->and((int) $saved->assignee_id)->toBe($members['visitor']->id)
        ->and((int) $saved->reassign_requested_to_id)->toBe($members['other']->id);

    // Declined by the Site Visitor Lead: the visitor is told, and may ask again.
    $this->signIntoPanel($users['head']);
    $this->postJson($url.'/reassign-review', ['decision' => 'decline'])->assertOk();
    $this->signIntoPanel($users['visitor']);
    $this->get($url)->assertOk()->assertSee('Your last request was declined')->assertSee(VISIT_REQUEST_CARD);

    // Approved for the Owner: the visit leaves the visitor.
    $this->postJson($url.'/reassign-request', ['reason' => 'Still unwell'])->assertOk();
    $this->signIntoPanel($users['head']);
    $this->postJson($url.'/reassign-review', ['decision' => 'approve', 'assignee' => $members['owner']->public_id])->assertOk();
    expect((int) DB::table('lead_tasks')->where('id', $task->id)->value('assignee_id'))->toBe($members['owner']->id);
    $this->signIntoPanel($users['visitor']);
    $this->get($url)->assertNotFound();
});

test('a reassignment request is refused for a wrong substitute or a missing reason', function (array $input, int $status) {
    $this->withCredentials();
    extract(visitPageFixture($this->entitlementFixture()));
    $this->signIntoPanel($users['visitor']);
    $input = array_map(fn ($value) => match (true) {
        $value === 'x256' => str_repeat('x', 256),
        is_string($value) && isset($members[$value]) => $members[$value]->public_id,
        default => $value,
    }, $input);

    $this->postJson($url.'/reassign-request', $input)->assertStatus($status);
    expect(DB::table('lead_tasks')->where('id', $task->id)->value('reassign_request_state'))->toBeNull();
})->with([
    'no reason' => [['requested_assignee' => 'other'], 422],
    'two letters' => [['reason' => 'ab'], 422],
    'reason over 255' => [['reason' => 'x256'], 422],
    'themself as substitute' => [['requested_assignee' => 'visitor', 'reason' => 'Asking for myself'], 422],
    'a sales member as substitute' => [['requested_assignee' => 'sales', 'reason' => 'Sales cannot visit'], 404],
    'the visit lead as substitute' => [['requested_assignee' => 'head', 'reason' => 'The lead does not visit'], 404],
    'another tenant field' => [['reason' => 'Valid reason', 'tenant_id' => 1], 422],
]);

// ---- One refusal is printed once, next to the form it belongs to ------------------------------------------------------------------

test('a refused form of the visit page prints its message once, at that form', function (string $form, string $path, array $input, string $message) {
    $this->withCredentials();
    extract(visitPageFixture($this->entitlementFixture()));
    $this->signIntoPanel($users['visitor']);
    $this->confirmVisit($url);
    $this->postJson($url.'/workflow/start', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463])->assertOk();
    $this->reachSite($url);
    if ($form === 'files') {
        $input['files'] = [UploadedFile::fake()->createWithContent('site.png', 'this is plain text, not an image')];
        $input['visit_editor'] = 'visit-'.$task->public_id;
    }

    foreach (['', '?modal=1'] as $view) {
        $page = $this->from($url.$view)->followingRedirects()->post($url.$path, $input)->assertOk()->assertSee($message);
        expect(visitPageErrors($page->getContent()))->toBe([$form])
            ->and(substr_count($page->getContent(), e($message)))->toBe(1);
    }
})->with([
    'remark without text' => ['remarks', '/notes/remark', ['visit_form' => 'remarks', 'request_key' => '6f1c1c5e-2f4b-4c8e-9d54-0a1b2c3d4e5f', 'body' => ''], 'The body field is required.'],
    'measurement without a room' => ['measurements', '/measurements', ['visit_form' => 'measurements', 'request_key' => '6f1c1c5e-2f4b-4c8e-9d54-0a1b2c3d4e60', 'room_title' => '', 'items' => [['formula' => 'lxw', 'unit' => 'ft', 'length' => 10, 'width' => 10]]], 'The room title field is required.'],
    'questionnaire without questions' => ['questionnaires', '/notes/questionnaire', ['visit_form' => 'questionnaires', 'note_operation' => 'questionnaire', 'request_key' => '6f1c1c5e-2f4b-4c8e-9d54-0a1b2c3d4e61', 'title' => 'Empty'], 'The definition field is required when questions is not present.'],
    'final submit without the BOQ answer' => ['general', '/workflow/submit', ['gps_lat' => 25.4358, 'gps_lng' => 81.8463], 'Ask the client whether they want the BOQ and choose their answer before Final Submit.'],
    'a text file renamed to png' => ['files', '/attachments', [], 'does not match'],
]);

test('the owner of a refusal is worked out from the form marker', function (?string $marker, array $errors, ?string $editor, ?string $owner) {
    $bag = (new ViewErrorBag)->put('default', new MessageBag($errors));
    session()->flashInput(array_filter(['visit_form' => $marker, 'visit_editor' => $editor]));
    request()->setLaravelSession(session()->driver());

    expect(VisitFormErrors::owner($bag))->toBe($owner);
    foreach ([...VisitFormErrors::FORMS, VisitFormErrors::FILES, VisitFormErrors::GENERAL] as $form) {
        expect(VisitFormErrors::for($form, $bag))->toBe($form === $owner ? array_values($errors)[0] : null);
    }
})->with([
    'nothing refused' => [null, [], null, null],
    'remarks' => ['remarks', ['body' => 'Required.'], null, 'remarks'],
    'measurements' => ['measurements', ['room_title' => 'Required.'], null, 'measurements'],
    'questionnaires' => ['questionnaires', ['definition' => 'Required.'], null, 'questionnaires'],
    'reassign' => ['reassign', ['reason' => 'Too short.'], null, 'reassign'],
    'files' => [null, ['files.0' => 'Too big.'], 'visit-01', 'files'],
    'folder name' => [null, ['name' => 'Taken.'], 'visit-01', 'files'],
    'a name refusal of another form' => [null, ['name' => 'Required.'], null, 'general'],
    'unknown marker' => ['something-else', ['body' => 'Required.'], null, 'general'],
    'no marker' => [null, ['boq_answer' => 'Required.'], null, 'general'],
    'marker wins over a file key' => ['measurements', ['name' => 'Required.'], 'visit-01', 'measurements'],
]);

// ---- A refused booking or reschedule on the Site Visits list says why ---------------------------------------------------------------

const VISIT_LIST = 'http://app.atelier.test/site-visits';

test('a refused booking reopens the Schedule visit drawer with the reason and what was typed', function (string $actor, array $change, string $reason) {
    $this->withCredentials();
    extract(visitPageFixture($this->entitlementFixture()));
    $free = app(LeadDirectory::class)->record(['name' => 'Free visit client', 'phone' => '+9198'.random_int(10000000, 99999999), 'source' => 'manual'], (string) Str::uuid(), null);
    $this->signIntoPanel($users[$actor]);
    $input = array_replace(['lead' => $free->public_id, 'starts_at' => now('Asia/Kolkata')->addDays(2)->format('Y-m-d\TH:i'), 'location' => 'Typed address 221B',
        'title' => 'Typed purpose', 'notes' => 'Typed brief', 'assignee' => $members['other']->public_id, 'request_key' => (string) Str::uuid(), 'return_to' => 'visits'], $change);
    $input = array_map(fn ($value) => match ($value) {
        'busy-lead' => $lead->public_id, 'sales-member' => $members['sales']->public_id, default => $value,
    }, $input);
    $visits = DB::table('lead_tasks')->where('tenant_id', $tenant)->where('kind', 'site_visit')->count();

    // Twice: a repeated click is refused the same way.
    foreach ([1, 2] as $attempt) {
        $page = $this->from(VISIT_LIST)->followingRedirects()->post(VISIT_LIST, $input)->assertOk()->assertSee($reason);
        expect(substr_count($page->getContent(), 'data-visit-picker-error'))->toBe(1);
        $page->assertSee('value="Typed purpose"', false)->assertSee('Typed brief');
        if ($input['location'] !== '') {
            $page->assertSee('value="Typed address 221B"', false);
        }
    }
    expect(DB::table('lead_tasks')->where('tenant_id', $tenant)->where('kind', 'site_visit')->count())->toBe($visits);
    // A plain visit to the list afterwards shows no stale refusal.
    $this->get(VISIT_LIST)->assertOk()->assertDontSee('data-visit-picker-error', false);
})->with([
    'visit lead, lead with an open visit' => ['head', ['lead' => 'busy-lead'], 'This lead already has an open site visit. Reschedule or finish that visit first.'],
    'owner, lead with an open visit' => ['owner', ['lead' => 'busy-lead'], 'This lead already has an open site visit. Reschedule or finish that visit first.'],
    'a day that has passed' => ['head', ['starts_at' => '2020-01-01T10:00'], 'Choose today or a future date for the site visit.'],
    'no address' => ['head', ['location' => ''], 'The location field is required.'],
    'a sales member as visitor' => ['head', ['assignee' => 'sales-member'], 'Site visits can only be assigned to a Site Visitor or the Owner.'],
]);

test('a refused reschedule reopens that visit\'s drawer with the reason and what was typed', function (string $actor, array $change, string $reason) {
    $this->withCredentials();
    extract(visitPageFixture($this->entitlementFixture()));
    $this->signIntoPanel($users[$actor]);
    $input = array_replace(['visit_editor' => 'visit-'.$task->public_id, 'return_to' => 'visits', 'starts_at' => now('Asia/Kolkata')->addDays(3)->format('Y-m-d\TH:i'),
        'location' => 'Interior site', 'notes' => 'Typed brief', 'reschedule_reason' => 'Typed reason', 'state' => 'open', 'assignee' => $members['visitor']->public_id], $change);
    $input = array_map(fn ($value) => $value === 'sales-member' ? $members['sales']->public_id : $value, $input);
    $before = DB::table('lead_tasks')->where('id', $task->id)->first(['starts_at', 'assignee_id', 'state', 'reschedule_count']);

    // No refusal yet: the list carries no editor of its own for the row.
    $this->get(VISIT_LIST)->assertOk()->assertDontSee('id="visit-'.$task->public_id.'"', false);

    $page = $this->from(VISIT_LIST)->followingRedirects()->patch(VISIT_LIST.'/'.$lead->public_id.'/'.$task->public_id, $input)
        ->assertOk()->assertSee($reason)->assertSee('id="visit-'.$task->public_id.'"', false)->assertSee('value="Typed reason"', false)->assertSee('Typed brief');
    expect(substr_count($page->getContent(), e($reason)))->toBe(1)
        ->and(DB::table('lead_tasks')->where('id', $task->id)->first(['starts_at', 'assignee_id', 'state', 'reschedule_count']))->toEqual($before);
    $this->get(VISIT_LIST)->assertOk()->assertDontSee('id="visit-'.$task->public_id.'"', false)->assertDontSee($reason);
})->with([
    'visit lead, a day that has passed' => ['head', ['starts_at' => '2020-01-01T10:00'], 'Choose today or a future date for the site visit.'],
    'owner, a day that has passed' => ['owner', ['starts_at' => '2020-01-01T10:00'], 'Choose today or a future date for the site visit.'],
    'an unknown status' => ['head', ['state' => 'not-a-status'], 'Choose a valid visit status.'],
    'a sales member as visitor' => ['head', ['assignee' => 'sales-member'], 'Site visits can only be assigned to a Site Visitor or the Owner.'],
]);

test('a visitor cannot book or reschedule from the list, whatever is posted', function () {
    $this->withCredentials();
    extract(visitPageFixture($this->entitlementFixture()));
    $this->signIntoPanel($users['visitor']);

    $this->get(VISIT_LIST)->assertOk()->assertDontSee('id="visit-lead-picker"', false)->assertDontSee('Cancel visit');
    $this->post(VISIT_LIST, ['lead' => $lead->public_id, 'starts_at' => '2020-01-01T10:00', 'location' => 'x', 'request_key' => (string) Str::uuid()])->assertForbidden();
    $this->from(VISIT_LIST)->patch(VISIT_LIST.'/'.$lead->public_id.'/'.$task->public_id, ['visit_editor' => 'visit-'.$task->public_id, 'starts_at' => '2020-01-01T10:00', 'location' => 'x', 'state' => 'cancelled'])->assertForbidden();
    expect(DB::table('lead_tasks')->where('id', $task->id)->value('state'))->toBe('open');
});

test('Cancel visit in the row menu asks first and is offered only to whoever assigns visits', function (string $actor, bool $offered) {
    $this->withCredentials();
    extract(visitPageFixture($this->entitlementFixture()));
    $this->signIntoPanel($users[$actor]);

    $page = $this->get(VISIT_LIST)->assertOk()->assertSee('Visit page client');
    $offered ? $page->assertSee('Cancel visit')->assertSee('data-confirm="Cancel this site visit for Visit page client?', false) : $page->assertDontSee('Cancel visit');
})->with(['visit lead' => ['head', true], 'owner' => ['owner', true], 'assigned visitor' => ['visitor', false]]);

test('Schedule site visit on a lead with an open visit lands on its Site visit tab with the reason', function (string $actor) {
    $this->withCredentials();
    extract(visitPageFixture($this->entitlementFixture()));
    DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $members['sales']->id]);
    $this->signIntoPanel($users[$actor]);
    $reference = DB::table('leads')->where('id', $lead->id)->value('url_reference') ?? $lead->public_id;
    $tab = 'http://app.atelier.test/leads/'.$reference.'/site-visit';

    // No refusal without the link.
    $this->get($tab)->assertOk()->assertDontSee('data-visit-booking-refused', false);
    $page = $this->followingRedirects()->get('http://app.atelier.test/leads/'.$reference.'/schedule-visit')->assertOk();
    expect(substr_count($page->getContent(), 'data-visit-booking-refused'))->toBe(1);
    $page->assertSeeInOrder(['data-visit-booking-refused', 'This lead already has an open site visit. Reschedule or finish that visit first.'], false);
    // Read again: the refusal is gone, the tab is as before.
    $this->get($tab)->assertOk()->assertDontSee('data-visit-booking-refused', false);
})->with(['sales who handles the lead' => ['sales'], 'manager' => ['manager']]);
