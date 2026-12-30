<?php

/*
 * What Sales gathered goes to the BOQ team with the lead: once BOQ is on, the lead's page in the BOQ module
 * carries the hand-over, the project profile and requirements, the questionnaire answers and the remarks
 * written after calls and conversations. Reading only; marketing and tracking details stay with Sales.
 */

use App\Domain\Crm\BoqRequests;
use App\Domain\Crm\LeadDirectory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** A lead with BOQ on and given to Esha, with the intake details and requirement text put on it. */
function briefLead(array $studio, array $intake = [], ?string $requirements = null, string $name = 'Brief Lead'): object
{
    $lead = Desk::lead($studio, $name);
    Desk::give($studio, $lead, 'esha');
    DB::table('leads')->where('id', $lead->id)->update(['intake' => $intake === [] ? null : json_encode($intake), 'requirements' => $requirements]);

    return $lead;
}

/** One card of the page by its marker, as text without tags: a label and its value read as two words. */
function briefCard(TestResponse $page, string $marker): string
{
    expect(preg_match('/<section[^>]*'.preg_quote($marker, '/').'.*?<\/section>/s', (string) $page->getContent(), $card))->toBe(1);

    return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $card[0])))));
}

/** A questionnaire answered for the lead. */
function briefAnswered(array $studio, object $lead, string $title, array $fields, array $answers): void
{
    $form = DB::table('lead_forms')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'kind' => 'questionnaire',
        'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $version = DB::table('lead_form_versions')->insertGetId(['tenant_id' => $studio['tenant'], 'form_id' => $form, 'revision' => 1, 'title' => $title,
        'fields' => json_encode($fields), 'origins' => '[]', 'theme' => 'light']);
    DB::table('lead_form_responses')->insert(['tenant_id' => $studio['tenant'], 'lead_id' => $lead->id, 'version_id' => $version,
        'submission_key' => hash('sha256', (string) Str::uuid()), 'fingerprint' => hash('sha256', (string) Str::uuid()), 'answers' => json_encode($answers)]);
}

/** Sara writes a conversation note on the lead. */
function briefSay(TestCase $test, array $studio, object $lead, string $channel, string $notes, string $who = 'sara'): void
{
    Desk::as($test, $studio, $who);
    $test->postJson(Desk::APP.'/leads/'.$lead->public_id.'/conversations', ['channel' => $channel, 'notes' => $notes, 'request_key' => (string) Str::uuid()])->assertSuccessful();
}

/** Sara saves a connected call on the lead. */
function briefCall(TestCase $test, array $studio, object $lead, string $disposition, string $notes): void
{
    Desk::as($test, $studio, 'sara');
    $test->postJson(Desk::APP.'/leads/'.$lead->public_id.'/call-outcome', ['form' => 'call-outcome', 'connection' => 'Connected', 'disposition' => $disposition,
        'notes' => $notes, 'follow_up_preset' => 'none', 'request_key' => (string) Str::uuid()])->assertOk();
}

dataset('readers of the brief', ['esha', 'bela', 'mona', 'owner', 'vera']);

// ---------------------------------------------------------------------------------------------------------------
// 1. Requirements: project profile, requirement lines, the salesperson's note
// ---------------------------------------------------------------------------------------------------------------

test('the project profile shows each detail a BOQ is built on', function (string $key, string $value, string $label, string $shown) {
    $studio = Desk::studio($this);
    $lead = briefLead($studio, [$key => $value]);

    Desk::as($this, $studio, 'esha');
    $card = briefCard($this->get($lead->boqUrl.'/requirements')->assertOk(), 'data-boq-brief-profile');

    expect($card)->toContain($label.' '.$shown)->not->toContain('No project profile recorded');
})->with([
    'service' => ['service', 'Full home interior', 'Service', 'Full home interior'],
    'property type' => ['property_type', '3BHK apartment', 'Property type', '3BHK apartment'],
    'property area' => ['property_area', '1450 sq ft', 'Property area', '1450 sq ft'],
    'property address' => ['property_address', 'Flat 4B, Civil Lines', 'Property address', 'Flat 4B, Civil Lines'],
    'city' => ['city', 'Prayagraj', 'City', 'Prayagraj'],
    'budget as a number' => ['budget', '750000', 'Budget', '₹7,50,000'],
    'budget in the client\'s words' => ['budget', '7 to 8 lakh', 'Budget', '7 to 8 lakh'],
    'a small budget' => ['budget', '900', 'Budget', '₹900'],
]);

