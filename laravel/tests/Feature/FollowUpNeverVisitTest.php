<?php

/*
 * A follow-up is only a reminder: it never creates a site visit and never carries a location.
 * A site visit is scheduled from the lead's Site visits card or from the Site Visits module.
 */

use App\Domain\Crm\LeadWork;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** The three pages a follow-up is saved from. */
const FOLLOW_UP_PAGES = ['/follow-ups', '/todays-work', '/work'];

/** What a member sends from a follow-up form for the lead, with $fields added or changed. */
function followUpFields(array $studio, object $lead, string $who, array $fields = []): array
{
    return $fields + [
        'lead' => $lead->public_id, 'assignee' => $studio[$who]->public_id, 'tz' => 'Asia/Kolkata',
        'starts_at' => now('Asia/Kolkata')->addDays(2)->format('Y-m-d\TH:i'), 'request_key' => (string) Str::uuid(),
    ];
}

function followUpTasks(object $lead): Collection
{
    return DB::table('lead_tasks')->where('lead_id', $lead->id)->orderBy('id')->get();
}

function followUpForm(TestResponse $page, string $id): string
{
    expect(preg_match('/<form id="'.$id.'".*?<\/form>/s', (string) $page->getContent(), $form))->toBe(1);

    return $form[0];
}

dataset('follow-up pages', FOLLOW_UP_PAGES);

dataset('ways of asking for a site visit', [
    'the old Site visit type' => [['task_type' => 'site_visit']],
    'the visit kind' => [['kind' => 'site_visit']],
    'the visit kind under a follow-up type' => [['kind' => 'site_visit', 'task_type' => 'call']],
    'the Site visit type under the follow-up kind' => [['kind' => 'follow_up', 'task_type' => 'site_visit']],
    'type and kind with a location' => [['kind' => 'site_visit', 'task_type' => 'site_visit', 'location' => 'Flat 4B, Civil Lines']],
    'the old lead-page form: Site visit with a location' => [['work_form' => 'lead-follow-up', 'task_type' => 'site_visit', 'title' => 'Visit the flat', 'location' => 'Flat 4B, Civil Lines']],
    'the day form with a date instead of a time' => [['work_form' => 'new', 'task_type' => 'site_visit', 'starts_at' => null, 'work_date' => 'tomorrow']],
]);

test('a follow-up page refuses a site visit, whoever asks and however it is asked', function (string $page, array $ask, string $who) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Reminder Lead', 'sara', 'none');
    if (($ask['work_date'] ?? null) === 'tomorrow') {
        $ask['work_date'] = now('Asia/Kolkata')->addDay()->format('Y-m-d');
    }
    $fields = array_filter(followUpFields($studio, $lead, $who, $ask), fn (mixed $value): bool => $value !== null);

    Desk::as($this, $studio, $who);
    $refusal = $this->postJson(Desk::APP.$page, $fields)->assertStatus(422);

    expect(collect($refusal->json('errors'))->only(['task_type', 'kind'])->flatten()->all())->toContain(LeadWork::NOT_A_SITE_VISIT)
        ->and(followUpTasks($lead))->toBeEmpty();

    // The same refusal reaches the member who used the form in the browser.
    $this->from($lead->url)->post(Desk::APP.$page, $fields)->assertRedirect($lead->url);
    expect(followUpTasks($lead))->toBeEmpty();
})->with('follow-up pages')->with('ways of asking for a site visit')->with(['sara', 'mona', 'owner']);

test('every follow-up type is saved as a reminder with no location', function (string $page, string $type, ?string $kind) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Reminder Lead', 'sara', 'none');

    Desk::as($this, $studio, 'sara');
    $this->postJson(Desk::APP.$page, followUpFields($studio, $lead, 'sara', ['task_type' => $type, 'title' => 'Ring the client'] + ($kind === null ? [] : ['kind' => $kind])))
        ->assertSuccessful();

    $tasks = followUpTasks($lead);
    expect($tasks)->toHaveCount(1)
        ->and($tasks[0]->kind)->toBe('follow_up')
        ->and($tasks[0]->task_type)->toBe($type)
        ->and($tasks[0]->location)->toBeNull()
        ->and($tasks[0]->location_lat)->toBeNull()
        ->and($tasks[0]->visit_review_state)->toBeNull();
})->with('follow-up pages')->with(array_keys(LeadWork::FOLLOW_UP_TYPES))->with(['no kind sent' => [null], 'the follow-up kind sent' => ['follow_up']]);

