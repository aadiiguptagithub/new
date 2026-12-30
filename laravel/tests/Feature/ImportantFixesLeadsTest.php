<?php

// The important faults of the test of 29 December 2026, part 1: what a form can do to a lead that is already there.
//
//   A stranger who knows a phone number cannot change the lead of that person: a form only fills in what is missing.
//   A repeat enquiry is news: the lead's salesperson hears about it (bell, and email where the studio wants emails).
//   A won lead stays won: the next enquiry is a new lead, also while its project is not made yet.
//   Where the visitor was, and what they found before the review, is not in the lead's JSON for Sales.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Crm\LeadIntake;
use App\Domain\Identity\Permission;
use App\Support\WorkflowAlerts;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const LEAD_PHONE = '9811100001';

/** An enquiry of the person with LEAD_PHONE through a public form, or typed in by $by. */
function formEnquiry(array $studio, array $details = [], array $intake = [], ?string $by = null, ?CarbonImmutable $filledIn = null): object
{
    $details += ['name' => 'Asha Verma', 'phone' => LEAD_PHONE, 'source' => 'organic_website'];
    if ($intake !== []) {
        $details['intake'] = json_encode($intake);
    }

    return Desk::inStudio($studio, fn () => app(LeadDirectory::class)->record($details, 'form:'.Str::uuid(), $by === null ? null : $studio[$by]->user->id,
        deduplicate: true, publicSubmission: $by === null, submittedAt: $filledIn));
}

/** @return array<string, mixed> what the lead says after all that */
function intakeOf(object $lead): array
{
    return json_decode((string) DB::table('leads')->where('id', $lead->id)->value('intake'), true) ?: [];
}

