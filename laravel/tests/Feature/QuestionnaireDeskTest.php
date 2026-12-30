<?php

// Call questionnaires: the builder's list and the client's public page.
//
//   Archive / Restore ... returns to the list the form came from: a call questionnaire to Call Questionnaires
//                         (Archived / Published), a website form to Lead Forms.
//   Public page ......... a refused answer names the question by its label, never by its key.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const QD_APP = 'http://app.atelier.test';
const QD_FORMS = 'http://forms.atelier.test';
const QD_FIELDS = "Flat type | text | required\nCarpet area (sq ft) | number | required\nPossession date | date\nBudget band | select | required | Economy, Premium\nAnything else | textarea\nSite address | location";

/**
 * A studio with its owner signed in and one published form of the given kind.
 *
 * @return Closure(string): array{fixture: array<string, mixed>, form: object}
 */
function questionnaireDesk(): Closure
{
    return function (string $kind): array {
        $this->withCredentials();
        $fixture = $this->entitlementFixture();
        app(TenantContext::class)->set((int) $fixture['tenant']->id);
        $form = app(LeadForms::class)->publish(['kind' => $kind, 'title' => 'Desk '.$kind, 'fields' => app(LeadFormSchema::class)->fields(QD_FIELDS)]);
        $this->signIntoPanel($fixture['user']);

        return ['fixture' => $fixture, 'form' => $form];
    };
}

test('archiving and restoring a form returns to the list it belongs to', function (string $kind, string $archivedList, string $publishedList) {
    $desk = questionnaireDesk()->call($this, $kind);
    $id = $desk['form']->public_id;

    $this->patch(QD_APP.'/lead-forms/'.$id.'/archive')->assertRedirect(QD_APP.$archivedList);
    expect(DB::table('lead_forms')->where('public_id', $id)->value('archived_at'))->not->toBeNull();
    $this->get(QD_APP.$archivedList)->assertOk()->assertSee('Desk '.$kind)->assertSee('Form archived.');
    $this->get(QD_APP.$publishedList)->assertOk()->assertDontSee('Desk '.$kind);

    $this->patch(QD_APP.'/lead-forms/'.$id.'/restore')->assertRedirect(QD_APP.$publishedList);
    expect(DB::table('lead_forms')->where('public_id', $id)->value('archived_at'))->toBeNull();
    $this->get(QD_APP.$publishedList)->assertOk()->assertSee('Desk '.$kind)->assertSee('Form restored.');
    $this->get(QD_APP.$archivedList)->assertOk()->assertDontSee('Desk '.$kind);
})->with([
    'call questionnaire' => ['questionnaire', '/call-questionnaires/archived', '/call-questionnaires'],
    'website lead form' => ['lead', '/lead-forms?status=archived', '/lead-forms'],
]);

test('archive and restore answer JSON callers as before and act once', function (string $kind) {
    $desk = questionnaireDesk()->call($this, $kind);
    $id = $desk['form']->public_id;

    $this->patchJson(QD_APP.'/lead-forms/'.$id.'/archive')->assertOk()->assertExactJson(['archived' => true]);
    $this->patchJson(QD_APP.'/lead-forms/'.$id.'/archive')->assertOk();
    expect(DB::table('lead_forms')->where('public_id', $id)->value('archived_at'))->not->toBeNull();
    $this->patchJson(QD_APP.'/lead-forms/'.$id.'/restore')->assertOk()->assertExactJson(['restored' => true]);
    $this->patchJson(QD_APP.'/lead-forms/'.$id.'/restore')->assertOk();
    expect(DB::table('lead_forms')->where('public_id', $id)->value('archived_at'))->toBeNull();
})->with(['questionnaire', 'lead']);