test('the project profile leaves out what is empty and everything that is marketing or tracking', function (array $intake, array $absent) {
    $studio = Desk::studio($this);
    $lead = briefLead($studio, $intake + ['city' => 'Prayagraj']);

    Desk::as($this, $studio, 'esha');
    $page = $this->get($lead->boqUrl.'/requirements')->assertOk();
    $card = briefCard($page, 'data-boq-brief-profile');

    expect($card)->toContain('City Prayagraj');
    foreach ($absent as $text) {
        $page->assertDontSee($text);
    }
})->with([
    'blank values' => [['service' => '   ', 'property_type' => '', 'budget' => null], ['Service', 'Property type', 'Budget']],
    'a list where a value belongs' => [['service' => ['Kitchen', 'Wardrobe']], ['Service', 'Kitchen']],
    'campaign tags' => [['utm_source' => 'summer-fair-campaign', 'utm_medium' => 'paid-social', 'utm_campaign' => 'diwali-offer'], ['summer-fair-campaign', 'paid-social', 'diwali-offer']],
    'ad click ids' => [['gclid' => 'click-id-123456', 'fbclid' => 'fb-click-98765'], ['click-id-123456', 'fb-click-98765']],
    'where the lead came from' => [['source_detail' => 'Meta lead form 42', 'referrer' => 'https://ads.example.test/landing', 'landing_page' => '/offers/monsoon'], ['Meta lead form 42', 'ads.example.test', '/offers/monsoon']],
]);

test('requirement lines are read as the client gave them, form answers with their label', function () {
    $studio = Desk::studio($this);
    $lead = briefLead($studio, [], "rooms_needed: Kitchen and two wardrobes\n\nfinish-type: Laminate, matte\nClient wants soft-close hinges everywhere\n   \nNote: has a pet: avoid fabric\n<b>bold</b> & more");

    Desk::as($this, $studio, 'esha');
    $page = $this->get($lead->boqUrl.'/requirements')->assertOk();
    $card = briefCard($page, 'data-boq-brief-requirements');

    expect($card)->toContain('Rooms Needed Kitchen and two wardrobes')
        ->toContain('Finish Type Laminate, matte')
        ->toContain('Client wants soft-close hinges everywhere')
        ->toContain('Note has a pet: avoid fabric')
        ->not->toContain('No requirements written');
    // What the client typed is shown as text, never run as markup.
    $page->assertSee('&lt;b&gt;bold&lt;/b&gt; &amp; more', false)->assertDontSee('<b>bold</b>', false);
});

test('the salesperson\'s own note on the lead is passed on', function () {
    $studio = Desk::studio($this);
    $lead = briefLead($studio, ['internal_notes' => '  Client is price sensitive; decide the hardware brand first.  ']);

    Desk::as($this, $studio, 'esha');
    $card = briefCard($this->get($lead->boqUrl.'/requirements')->assertOk(), 'data-boq-brief-profile');

    expect($card)->toContain('Salesperson’s note Client is price sensitive; decide the hardware brand first.');
});

test('a lead with nothing gathered says so in every card instead of showing an empty one', function (string $reader) {
    $studio = Desk::studio($this);
    $lead = briefLead($studio);

    Desk::as($this, $studio, $reader);
    $page = $this->get($lead->boqUrl.'/requirements')->assertOk();

    expect(briefCard($page, 'data-boq-brief-profile'))->toContain('No project profile recorded on the lead.')->not->toContain('Salesperson’s note')
        ->and(briefCard($page, 'data-boq-brief-requirements'))->toContain('No requirements written on the lead.')
        ->and(briefCard($page, 'data-boq-brief-questionnaires'))->toContain('No questionnaire was answered for this lead.');
    expect(briefCard($this->get($lead->boqUrl.'/remarks')->assertOk(), 'data-boq-brief-remarks'))
        ->toContain('The salesperson has not written any remark on this lead yet.');
})->with('readers of the brief');

// ---------------------------------------------------------------------------------------------------------------
// 2. Questionnaire answers
// ---------------------------------------------------------------------------------------------------------------