function lastRepeat(object $lead): array
{
    return json_decode((string) DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.resubmitted')->orderByDesc('id')->value('details'), true) ?: [];
}

/** Puts the lead into a status made for it. */
function leadStatus(array $studio, object $lead, string $code, string $name, string $stage): void
{
    $statuses = fn () => DB::table('lead_statuses')->where('tenant_id', $studio['tenant']);
    $known = $statuses()->where('name', $name)->value('id') ?? $statuses()->where('code', $code)->value('id');
    $known === null
        ? $statuses()->insert(['tenant_id' => $studio['tenant'], 'public_id' => (string) Str::ulid(), 'code' => $code, 'name' => $name, 'stage' => $stage, 'position' => 90])
        : $statuses()->where('id', $known)->update(['code' => $code, 'name' => $name, 'stage' => $stage]);
    DB::table('leads')->where('id', $lead->id)->update(['status_id' => $statuses()->where('code', $code)->value('id')]);
}

/** @return list<array<string, mixed>> the bell lines of one kind for a member */
function bellOf(array $studio, string $who, string $tag = 'Repeat enquiry'): array
{
    $member = DB::table('memberships')->where('id', $studio[$who]->id)->first();
    $member->membership_id = $member->id;
    $member->membership_public_id = $member->public_id;
    $lines = Desk::inStudio($studio, fn () => app(WorkflowAlerts::class)->for($member, (int) $studio[$who]->user->id));

    return array_values(array_filter($lines, fn (array $line): bool => $line['tag'] === $tag));
}

// ---------------------------------------------------------------------------------------------------------------------
// 1. A form cannot change a lead

test('a form fills in what the lead does not have and changes nothing that is there', function (string $field, string $stored, string $sent) {
    $studio = Desk::studio($this);
    $lead = formEnquiry($studio, intake: [$field => $stored]);
    $again = formEnquiry($studio, intake: [$field => $sent]);
    expect($again->id)->toBe($lead->id)->and(intakeOf($lead)[$field])->toBe($stored);

    // Somebody of the studio who types the same thing in does change it.
    formEnquiry($studio, intake: [$field => $sent], by: 'owner');
    expect(intakeOf($lead)[$field])->toBe($sent);

    // An empty field is filled by the form.
    $other = formEnquiry($studio, ['phone' => '9811100002'], ['company' => 'Verma and Sons']);
    formEnquiry($studio, ['phone' => '9811100002'], [$field => $sent]);
    expect(intakeOf($other)[$field])->toBe($sent);
})->with([
    'address' => ['property_address', 'Plot 12, Civil Lines', 'Somewhere else 1'],
    'budget' => ['budget', '2500000', '100'],
    'city' => ['city', 'Prayagraj', 'Mumbai'],
    'service' => ['service', 'Full home', 'Nothing'],
    'property type' => ['property_type', 'Villa', 'Shop'],
    'area' => ['property_area', '1800', '10'],
    'campaign' => ['utm_campaign', 'kitchen-december', 'other'],
    'google click' => ['gclid', 'Cj0KCQiA-first', 'fake-click'],
    'meta click' => ['fbclid', 'IwAR-first', 'fake-click'],
    'meta lead' => ['external_lead_id', '100000000000006', '999999999999999'],
    'traffic' => ['traffic', 'paid', 'organic'],
]);

test('the list shows the page of the latest form, and an answer without a page keeps the last one', function (string $field, string $first, string $second) {
    $studio = Desk::studio($this);
    $lead = formEnquiry($studio, intake: [$field => $first, 'city' => 'Prayagraj']);
    formEnquiry($studio, intake: [$field => $second, 'city' => 'Mumbai']);
    expect(intakeOf($lead))->toMatchArray([$field => $second, 'city' => 'Prayagraj'])->and(lastRepeat($lead)['intake_offered'])->toBe(['city' => 'Mumbai']);
    formEnquiry($studio, intake: ['city' => 'Prayagraj']);
    expect(intakeOf($lead)[$field])->toBe($second);
})->with([
    'page' => ['website_page', 'https://studio.test/kitchen', 'https://studio.test/wardrobe'],
    'page title' => ['page_title', 'Kitchens', 'Wardrobes'],
    'site' => ['site_domain', 'studio.test', 'kitchens.test'],
    'form name' => ['form_name', 'Kitchen form', 'Wardrobe form'],
]);

test('the address and its map pin stay together', function (array $stored, array $sent, array $expected) {
    $studio = Desk::studio($this);
    $lead = formEnquiry($studio, intake: $stored + ['company' => 'Verma and Sons']);
    formEnquiry($studio, intake: $sent);
    expect(array_intersect_key(intakeOf($lead), array_flip(['property_address', 'property_lat', 'property_lng'])))->toEqual($expected);
})->with([
    'an address without a pin gets no pin of another hand' => [['property_address' => 'Plot 12'], ['property_address' => 'Plot 99', 'property_lat' => '19.1', 'property_lng' => '72.8'], ['property_address' => 'Plot 12']],
    'only a pin is sent' => [['property_address' => 'Plot 12'], ['property_lat' => '19.1', 'property_lng' => '72.8'], ['property_address' => 'Plot 12']],
    'a pin without an address keeps out an address' => [['property_lat' => '25.4', 'property_lng' => '81.8'], ['property_address' => 'Plot 99'], ['property_lat' => '25.4', 'property_lng' => '81.8']],
    'both are there' => [['property_address' => 'Plot 12', 'property_lat' => '25.4', 'property_lng' => '81.8'], ['property_address' => 'Plot 99', 'property_lat' => '19.1', 'property_lng' => '72.8'], ['property_address' => 'Plot 12', 'property_lat' => '25.4', 'property_lng' => '81.8']],
    'nothing is there' => [[], ['property_address' => 'Plot 99', 'property_lat' => '19.1', 'property_lng' => '72.8'], ['property_address' => 'Plot 99', 'property_lat' => '19.1', 'property_lng' => '72.8']],
]);

test('what the form says otherwise is on the timeline for the team', function (array $sent, array $seen, array $notSeen) {
    $studio = Desk::studio($this);
    $lead = formEnquiry($studio, intake: ['property_address' => 'Plot 12, Civil Lines', 'city' => 'Prayagraj', 'budget' => '2500000', 'utm_source' => 'google']);
    $again = formEnquiry($studio, intake: $sent);
    Desk::as($this, $studio, 'owner');
    $page = $this->get(Desk::APP.'/leads/'.$again->url_reference)->assertOk();
    foreach ($seen as $text) {
        $page->assertSee($text);
    }
    foreach ($notSeen as $text) {
        $page->assertDontSee($text);
    }
    $seen === [] ? $page->assertDontSee('not applied to this lead') : $page->assertSee('not applied to this lead');
})->with([
    'another address' => [['property_address' => 'Plot 99, Naini'], ['Property address Plot 99, Naini'], []],
    'address and pin' => [['property_address' => 'Plot 99, Naini', 'property_lat' => '25.31', 'property_lng' => '81.91'], ['Property address Plot 99, Naini', 'Map pin 25.31, 81.91'], []],
    'another budget and city' => [['budget' => '900000', 'city' => 'Lucknow'], ['City Lucknow', '900000'], []],
    'the same in other capitals' => [['city' => ' PRAYAGRAJ ', 'budget' => '2500000'], [], []],
    'only a new field' => [['service' => 'Full home'], [], []],
    'ad data is stored, not shown as a detail' => [['utm_source' => 'other-ad-source'], [], ['Utm source other-ad-source']],
    'a script is only text' => [['city' => '<script>alert(1)</script>'], ['City <script>alert(1)</script>'], []],
]);

test('ad data that differs is kept with the enquiry', function () {
    $studio = Desk::studio($this);
    $lead = formEnquiry($studio, intake: ['gclid' => 'first', 'utm_campaign' => 'one', 'whatsapp' => '+919811100001']);
    formEnquiry($studio, intake: ['gclid' => 'second', 'utm_campaign' => 'two', 'whatsapp' => '+917000000001', 'contact_permission' => 'recorded', 'internal_notes' => 'x']);
    expect(lastRepeat($lead)['intake_offered'])->toBe(['gclid' => 'second', 'utm_campaign' => 'two'])
        ->and(lastRepeat($lead)['contact_offered'])->toBe(['whatsapp' => '+917000000001'])
        ->and(intakeOf($lead)['contact_permission'])->toBe('recorded');
});

test('a form sent again and again does not push out what the client asked first', function () {
    $studio = Desk::studio($this);
    $lead = formEnquiry($studio, ['requirements' => 'Kitchen with an island, white']);
    foreach (range(1, 6) as $i) {
        formEnquiry($studio, ['requirements' => $i.str_repeat(' spam', 780)]);
    }
    $text = (string) DB::table('leads')->where('id', $lead->id)->value('requirements');
    expect($text)->toContain('Kitchen with an island, white')->and(mb_strlen($text))->toBeLessThanOrEqual(16000)
        ->and(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.resubmitted')->where('body', 'like', '6 spam%')->exists())->toBeTrue();
});

test('damaged stored data does not stop an enquiry', function (?string $stored) {
    expect(LeadIntake::settledFields($stored))->toBe(['whatsapp'])->and(LeadIntake::offered($stored, '{"city":"Lucknow"}'))->toBe([])
        ->and(LeadIntake::merge($stored, '{"city":"Lucknow"}'))->toBe('{"city":"Lucknow"}');
})->with(['nothing' => null, 'empty' => '', 'a word' => '"text"', 'broken' => '{"city":', 'a number' => '7', 'an empty list' => '[]']);

// ---------------------------------------------------------------------------------------------------------------------
// 2. A repeat enquiry is news

test('a repeat enquiry rings for whoever has the lead and for nobody else', function (?string $handler, array $rings) {
    $studio = Desk::studio($this);
    $lead = formEnquiry($studio);
    DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $handler === null ? null : $studio[$handler]->id]);
    foreach (['owner', 'mona', 'sara', 'sohan', 'vera', 'vik', 'lila', 'bela', 'esha'] as $who) {
        expect(bellOf($studio, $who))->toBe([], $who.' before');
    }
    formEnquiry($studio, ['requirements' => 'Please call me today']);
    foreach (['owner', 'mona', 'sara', 'sohan', 'vera', 'vik', 'lila', 'bela', 'esha'] as $who) {
        $lines = bellOf($studio, $who);
        expect(count($lines))->toBe(in_array($who, $rings, true) ? 1 : 0, $who);
        if ($lines !== []) {
            expect($lines[0]['title'])->toContain('Asha Verma')->and($lines[0]['meta'])->toBe('Enquiry 2 · Please call me today')
                ->and($lines[0]['alert'])->toBeTrue()->and($lines[0]['href'])->toContain('/leads/');
        }
    }
})->with([
    'a salesperson' => ['sara', ['sara']],
    'the manager' => ['mona', ['mona']],
    'the owner' => ['owner', ['owner']],
    'nobody' => [null, ['owner', 'mona']],
]);