test('a role that cannot build questionnaires cannot archive or restore one, and another studio gets 404', function (string $role) {
    $desk = questionnaireDesk()->call($this, 'questionnaire');
    $id = $desk['form']->public_id;
    $tenant = (int) $desk['fixture']['tenant']->id;

    DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $desk['fixture']['user']->id)->update(['role' => $role]);
    $this->patch(QD_APP.'/lead-forms/'.$id.'/archive')->assertForbidden();
    $this->patch(QD_APP.'/lead-forms/'.$id.'/restore')->assertForbidden();
    $this->get(QD_APP.'/call-questionnaires')->assertForbidden();
    expect(DB::table('lead_forms')->where('public_id', $id)->value('archived_at'))->toBeNull();

    $other = $this->entitlementFixture();
    $this->signIntoPanel($other['user']);
    $this->patch(QD_APP.'/lead-forms/'.$id.'/archive')->assertNotFound();
    $this->patch(QD_APP.'/lead-forms/'.$id.'/restore')->assertNotFound();
    expect(DB::table('lead_forms')->where('public_id', $id)->value('archived_at'))->toBeNull();
})->with(['sales', 'site_visitor_lead', 'site_visitor', 'boq_lead', 'estimator', 'viewer']);

/**
 * A questionnaire shared with a lead; returns the public address and its token.
 *
 * @return Closure(): array{url: string, token: string, lead: object}
 */
function sharedQuestionnaire(): Closure
{
    return function (): array {
        $desk = questionnaireDesk()->call($this, 'questionnaire');
        $lead = app(LeadDirectory::class)->record(['name' => 'Questionnaire Client', 'phone' => '+919876501777', 'source' => 'manual'], (string) Str::uuid(), null);
        $link = $this->postJson(QD_APP.'/leads/'.$lead->public_id.'/questionnaires', ['form' => $desk['form']->public_id])->assertCreated()->json('url');
        $this->withHeaders(['Origin' => QD_FORMS]);

        return ['url' => QD_FORMS.'/q/'.basename((string) parse_url($link, PHP_URL_PATH)), 'token' => (string) parse_url($link, PHP_URL_FRAGMENT), 'lead' => $lead];
    };
}

const QD_VALID = ['field_1' => '3BHK', 'field_2' => '1250.5', 'field_3' => '2027-03-01', 'field_4' => 'Premium', 'field_5' => 'Near the park', 'field_6' => 'Flat 4, Civil Lines'];

test('a refused answer on the public questionnaire names the question by its label', function (array $change, string $key, string $label) {
    $shared = sharedQuestionnaire()->call($this);
    // "LONG:251" stands for 251 characters.
    $change = array_map(fn ($v) => is_string($v) && str_starts_with($v, 'LONG:') ? str_repeat('x', (int) substr($v, 5)) : $v, $change);

    $response = $this->postJson($shared['url'].'/answers', ['token' => $shared['token'], 'answers' => array_filter(array_replace(QD_VALID, $change), fn ($v) => $v !== null)])
        ->assertStatus(422)->assertJsonValidationErrors(['answers.'.$key]);

    $message = (string) ($response->json('errors')['answers.'.$key][0] ?? '');
    expect($message)->toContain('"'.$label.'"')->not->toContain('field_')->not->toContain('answers.');
    expect(DB::table('lead_form_responses')->count())->toBe(0);
})->with([
    'required text left empty' => [['field_1' => ''], 'field_1', 'Flat type'],
    'required text missing' => [['field_1' => null], 'field_1', 'Flat type'],
    'text over 250 characters' => [['field_1' => 'LONG:251'], 'field_1', 'Flat type'],
    'number that is a word' => [['field_2' => 'twelve'], 'field_2', 'Carpet area (sq ft)'],
    'negative number' => [['field_2' => '-5'], 'field_2', 'Carpet area (sq ft)'],
    'required number missing' => [['field_2' => null], 'field_2', 'Carpet area (sq ft)'],
    'date in another format' => [['field_3' => '01/03/2027'], 'field_3', 'Possession date'],
    'date that does not exist' => [['field_3' => '2027-02-31'], 'field_3', 'Possession date'],
    'choice that is not offered' => [['field_4' => 'Luxury'], 'field_4', 'Budget band'],
    'required choice left empty' => [['field_4' => ''], 'field_4', 'Budget band'],
    'details over 4000 characters' => [['field_5' => 'LONG:4001'], 'field_5', 'Anything else'],
    'address over 250 characters' => [['field_6' => 'LONG:251'], 'field_6', 'Site address'],
]);