test('questionnaire answers are read as question and answer, newest questionnaire first', function () {
    $studio = Desk::studio($this);
    $lead = briefLead($studio);
    briefAnswered($studio, $lead, 'First call questions', [['key' => 'style', 'label' => 'Preferred style?'], ['key' => 'rooms', 'label' => 'Which rooms?'],
        ['key' => 'pets', 'label' => 'Any pets?'], ['key' => 'when', 'label' => 'Move-in date?']],
        ['style' => 'Modern', 'rooms' => ['Kitchen', 'Master bedroom'], 'pets' => '', 'when' => null]);
    briefAnswered($studio, $lead, 'Kitchen details', [['key' => 'hob', 'label' => 'Hob or cooktop?']], ['hob' => 'Built-in hob', 'left_over' => 'not a question any more']);
    // Another lead's answers never show here.
    $other = briefLead($studio, [], null, 'Other Lead');
    briefAnswered($studio, $other, 'Other lead questions', [['key' => 'x', 'label' => 'Secret question?']], ['x' => 'Secret answer']);

    Desk::as($this, $studio, 'esha');
    $page = $this->get($lead->boqUrl.'/requirements')->assertOk();
    $card = briefCard($page, 'data-boq-brief-questionnaires');

    expect($card)->toContain('Preferred style? Modern')
        ->toContain('Which rooms? Kitchen, Master bedroom')
        ->toContain('Hob or cooktop? Built-in hob')
        // Questions left unanswered, and answers to questions no longer asked, are not listed.
        ->not->toContain('Any pets?')->not->toContain('Move-in date?')->not->toContain('not a question any more')
        ->not->toContain('Secret');
    expect(strpos($card, 'Kitchen details'))->toBeLessThan(strpos($card, 'First call questions'));
    // The tab says how many there are to read.
    expect(preg_replace('/\s+/', ' ', strip_tags((string) $page->getContent())))->toContain('Requirements2');
});

test('a questionnaire sent but not filled in says so', function () {
    $studio = Desk::studio($this);
    $lead = briefLead($studio);
    briefAnswered($studio, $lead, 'Empty form', [['key' => 'style', 'label' => 'Preferred style?']], []);

    Desk::as($this, $studio, 'bela');
    expect(briefCard($this->get($lead->boqUrl.'/requirements')->assertOk(), 'data-boq-brief-questionnaires'))
        ->toContain('Empty form')->toContain('No answers were filled in.');
});

// ---------------------------------------------------------------------------------------------------------------
// 3. Sales remarks
// ---------------------------------------------------------------------------------------------------------------

test('a conversation note reaches the BOQ team with its channel and who wrote it', function (string $channel, string $heading) {
    $studio = Desk::studio($this);
    $lead = briefLead($studio);
    briefSay($this, $studio, $lead, $channel, 'Client wants the TV unit in walnut');

    Desk::as($this, $studio, 'esha');
    $card = briefCard($this->get($lead->boqUrl.'/remarks')->assertOk(), 'data-boq-brief-remarks');

    expect($card)->toContain($heading.' Client wants the TV unit in walnut')->toContain('Sara Sales');
})->with([
    'phone' => ['phone', 'Phone'],
    'WhatsApp' => ['whatsapp', 'Whatsapp'],
    'email' => ['email', 'Email'],
    'meeting' => ['meeting', 'Meeting'],
    'other' => ['other', 'Other'],
]);

test('a call remark reaches the BOQ team with how the call went', function (string $disposition) {
    $studio = Desk::studio($this);
    $lead = briefLead($studio);
    briefCall($this, $studio, $lead, $disposition, 'Asked for a quote of the kitchen first');

    Desk::as($this, $studio, 'bela');
    $card = briefCard($this->get($lead->boqUrl.'/remarks')->assertOk(), 'data-boq-brief-remarks');

    expect($card)->toContain('Call · '.$disposition)->toContain('Asked for a quote of the kitchen first')->toContain('Sara Sales');
})->with(['Interested', 'Call Back Later']);