test('when the bell of a repeat enquiry rings', function (string $case, int $lines) {
    $studio = Desk::studio($this);
    $lead = formEnquiry($studio);
    DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $studio['sara']->id]);
    $by = ['typed in by the salesperson' => 'sara', 'typed in by the manager' => 'mona'][$case] ?? null;
    formEnquiry($studio, by: $by);
    $repeat = DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.resubmitted');
    match ($case) {
        'eight days ago' => $repeat->update(['created_at' => now()->subDays(8)]),
        'three hours ago' => $repeat->update(['created_at' => now()->subHours(3)]),
        'three times' => [formEnquiry($studio), formEnquiry($studio)],
        'archived since' => DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]),
        'given to somebody else since' => Desk::inStudio($studio, function () use ($studio, $lead): void {
            DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $studio['sohan']->id]);
            app(LeadDirectory::class)->activity($lead, $studio['owner']->user->id, 'lead.assigned');
        }),
        default => null,
    };
    $bell = bellOf($studio, $case === 'given to somebody else since' ? 'sohan' : 'sara');
    expect(count($bell))->toBe($lines);
    if ($case === 'three hours ago') {
        expect($bell[0]['alert'])->toBeFalse();
    }
    if ($case === 'three times') {
        expect($bell[0]['meta'])->toBe('Enquiry 4');
    }
    if ($case === 'typed in by the manager') {
        expect($bell[0]['meta'])->toBe('Added by Mona Manager');
    }
})->with([
    'just now' => ['just now', 1], 'eight days ago' => ['eight days ago', 0], 'three hours ago' => ['three hours ago', 1], 'three times' => ['three times', 1],
    'typed in by the salesperson' => ['typed in by the salesperson', 0], 'typed in by the manager' => ['typed in by the manager', 1],
    'archived since' => ['archived since', 0], 'given to somebody else since' => ['given to somebody else since', 0],
]);