test('a follow-up with no type at all is still a plain reminder', function (string $page) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Reminder Lead', 'sara', 'none');

    Desk::as($this, $studio, 'sara');
    $this->postJson(Desk::APP.$page, followUpFields($studio, $lead, 'sara', ['notes' => 'Ask about the budget']))->assertSuccessful();

    expect(followUpTasks($lead)->pluck('kind')->all())->toBe(['follow_up']);
})->with('follow-up pages');

test('a follow-up cannot carry a place: every location field is refused', function (string $page, array $place, string $field) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Reminder Lead', 'sara', 'none');

    Desk::as($this, $studio, 'sara');
    $this->postJson(Desk::APP.$page, followUpFields($studio, $lead, 'sara', ['task_type' => 'lead_follow_up'] + $place))
        ->assertStatus(422)->assertJsonValidationErrors([$field]);

    expect(followUpTasks($lead))->toBeEmpty();
})->with('follow-up pages')->with([
    'an address' => [['location' => 'Flat 4B, Civil Lines'], 'location'],
    'a map point' => [['location_lat' => 25.4359, 'location_lng' => 81.8464], 'location_lat'],
    'a longitude alone' => [['location_lng' => 81.8464], 'location_lng'],
    'an address with a map point' => [['location' => 'Flat 4B', 'location_lat' => 25.4359, 'location_lng' => 81.8464], 'location'],
    'a visitor to go on behalf of' => [['on_behalf_of' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'], 'on_behalf_of'],
]);

test('the follow-up card on the lead page offers reminders only: no Site visit type and no location', function (string $who) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Reminder Lead', 'sara', 'none');

    Desk::as($this, $studio, $who);
    $form = followUpForm($this->get($lead->url)->assertOk(), 'lead-follow-up-form');

    preg_match_all('/<option value="([a-z_]+)"/', $form, $options);
    expect(array_values(array_intersect($options[1], array_keys(LeadWork::TASK_TYPES))))->toBe(['lead_follow_up', 'call', 'whatsapp', 'other'])
        ->and($form)->not->toContain('site_visit')
        ->and($form)->not->toContain('Site visit')
        ->and($form)->not->toContain('name="location')
        ->and($form)->not->toContain('data-work-task-type')
        ->and($form)->toContain('Save follow-up');
})->with(['sara', 'mona', 'owner']);

test('the follow-up and work pages offer no Site visit type and no property location when a task is made', function (string $page, string $who) {
    $studio = Desk::studio($this);
    Desk::lead($studio, 'Reminder Lead', 'sara', 'none');

    Desk::as($this, $studio, $who);
    $form = followUpForm($this->get(Desk::APP.$page.'?new_task=1')->assertOk(), 'new-work-form');

    expect($form)->not->toContain('site_visit')
        ->and($form)->not->toContain('Site visit')
        ->and($form)->not->toContain('Property location')
        ->and($form)->not->toContain('name="location')
        ->and($form)->toContain('name="task_type"');
})->with('follow-up pages')->with(['sara', 'mona', 'owner']);

test('a site visit is still scheduled the proper way, and that is the only way one is made', function (string $who, string $way) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Visit Lead', 'sara', 'none');

    Desk::as($this, $studio, $who);
    $fields = ['kind' => 'site_visit', 'starts_at' => now('Asia/Kolkata')->addDays(2)->format('Y-m-d\TH:i'), 'tz' => 'Asia/Kolkata',
        'location' => 'Flat 4B, Civil Lines', 'request_key' => (string) Str::uuid()];
    $response = $way === 'the lead page card'
        ? $this->postJson($lead->url.'/tasks', $fields)
        : $this->postJson(Desk::APP.'/site-visits', ['lead' => $lead->public_id] + $fields);
    $response->assertSuccessful();

    $tasks = followUpTasks($lead);
    expect($tasks)->toHaveCount(1)
        ->and($tasks[0]->kind)->toBe('site_visit')
        ->and($tasks[0]->location)->toBe('Flat 4B, Civil Lines');
})->with([
    'Sales, on the lead page card' => ['sara', 'the lead page card'],
    'Manager, on the lead page card' => ['mona', 'the lead page card'],
    'Owner, on the lead page card' => ['owner', 'the lead page card'],
    'Owner, in the Site Visits module' => ['owner', 'the Site Visits module'],
    'Site Visitor Lead, in the Site Visits module' => ['lila', 'the Site Visits module'],
]);