test('only what Sales wrote is a remark: the rest of the lead history stays out, newest remark first', function () {
    $studio = Desk::studio($this);
    $lead = briefLead($studio);
    briefSay($this, $studio, $lead, 'phone', 'First talk: wants a modular kitchen');
    briefSay($this, $studio, $lead, 'meeting', 'Second talk: add two wardrobes', 'owner');
    Desk::as($this, $studio, 'sara');
    $this->postJson(Desk::APP.'/follow-ups', ['lead' => $lead->public_id, 'assignee' => $studio['sara']->public_id, 'task_type' => 'call', 'title' => 'Ring about hardware',
        'tz' => 'Asia/Kolkata', 'starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'), 'request_key' => (string) Str::uuid()])->assertSuccessful();
    $other = briefLead($studio, [], null, 'Other Lead');
    briefSay($this, $studio, $other, 'phone', 'Remark of another lead');

    Desk::as($this, $studio, 'esha');
    $page = $this->get($lead->boqUrl.'/remarks')->assertOk();
    $card = briefCard($page, 'data-boq-brief-remarks');

    expect($card)->toContain('First talk: wants a modular kitchen')->toContain('Second talk: add two wardrobes')
        ->not->toContain('Remark of another lead')->not->toContain('Ring about hardware')
        ->not->toContain('BOQ turned on')->not->toContain('Client said yes on the call');
    expect(strpos($card, 'Second talk'))->toBeLessThan(strpos($card, 'First talk'));
    expect(preg_replace('/\s+/', ' ', strip_tags((string) $page->getContent())))->toContain('Sales remarks2');
    // The remark is shown as text.
    briefSay($this, $studio, $lead, 'other', '<script>alert(1)</script> wants <i>italic</i>');
    Desk::as($this, $studio, 'esha');
    $this->get($lead->boqUrl.'/remarks')->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
});

test('many remarks are read page by page, without losing any', function () {
    $studio = Desk::studio($this);
    $lead = briefLead($studio);
    Desk::inStudio($studio, function () use ($studio, $lead): void {
        foreach (range(1, 23) as $number) {
            app(LeadDirectory::class)->note($lead->public_id, $studio['sara']->user->id, 'lead.conversation', sprintf('Remark number %02d', $number), ['channel' => 'phone'], (string) Str::uuid());
        }
    });

    Desk::as($this, $studio, 'esha');
    $first = briefCard($this->get($lead->boqUrl.'/remarks')->assertOk(), 'data-boq-brief-remarks');
    $second = briefCard($this->get($lead->boqUrl.'/remarks?remarks_page=2')->assertOk(), 'data-boq-brief-remarks');

    expect(substr_count($first, 'Remark number'))->toBe(20)
        ->and($first)->toContain('Remark number 23')->toContain('Remark number 04')->not->toContain('Remark number 03')
        ->and(substr_count($second, 'Remark number'))->toBe(3)
        ->and($second)->toContain('Remark number 03')->toContain('Remark number 01');
});

test('a remark of a member who has left still reads, without their name', function () {
    $studio = Desk::studio($this);
    $lead = briefLead($studio);
    briefSay($this, $studio, $lead, 'phone', 'Written before leaving');
    DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.conversation')->update(['user_id' => null]);

    Desk::as($this, $studio, 'esha');
    expect(briefCard($this->get($lead->boqUrl.'/remarks')->assertOk(), 'data-boq-brief-remarks'))
        ->toContain('Written before leaving')->toContain('A former team member');
});

// ---------------------------------------------------------------------------------------------------------------
// 4. Hand-over: how the client said yes
// ---------------------------------------------------------------------------------------------------------------

test('the hand-over says who turned BOQ on, how the client confirmed and what was agreed', function (string $via, string $who) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Handed Lead', 'sara', 'none');
    Desk::as($this, $studio, $who);
    $this->postJson($lead->url.'/boq-request', ['confirmed_via' => $via, 'remark' => 'Agreed: kitchen and two wardrobes'])->assertOk();
    Desk::give($studio, $lead, 'esha');

    Desk::as($this, $studio, 'esha');
    $card = briefCard($this->get($lead->boqUrl.'/hand-over')->assertOk(), 'data-boq-hand-over');

    expect($card)->toContain('Requested by '.$studio[$who]->user->name)
        ->toContain('Client confirmed '.BoqRequests::VIA_LABELS[$via])
        ->toContain('Remark Agreed: kitchen and two wardrobes');
})->with(['call', 'whatsapp'])->with(['sara', 'mona', 'owner']);

test('after an approved visit the hand-over says the client agreed on site, with or without a note', function (array $sent, string $remark) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Visited Lead', 'sara', 'none');
    Desk::visitAt($this, $studio, $lead, 'approved');
    Desk::as($this, $studio, 'sara');
    $this->postJson($lead->url.'/boq-request', $sent)->assertOk();

    Desk::as($this, $studio, 'bela');
    $card = briefCard($this->get($lead->boqUrl.'/hand-over')->assertOk(), 'data-boq-hand-over');

    expect($card)->toContain('Requested by Sara Sales')->toContain('Client confirmed '.BoqRequests::VIA_LABELS['site_visit'])->toContain('Remark '.$remark);
})->with([
    'no note' => [[], 'No remark added.'],
    'a note for the BOQ team' => [['remark' => 'Wants it by Friday'], 'Wants it by Friday'],
]);

