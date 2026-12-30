<?php

// Requirements tab of a lead: the ready-made questionnaires apart from the studio's own, what was sent and what became
// of it, and the answers. The Call Questionnaires page uses the same two groups.

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Crm\ReadyQuestionnaires;
use App\Support\FormAnswer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\BoqDeskFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const LQ_BRIEF = 'ready-requirements-brief';

/** @return array{studio: array<string, mixed>, lead: object, own: object} a studio with one questionnaire of its own and a lead of Sara */
function questionnaireLead(mixed $test, string $client = 'Meera Kapoor'): array
{
    $studio = BoqDeskFixture::studio($test);
    $lead = BoqDeskFixture::lead($studio, $client, 'sara', 'none');
    $own = BoqDeskFixture::inStudio($studio, fn (): object => app(LeadForms::class)->publish(['kind' => 'questionnaire', 'title' => 'Kitchen wishes',
        'fields' => app(LeadFormSchema::class)->fields("Shape | text | required\nMove-in date | date\nPlatform | text")]));

    return ['studio' => $studio, 'lead' => $lead, 'own' => $own];
}

function sendQuestionnaire(mixed $test, object $lead, string $form): object
{
    $link = $test->postJson($lead->url.'/questionnaires', ['form' => $form])->assertCreated()->json('url');
    $share = DB::table('lead_questionnaire_shares')->where('lead_id', $lead->id)->latest('id')->first();
    $share->token = (string) parse_url($link, PHP_URL_FRAGMENT);

    return $share;
}

function answerQuestionnaire(object $share, array $answers): void
{
    DB::table('lead_form_responses')->insert(['tenant_id' => $share->tenant_id, 'lead_id' => $share->lead_id, 'version_id' => $share->version_id, 'share_id' => $share->id,
        'submission_key' => hash('sha256', $share->public_id), 'fingerprint' => hash('sha256', json_encode($answers)), 'answers' => json_encode($answers), 'created_at' => now()]);
}

test('nothing sent yet: both groups are offered and the lists say so', function () {
    ['studio' => $studio, 'lead' => $lead] = questionnaireLead($this);
    BoqDeskFixture::as($this, $studio, 'sara');

    $page = $this->get($lead->url.'/requirements')->assertOk()
        ->assertSeeInOrder(['Ready-made', 'Interior design requirements', 'Project requirements brief', 'Follow-up qualification', 'Made by your studio', 'Kitchen wishes', 'Generate share link'])
        ->assertSee('Nothing sent yet.')->assertSee('No questionnaire answers received yet.')->assertDontSee('New link');
    expect(array_column($page->viewData('questionnaireChoices')['ready'], 'value'))->toBe(array_keys(ReadyQuestionnaires::forLeads()))
        ->and(DB::table('lead_forms')->where('tenant_id', $studio['tenant'])->whereIn('id', DB::table('lead_form_versions')->where('title', 'Project requirements brief')->select('form_id'))->count())->toBe(0);
});

test('a ready-made one is copied for the studio once, and an edited copy is the studio\'s own', function () {
    ['studio' => $studio, 'lead' => $lead] = questionnaireLead($this);
    ['studio' => $otherStudio, 'lead' => $otherLead] = questionnaireLead($this, 'Other Client');
    $copies = fn (array $desk): int => DB::table('lead_forms as f')->join('lead_form_versions as v', fn ($join) => $join->on('v.form_id', '=', 'f.id')->on('v.revision', '=', 'f.revision'))
        ->where('f.tenant_id', $desk['tenant'])->where('v.title', 'Project requirements brief')->count();
    BoqDeskFixture::as($this, $studio, 'sara');
    sendQuestionnaire($this, $lead, LQ_BRIEF);
    sendQuestionnaire($this, $lead, LQ_BRIEF);
    $this->postJson($lead->url.'/questionnaires', ['form' => 'ready-unknown'])->assertNotFound();
    expect($copies($studio))->toBe(1)->and($copies($otherStudio))->toBe(0);

    $brief = fn (): array => collect($this->get($lead->url.'/requirements')->assertOk()->viewData('questionnaireChoices')['ready'])->firstWhere('title', 'Project requirements brief');
    $copy = $brief();
    expect($copy['sent'])->toBe(2)->and($copy['value'])->not->toBe(LQ_BRIEF);
    sendQuestionnaire($this, $lead, $copy['value']);
    expect($brief()['sent'])->toBe(3);

    // A call makes its own copy; it is the same entry of the list.
    BoqDeskFixture::inStudio($studio, function () use ($studio, $lead): void {
        $form = app(LeadForms::class)->publish(['kind' => 'questionnaire', 'title' => 'Project requirements brief', 'fields' => app(LeadFormSchema::class)->fields(LeadFormSchema::BRIEF)]);
        app(LeadForms::class)->share($lead->public_id, $form, $studio['sara']->user->id, hash('sha256', 'call'));
    });
    $choices = $this->get($lead->url.'/requirements')->assertOk()->assertSee('with a call')->viewData('questionnaireChoices');
    expect(array_column($choices['ready'], 'sent', 'title')['Project requirements brief'])->toBe(4)->and(array_column($choices['own'], 'title'))->toBe(['Kitchen wishes']);

    BoqDeskFixture::inStudio($studio, fn () => app(LeadForms::class)->publish(['kind' => 'questionnaire', 'title' => 'Project requirements brief',
        'fields' => app(LeadFormSchema::class)->fields(LeadFormSchema::BRIEF."\nPets at home | text")], $copy['value'], 1));
    $choices = $this->get($lead->url.'/requirements')->assertOk()->viewData('questionnaireChoices');
    expect(array_column($choices['own'], 'title'))->toEqualCanonicalizing(['Kitchen wishes', 'Project requirements brief']);

    BoqDeskFixture::as($this, $otherStudio, 'sara');
    $this->get($otherLead->url.'/requirements')->assertOk()->assertSee('Nothing sent yet.');
});