test('another studio hears nothing', function () {
    $one = Desk::studio($this);
    $two = Desk::studio($this);
    formEnquiry($one);
    formEnquiry($one);
    expect(bellOf($one, 'owner'))->toHaveCount(1)->and(bellOf($two, 'owner'))->toBe([]);
});

test('a lost or archived lead that comes back rings too', function (string $was) {
    $studio = Desk::studio($this);
    $lead = formEnquiry($studio);
    leadStatus($studio, $lead, 'lost', 'Lost', 'closed');
    DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $studio['sara']->id, 'archived_at' => $was === 'archived' ? now() : null]);
    expect(formEnquiry($studio)->id)->toBe($lead->id);
    $row = DB::table('leads')->where('id', $lead->id)->first();
    expect($row->archived_at)->toBeNull()->and(DB::table('lead_statuses')->where('id', $row->status_id)->value('stage'))->not->toBe('closed')
        ->and(bellOf($studio, 'sara'))->toHaveCount(1);
})->with(['lost', 'archived']);

/** Collects every email from here on instead of sending it. */
function leadMails(): ArrayObject
{
    $mails = new ArrayObject;
    Event::listen(MessageSending::class, function (MessageSending $sending) use ($mails): bool {
        $mails[] = $sending->message;

        return false;
    });

    return $mails;
}