test('valid answers are received once, show on the lead, and a dead link answers 404', function () {
    $shared = sharedQuestionnaire()->call($this);
    $payload = ['token' => $shared['token'], 'answers' => QD_VALID];

    $this->postJson($shared['url'].'/fields', ['token' => $shared['token']])->assertOk()->assertJsonPath('already_submitted', false)->assertJsonCount(6, 'fields');
    $this->postJson($shared['url'].'/answers', $payload)->assertOk()->assertJsonPath('received', true);
    $this->postJson($shared['url'].'/answers', $payload)->assertOk();
    expect(DB::table('lead_form_responses')->count())->toBe(1);
    $this->postJson($shared['url'].'/fields', ['token' => $shared['token']])->assertOk()->assertJsonPath('already_submitted', true)->assertJsonCount(0, 'fields');

    $this->postJson($shared['url'].'/answers', ['token' => str_repeat('a', 64), 'answers' => QD_VALID])->assertNotFound();
    $this->postJson($shared['url'].'/answers', ['token' => 'short', 'answers' => QD_VALID])->assertNotFound();
    $this->withHeaders(['Origin' => 'http://evil.example'])->postJson($shared['url'].'/answers', $payload)->assertForbidden();

    $this->withHeaders(['Origin' => QD_APP]);
    $this->followingRedirects()->get(QD_APP.'/leads/'.$shared['lead']->public_id.'?tab=requirements')->assertOk()
        ->assertSee('Carpet area (sq ft)')->assertSee('1250.5')->assertSee('Flat 4, Civil Lines');

    DB::table('lead_questionnaire_shares')->update(['revoked_at' => now()]);
    $this->withHeaders(['Origin' => QD_FORMS])->postJson($shared['url'].'/fields', ['token' => $shared['token']])->assertNotFound();
});

test('"Manage templates" on the lead page is offered only to someone who can open the questionnaire builder', function (string $who, bool $offered) {
    $studio = BoqDeskFixture::studio($this);
    $lead = BoqDeskFixture::lead($studio, 'Template Link Client', 'sara', 'none');
    app(TenantContext::class)->set((int) $studio['tenant']);
    app(LeadForms::class)->publish(['kind' => 'questionnaire', 'title' => 'Sales brief', 'fields' => app(LeadFormSchema::class)->fields(QD_FIELDS)]);
    BoqDeskFixture::as($this, $studio, $who);

    $page = $this->get($lead->url.'?tab=requirements')->assertOk()->assertSee('Generate share link')->assertSee('Sales brief');
    $offered ? $page->assertSee('Manage templates') : $page->assertDontSee('Manage templates');
    // The link and the page behind it always agree: never a link to a refused page.
    $this->get(QD_APP.'/call-questionnaires')->assertStatus($offered ? 200 : 403);
})->with([
    'owner' => ['owner', true],
    'manager' => ['mona', false],
    'the lead\'s salesperson' => ['sara', false],
]);

test('questionnaire times come from the app clock, whatever time zone the database server keeps', function (string $serverZone) {
    // The database default would write the server's own wall clock; the app reads every time as UTC.
    DB::statement("SET time_zone = '".$serverZone."'");
    $this->travelTo(CarbonImmutable::parse('2026-07-15 12:00:00', 'UTC'));
    $shared = sharedQuestionnaire()->call($this);
    $this->postJson($shared['url'].'/answers', ['token' => $shared['token'], 'answers' => QD_VALID])->assertOk();

    expect((string) DB::table('lead_form_responses')->orderByDesc('id')->value('created_at'))->toBe('2026-07-15 12:00:00')
        ->and((string) DB::table('lead_questionnaire_shares')->orderByDesc('id')->value('created_at'))->toBe('2026-07-15 12:00:00')
        ->and((string) DB::table('lead_form_versions')->orderByDesc('id')->value('created_at'))->toBe('2026-07-15 12:00:00');

    // 12:00 UTC is 5:30 pm in India: that is what the lead page and the bell show.
    $this->withHeaders(['Origin' => QD_APP]);
    $this->followingRedirects()->get(QD_APP.'/leads/'.$shared['lead']->public_id.'?tab=requirements')->assertOk()->assertSee('15 Jul 2026, 5:30 pm');
    $this->get(QD_APP.'/notifications/feed')->assertOk()->assertSee('15 Jul, 5:30 pm')->assertSee('filled the questionnaire');
    DB::statement("SET time_zone = '+00:00'");
})->with(['+00:00', '+05:30', '-08:00']);