test('the sent list says what became of each questionnaire', function (string $state, ?Closure $happened, string $badge, array $offered, array $gone) {
    ['studio' => $studio, 'lead' => $lead, 'own' => $own] = questionnaireLead($this);
    BoqDeskFixture::as($this, $studio, 'sara');
    $share = sendQuestionnaire($this, $lead, $own->public_id);
    $happened?->call($this, $share);

    $page = $this->get($lead->url.'/requirements')->assertOk()
        ->assertSee('data-share-state="'.$state.'"', false)->assertSeeInOrder(['Sent to the client', 'Kitchen wishes', $badge, 'by Sara Sales'])->assertDontSee($share->token);
    foreach ($offered as $text) {
        $page->assertSee($text);
    }
    foreach ($gone as $text) {
        $page->assertDontSee($text);
    }
})->with([
    'waiting' => ['waiting', null, 'Waiting for answer', ['Active link', 'Revoke link', 'New link'], ['Read answers']],
    'answered' => ['answered', fn (object $share) => answerQuestionnaire($share, ['field_1' => 'L-shaped']), 'Answered', ['Read answers', 'L-shaped', 'Left empty: Move-in date, Platform'], ['Revoke link', 'New link']],
    'answered, then the week ended' => ['answered', function (object $share): void {
        answerQuestionnaire($share, ['field_1' => 'L-shaped']);
        DB::table('lead_questionnaire_shares')->where('id', $share->id)->update(['expires_at' => now()->subDay()]);
    }, 'Answered', ['Read answers'], ['Revoke link', 'New link']],
    'expired' => ['expired', fn (object $share) => DB::table('lead_questionnaire_shares')->where('id', $share->id)->update(['expires_at' => now()->subMinute()]), 'Expired', ['without an answer', 'New link'], ['Revoke link', 'Read answers']],
    'revoked' => ['revoked', function (object $share): void {
        $lead = BoqDeskFixture::APP.'/leads/'.DB::table('leads')->where('id', $share->lead_id)->value('url_reference');
        $this->from($lead.'/requirements')->delete($lead.'/questionnaires/'.$share->public_id)->assertRedirect($lead.'/requirements');
    }, 'Revoked', ['can no longer open it', 'New link'], ['Active link', 'Read answers']],
    'its template was archived' => ['revoked', fn (object $share) => BoqDeskFixture::inStudio(['tenant' => (int) $share->tenant_id], fn () => app(LeadForms::class)->setArchived(
        DB::table('lead_forms')->whereIn('id', DB::table('lead_form_versions')->where('id', $share->version_id)->select('form_id'))->value('public_id'), true)), 'Revoked', ['can no longer open it'], ['New link', 'Revoke link']],
]);

test('answers are readable while the saved ones stay as they came', function () {
    ['studio' => $studio, 'lead' => $lead, 'own' => $own] = questionnaireLead($this);
    BoqDeskFixture::as($this, $studio, 'sara');
    answerQuestionnaire(sendQuestionnaire($this, $lead, $own->public_id), ['field_1' => 'l_shaped', 'field_2' => '2027-03-05', 'field_3' => 'amazon,_flipkart,_meesho']);
    DB::table('leads')->where('id', $lead->id)->update(['requirements' => "why_join: to_start_online_selling\nwhere: other_delhi/ncr"]);

    foreach (['/requirements', ''] as $tab) {
        $this->get($lead->url.$tab)->assertOk()->assertSee('To start online selling')->assertSee('Other delhi/ncr')->assertSee('Amazon, flipkart, meesho')
            ->assertSee('L shaped')->assertDontSee('other_delhi/ncr</span>', false);
    }
    $this->get($lead->url.'/requirements')->assertSee('<time datetime="2027-03-05">5 Mar 2027</time>', false)->assertSee('3 of 3 answered');
    expect(json_decode(DB::table('lead_form_responses')->where('lead_id', $lead->id)->value('answers'), true)['field_3'])->toBe('amazon,_flipkart,_meesho');
});