test('the salesperson gets one email where the studio wants emails about leads', function (string $case, int $mails) {
    $studio = Desk::studio($this);
    $rule = fn (bool $email, bool $active = true): int => DB::table('lead_distribution_rules')->insertGetId(['tenant_id' => $studio['tenant'], 'public_id' => (string) Str::ulid(),
        'name' => 'All leads', 'method' => 'round_robin', 'is_active' => $active, 'send_email_notification' => $email, 'created_at' => now(), 'updated_at' => now()]);
    $lead = formEnquiry($studio);
    $ruleId = match ($case) {
        'no rule' => null,
        'its rule sends no emails' => $rule(false),
        'given by hand, a rule is switched off' => $rule(true, false),
        default => $rule(true),
    };
    DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $case === 'no owner' ? null : $studio['sara']->id,
        'distribution_rule_id' => str_starts_with($case, 'given by hand') ? null : $ruleId]);
    DB::table('lead_distribution_rules')->where('tenant_id', $studio['tenant'])->whereNot('id', $ruleId ?? 0)->delete();
    $sent = leadMails();

    match ($case) {
        'twice within the hour' => [formEnquiry($studio), formEnquiry($studio)],
        'again after two hours' => [formEnquiry($studio), DB::table('lead_activity')->where('lead_id', $lead->id)->update(['created_at' => now()->subHours(2)]), formEnquiry($studio)],
        'an old form brought in late' => formEnquiry($studio, filledIn: CarbonImmutable::now()->subDays(3)),
        'typed in by the manager' => formEnquiry($studio, by: 'mona'),
        default => formEnquiry($studio),
    };
    expect($sent)->toHaveCount($mails);
    foreach ($sent as $mail) {
        expect($mail->getSubject())->toStartWith('Repeat enquiry: Asha Verma')->and($mail->getTo()[0]->getAddress())->toBe($studio['sara']->user->email)
            ->and($mail->getTextBody())->toContain('again. The new message is on the lead\'s timeline.')->toContain('Open lead: ');
    }
})->with([
    'its rule sends emails' => ['its rule sends emails', 1], 'its rule sends no emails' => ['its rule sends no emails', 0], 'no rule' => ['no rule', 0],
    'given by hand, the studio wants emails' => ['given by hand, the studio wants emails', 1], 'given by hand, a rule is switched off' => ['given by hand, a rule is switched off', 0],
    'no owner' => ['no owner', 0], 'twice within the hour' => ['twice within the hour', 1], 'again after two hours' => ['again after two hours', 2],
    'an old form brought in late' => ['an old form brought in late', 0], 'typed in by the manager' => ['typed in by the manager', 0],
]);

test('the email of a new lead reads as before', function () {
    $studio = Desk::studio($this);
    $lead = formEnquiry($studio);
    $sent = leadMails();
    app(LeadDistributor::class)->notifyAssignedMember($studio['tenant'], $lead, ['send_email' => true, 'assignee_id' => $studio['sara']->id, 'rule_name' => 'All leads']);
    $mail = $sent[0];
    $name = DB::table('tenants')->where('id', $studio['tenant'])->value('name');
    expect($mail->getSubject())->toBe('New lead assigned: Asha Verma · '.$name)
        ->and($mail->getTextBody())->toContain('A new lead has been auto-assigned to you via "All leads" in '.$name.".\n\nLead: Asha Verma\nPhone: ".LEAD_PHONE);
});

// ---------------------------------------------------------------------------------------------------------------------
// 3. Won stays won