test('BOQ turned on from the call drawer hands the call remark over', function () {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Called Lead', 'sara', 'none');
    Desk::as($this, $studio, 'sara');
    $this->postJson(Desk::APP.'/leads/'.$lead->public_id.'/call-outcome', ['form' => 'call-outcome', 'connection' => 'Connected', 'disposition' => 'Interested',
        'notes' => 'Client said: make my BOQ and quotation', 'boq_confirmed' => '1', 'follow_up_preset' => 'none', 'request_key' => (string) Str::uuid()])->assertOk();

    Desk::as($this, $studio, 'bela');
    expect(briefCard($this->get($lead->boqUrl.'/hand-over')->assertOk(), 'data-boq-hand-over'))
        ->toContain('Requested by Sara Sales')->toContain('Client confirmed '.BoqRequests::VIA_LABELS['call'])->toContain('Client said: make my BOQ and quotation');
    // The same remark is among the Sales remarks, as the call it was.
    expect(briefCard($this->get($lead->boqUrl.'/remarks')->assertOk(), 'data-boq-brief-remarks'))->toContain('Call · Interested')->toContain('Client said: make my BOQ and quotation');
});

test('a lead listed in the old way, with no note of the client\'s yes, says so on the hand-over', function () {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Old Lead', 'sara', 'switch');

    Desk::as($this, $studio, 'bela');
    expect(briefCard($this->get($lead->boqUrl.'/hand-over')->assertOk(), 'data-boq-hand-over'))
        ->toContain('added to the BOQ Builder list without a BOQ request')->not->toContain('Requested by');
});

// ---------------------------------------------------------------------------------------------------------------
// 5. Who reads it, and that nothing can be changed from here
// ---------------------------------------------------------------------------------------------------------------

test('everyone on the BOQ side reads the same brief of the lead', function (string $reader) {
    $studio = Desk::studio($this);
    $lead = briefLead($studio, ['service' => 'Full home interior', 'internal_notes' => 'Budget is firm'], 'rooms: Kitchen');
    briefSay($this, $studio, $lead, 'phone', 'Client wants walnut');

    Desk::as($this, $studio, $reader);
    expect(briefCard($this->get($lead->boqUrl.'/requirements')->assertOk(), 'data-boq-brief-profile'))->toContain('Service Full home interior')->toContain('Budget is firm');
    expect(briefCard($this->get($lead->boqUrl.'/remarks')->assertOk(), 'data-boq-brief-remarks'))->toContain('Client wants walnut');
    expect(briefCard($this->get($lead->boqUrl.'/hand-over')->assertOk(), 'data-boq-hand-over'))->toContain('Client said yes on the call');
})->with('readers of the brief');

test('the brief pages carry no form that changes the lead', function (string $section) {
    $studio = Desk::studio($this);
    $lead = briefLead($studio, ['service' => 'Full home interior'], 'rooms: Kitchen');
    briefSay($this, $studio, $lead, 'phone', 'Client wants walnut');

    Desk::as($this, $studio, 'bela');
    $html = (string) $this->get($lead->boqUrl.$section)->assertOk()->getContent();
    $main = substr($html, (int) strpos($html, 'boq-lead-sections'));
    $main = substr($main, 0, strpos($main, '</main>') ?: strlen($main));

    expect($main)->not->toContain('/conversations')->not->toContain('/call-outcome')->not->toContain('/boq-request')
        ->not->toContain('name="requirements"')->not->toContain('<textarea');
})->with(['/hand-over', '/requirements', '/remarks']);

test('the other BOQ Maker and members outside the BOQ team do not read the brief', function (string $who, int $status) {
    $studio = Desk::studio($this);
    $lead = briefLead($studio, ['service' => 'Full home interior']);

    Desk::as($this, $studio, $who);
    foreach (['/hand-over', '/requirements', '/remarks'] as $section) {
        $this->get($lead->boqUrl.$section)->assertStatus($status);
    }
})->with([
    'the BOQ Maker the lead was not given to' => ['ekta', 404],
    'the salesperson, who reads it on the lead page' => ['sara', 403],
    'another salesperson' => ['sohan', 403],
    'a Site Visitor' => ['vik', 403],
    'a Site Visitor Lead' => ['lila', 403],
]);