test('only somebody who handles the lead can see or send its questionnaires', function () {
    ['studio' => $studio, 'lead' => $lead, 'own' => $own] = questionnaireLead($this);
    ['studio' => $otherStudio, 'own' => $otherOwn] = questionnaireLead($this, 'Other Client');
    BoqDeskFixture::as($this, $studio, 'sara');
    $share = sendQuestionnaire($this, $lead, $own->public_id);
    $this->postJson($lead->url.'/questionnaires', ['form' => $otherOwn->public_id])->assertNotFound();
    $before = DB::table('lead_questionnaire_shares')->count();

    BoqDeskFixture::as($this, $studio, 'sohan');
    $this->get($lead->url.'/requirements')->assertForbidden();
    foreach ([$own->public_id, LQ_BRIEF] as $form) {
        $this->postJson($lead->url.'/questionnaires', ['form' => $form])->assertForbidden();
    }
    BoqDeskFixture::as($this, $otherStudio, 'owner');
    $this->get(BoqDeskFixture::APP.'/leads/'.$lead->public_id.'/requirements')->assertNotFound();
    $this->postJson(BoqDeskFixture::APP.'/leads/'.$lead->public_id.'/questionnaires', ['form' => LQ_BRIEF])->assertNotFound();
    $this->deleteJson(BoqDeskFixture::APP.'/leads/'.$lead->public_id.'/questionnaires/'.$share->public_id)->assertNotFound();
    BoqDeskFixture::as($this, $studio, 'vera');
    $this->postJson($lead->url.'/questionnaires', ['form' => LQ_BRIEF])->assertForbidden();
    expect(DB::table('lead_questionnaire_shares')->count())->toBe($before)->and(DB::table('lead_questionnaire_shares')->where('id', $share->id)->value('revoked_at'))->toBeNull();

    BoqDeskFixture::as($this, $studio, 'owner');
    $this->get($lead->url.'/requirements')->assertOk()->assertSee('Kitchen wishes')->assertSee('by Sara Sales')->assertDontSee('Other Client');
});

test('Call Questionnaires has the same two groups', function (string $query, array $seen, array $notSeen) {
    ['studio' => $studio, 'lead' => $lead] = questionnaireLead($this);
    BoqDeskFixture::inStudio($studio, fn () => LeadForms::ensureDefaultSiteVisitTemplates($studio['tenant']));
    BoqDeskFixture::as($this, $studio, 'sara');
    sendQuestionnaire($this, $lead, LQ_BRIEF);
    BoqDeskFixture::as($this, $studio, 'owner');

    $page = $this->get(BoqDeskFixture::APP.'/call-questionnaires'.$query)->assertOk()->assertSeeInOrder($seen);
    foreach ($notSeen as $text) {
        $page->assertDontSee($text);
    }
    expect(substr_count($page->getContent(), 'forms-group-row'))->toBe(count(array_intersect($seen, ['Ready-made', 'Made by your studio'])));
})->with([
    'all' => ['', ['Ready-made', 'Interior design requirements', 'Follow-up qualification', 'Project requirements brief', 'Full Home / Room BOQ', 'Made by your studio', 'Kitchen wishes'], []],
    'for leads' => ['?usage=lead', ['Ready-made', 'Interior design requirements', 'Project requirements brief', 'Made by your studio', 'Kitchen wishes'], ['Full Home / Room BOQ']],
    'for site visits' => ['?usage=site_visit', ['Ready-made', 'Full Home / Room BOQ'], ['Interior design requirements', 'Kitchen wishes', 'Made by your studio']],
    'search in the ready-made ones' => ['?search=follow-up', ['Ready-made', 'Follow-up qualification'], ['Kitchen wishes', 'Interior design requirements']],
    'search in the own ones' => ['?search=kitchen+wishes', ['Made by your studio', 'Kitchen wishes'], ['Ready-made']],
    'nothing archived' => ['/archived', ['No archived forms found.'], ['Ready-made', 'Made by your studio']],
]);

test('a stored key reads as words, anything a person typed stays', function (mixed $saved, string $question, string $shown) {
    expect(FormAnswer::readable($saved, $question))->toBe($shown);
})->with([
    'key' => ['to_start_online_selling', 'Why', 'To start online selling'],
    'key with a slash' => ['other_delhi/ncr', 'Where', 'Other delhi/ncr'],
    'several keys' => ['amazon,_flipkart,_meesho', 'Platform', 'Amazon, flipkart, meesho'],
    'one word' => ['dwarka', 'Where', 'dwarka'],
    'typed text' => ['Flat 4_B, Civil Lines', 'Address', 'Flat 4_B, Civil Lines'],
    'email' => ['meera_k@example.test', 'Email', 'meera_k@example.test'],
    'web address' => ['https://example.test/my_flat', 'Page', 'https://example.test/my_flat'],
    'file' => ['floor_plan.pdf', 'Plan', 'floor_plan.pdf'],
    'user name' => ['meera_interiors', 'instagram_handle', 'meera_interiors'],
    'capitals' => ['BHK_3', 'Size', 'BHK_3'],
    'list of answers' => [['L-shaped', 'Island'], 'Shape', 'L-shaped, Island'],
    'only underscores' => ['___', 'Any', '___'],
    'nothing' => [null, 'Any', ''],
]);