test('the next enquiry after a won lead is a new lead', function (string $code, string $name, string $stage, bool $new) {
    $studio = Desk::studio($this);
    $first = formEnquiry($studio, ['email' => 'asha@verma.test']);
    leadStatus($studio, $first, $code, $name, $stage);
    DB::table('leads')->where('id', $first->id)->update(['assignee_id' => $studio['sara']->id]);
    $before = DB::table('leads')->where('id', $first->id)->first();

    $second = formEnquiry($studio, ['phone' => '+91 98111 00001']);
    expect($second->id !== $first->id)->toBe($new);
    if (! $new) {
        return;
    }
    // The won lead is untouched; the new one goes to the same salesperson and says why.
    expect(DB::table('leads')->where('id', $first->id)->first())->toEqual($before)
        ->and((int) $second->assignee_id)->toBe((int) $studio['sara']->id)->and($second->client_id)->toBeNull()
        ->and(DB::table('lead_activity')->where('lead_id', $second->id)->where('kind', 'lead.returning_client')->value('details'))->toContain($first->public_id);
    // The enquiry after that belongs to the new lead, by phone and by email.
    expect(formEnquiry($studio)->id)->toBe($second->id);
})->with([
    'Won' => ['won', 'Won', 'closed', true],
    'Won under another name' => ['won', 'Booking done', 'closed', true],
    'a status of the studio' => ['deal_closed', 'Deal Won', 'closed', true],
    'Converted' => ['converted', 'Converted', 'closed', true],
    'Lost' => ['lost', 'Lost', 'closed', false],
    'Not interested' => ['not_interested', 'Not interested', 'closed', false],
    'an open status that only sounds like it' => ['won_back', 'Won back, talk again', 'active', false],
    'Contacted' => ['contacted_x', 'Contacted', 'active', false],
]);

test('who gets the new lead of a won one', function (string $case, ?string $expected) {
    $studio = Desk::studio($this);
    $first = formEnquiry($studio);
    leadStatus($studio, $first, 'won', 'Won', 'closed');
    DB::table('leads')->where('id', $first->id)->update(['assignee_id' => $case === 'nobody had it' ? null : $studio['sara']->id,
        'archived_at' => $case === 'the won lead is archived' ? now() : null]);
    if ($case === 'the salesperson left') {
        DB::table('memberships')->where('id', $studio['sara']->id)->update(['status' => 'disabled']);
    }
    $details = $case === 'the form names somebody' ? ['assignee_id' => $studio['sohan']->id] : [];
    $second = formEnquiry($studio, $details);
    expect($second->id)->not->toBe($first->id)->and($second->assignee_id === null ? null : (int) $second->assignee_id)->toBe($expected === null ? null : (int) $studio[$expected]->id);
})->with([
    'they are still here' => ['they are still here', 'sara'], 'the salesperson left' => ['the salesperson left', null], 'nobody had it' => ['nobody had it', null],
    'the won lead is archived' => ['the won lead is archived', 'sara'], 'the form names somebody' => ['the form names somebody', 'sohan'],
]);

test('a client who asks again: which lead the enquiry lands on', function (string $older, string $lands, bool $linked) {
    [$studio, $won, , $quote] = Desk::quoted($this, 'accepted');
    DB::table('leads')->where('id', $won->id)->update(['phone' => LEAD_PHONE, 'phone_normalized' => LEAD_PHONE]);
    // Another lead of the same person, from before the project was made.
    $other = Desk::inStudio($studio, fn () => app(LeadDirectory::class)->record(['name' => 'Asha Verma', 'phone' => LEAD_PHONE, 'source' => 'manual'], 'manual:'.Str::uuid(), $studio['owner']->user->id));
    $project = Desk::convert($this, $studio, $won, $quote);
    match ($older) {
        'lost' => leadStatus($studio, $other, 'lost', 'Lost', 'closed'),
        'archived' => DB::table('leads')->where('id', $other->id)->update(['archived_at' => now()]),
        'taken off the client' => Desk::inStudio($studio, function () use ($other, $project, $studio): void {
            DB::table('leads')->where('id', $other->id)->update(['client_id' => $project->client_id]);
            app(LeadDirectory::class)->detachClient($other->public_id, $studio['owner']->user->id);
        }),
        default => null,
    };
    $again = formEnquiry($studio);
    expect($again->id === $other->id ? 'the other lead' : ($again->id === $won->id ? 'the won lead' : 'a new lead'))->toBe($lands)
        ->and((int) DB::table('leads')->where('id', $again->id)->value('client_id') === (int) $project->client_id)->toBe($linked);
})->with([
    'the other lead is open' => ['open', 'the other lead', true],
    'the other lead is lost' => ['lost', 'a new lead', true],
    'the other lead is archived' => ['archived', 'a new lead', true],
    'the team said it is somebody else' => ['taken off the client', 'the other lead', false],
]);