test('the Site Visits module schedules visits only for those who run it', function (string $who) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Visit Lead', 'sara', 'none');

    Desk::as($this, $studio, $who);
    $this->postJson(Desk::APP.'/site-visits', ['lead' => $lead->public_id, 'starts_at' => now('Asia/Kolkata')->addDays(2)->format('Y-m-d\TH:i'),
        'tz' => 'Asia/Kolkata', 'location' => 'Flat 4B, Civil Lines', 'request_key' => (string) Str::uuid()])->assertForbidden();

    expect(followUpTasks($lead))->toBeEmpty();
})->with(['sara', 'sohan', 'mona', 'esha', 'bela', 'vik']);
test('a site visit without a location is refused, while a follow-up needs none', function () {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Visit Lead', 'sara', 'none');

    Desk::as($this, $studio, 'sara');
    $when = now('Asia/Kolkata')->addDays(2)->format('Y-m-d\TH:i');
    $this->postJson($lead->url.'/tasks', ['kind' => 'site_visit', 'starts_at' => $when, 'tz' => 'Asia/Kolkata', 'request_key' => (string) Str::uuid()])
        ->assertStatus(422)->assertJsonValidationErrors(['location']);
    $this->postJson($lead->url.'/tasks', ['kind' => 'follow_up', 'assignee' => $studio['sara']->public_id, 'starts_at' => $when, 'tz' => 'Asia/Kolkata',
        'request_key' => (string) Str::uuid()])->assertSuccessful();

    expect(followUpTasks($lead)->pluck('kind')->all())->toBe(['follow_up']);
});

test('when the client will answer later, the visitor leaves a follow-up for Sales and no second visit', function (string $handler, string $owes) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Later Lead', $handler, 'none');
    $callAt = now('Asia/Kolkata')->addDays(2)->format('Y-m-d').'T11:30';

    Desk::visitAt($this, $studio, $lead, 'submitted', ['boq_answer' => 'later', 'boq_follow_up_at' => $callAt]);

    $tasks = followUpTasks($lead);
    $reminder = $tasks->firstWhere('kind', 'follow_up');
    expect($tasks->where('kind', 'site_visit'))->toHaveCount(1)
        ->and($tasks->where('kind', 'follow_up'))->toHaveCount(1)
        ->and($reminder->location)->toBeNull()
        ->and($reminder->location_lat)->toBeNull()
        ->and((int) $reminder->assignee_id)->toBe((int) $studio[$owes]->id)
        ->and($reminder->title)->toContain('BOQ decision');
})->with([
    'the lead has a salesperson' => ['sara', 'sara'],
    'another salesperson' => ['sohan', 'sohan'],
    'nobody handles the lead' => ['nobody', 'owner'],
]);

test('with no visit required, Sales sets a follow-up for the client to confirm and no visit appears', function (string $type) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'No Visit Lead', 'sara', 'none');
    Desk::noVisit($studio, $lead);

    Desk::as($this, $studio, 'sara');
    $this->post(Desk::APP.'/follow-ups', followUpFields($studio, $lead, 'sara', ['work_form' => 'lead-follow-up', 'task_type' => $type,
        'title' => 'Client confirms the BOQ in two days']))->assertRedirect($lead->url.'#lead-follow-ups');

    $tasks = followUpTasks($lead);
    expect($tasks->pluck('kind')->all())->toBe(['follow_up'])
        ->and($tasks[0]->location)->toBeNull();
    $this->get($lead->url)->assertOk()->assertSee('Client confirms the BOQ in two days');
    $this->get($lead->url.'?tab=site_visit')->assertOk()->assertSee('No visit required');
})->with(['lead_follow_up', 'call', 'whatsapp', 'other']);