test('of two leads with one phone the open one gets the enquiry', function (string $older, string $newer, string $goesTo) {
    $studio = Desk::studio($this);
    $leads = [];
    foreach (['older' => $older, 'newer' => $newer] as $key => $state) {
        $leads[$key] = Desk::inStudio($studio, fn () => app(LeadDirectory::class)->record(['name' => $key, 'phone' => LEAD_PHONE, 'source' => 'manual'], 'manual:'.Str::uuid(), $studio['owner']->user->id));
        if ($state !== 'open') {
            leadStatus($studio, $leads[$key], $state.$key, ucfirst($state), 'closed');
        }
    }
    $found = formEnquiry($studio);
    expect(array_search($found->id, array_map(fn (object $lead) => $lead->id, $leads), true) ?: 'new')->toBe($goesTo);
})->with([
    'lost, then open' => ['lost', 'open', 'newer'], 'open, then lost' => ['open', 'lost', 'older'], 'won, then open' => ['won', 'open', 'newer'],
    'open, then won' => ['open', 'won', 'older'], 'lost, then won' => ['lost', 'won', 'older'], 'won twice' => ['won', 'won', 'new'], 'lost twice' => ['lost', 'lost', 'older'],
]);

test('a lead typed in for a won contact is a new lead as well', function () {
    $studio = Desk::studio($this);
    $first = formEnquiry($studio);
    leadStatus($studio, $first, 'won', 'Won', 'closed');
    DB::table('leads')->where('id', $first->id)->update(['assignee_id' => $studio['sara']->id]);
    Desk::as($this, $studio, 'sara');
    $this->postJson(Desk::APP.'/leads', ['request_key' => (string) Str::uuid(), 'name' => 'Asha Verma', 'phone' => LEAD_PHONE, 'source' => 'manual'])
        ->assertCreated()->assertJsonPath('data.duplicate', false);
    expect(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe(2);
});

// ---------------------------------------------------------------------------------------------------------------------
// 4. The lead's JSON

test('who reads where the visitor was and what they found', function (string $who, string $state, bool $place, bool $findings) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Asha Verma', 'sara', 'none');
    Desk::visitAt($this, $studio, $lead, $state);
    if ($who === 'custom') {
        $studio['custom'] = Desk::member($studio['tenant'], 'sales', 'Cara Custom', [Permission::ViewAllLeads->value, Permission::EditLeads->value]);
    }
    Desk::as($this, $studio, $who);
    $activity = collect($this->getJson(Desk::APP.'/leads/'.$lead->public_id)->assertOk()->json('activity'));
    $visits = $activity->filter(fn (array $entry): bool => in_array($entry['kind'], ['visit.started', 'visit.reached', 'visit.submitted'], true));
    expect($visits)->not->toBeEmpty();
    $text = json_encode($visits->values());
    foreach (['gps_lat', 'gps_lng', '25.4359', '81.8464'] as $word) {
        expect(str_contains($text, $word))->toBe($place, $word);
    }
    if ($state !== 'started') {
        expect(str_contains($text, 'boq_answer'))->toBe($findings);
        // The rest of the entry stays.
        expect($visits->firstWhere('kind', 'visit.submitted')['details'])->toHaveKeys(['task', 'duration_seconds', 'submitted_at']);
    }
    expect($activity->firstWhere('kind', 'lead.created')['details'])->toHaveKey('status');
})->with([
    'sales, on the way' => ['sara', 'started', false, false],
    'sales, before the review' => ['sara', 'submitted', false, false],
    'sales, another visit asked' => ['sara', 'needs_follow_up', false, false],
    'sales, approved' => ['sara', 'approved', false, true],
    'manager, before the review' => ['mona', 'submitted', false, false],
    'manager, approved' => ['mona', 'approved', false, true],
    'a role of the studio' => ['custom', 'submitted', false, false],
    'owner, on the way' => ['owner', 'started', true, true],
    'owner, before the review' => ['owner', 'submitted', true, true],
]);
