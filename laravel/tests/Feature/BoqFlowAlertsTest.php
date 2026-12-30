<?php

// Phase 5 · the bell for the road from a BOQ request to the project.
// Every step is read from the seat of every member of the studio: who is told, and who must not be.
//   BOQ desk (BOQ Lead, Manager; the Owner while nobody else runs it): request to assign, quotation to approve.
//   BOQ Maker of the lead: BOQ given to them, their quotation approved or sent back.
//   Lead handler: the quotation went to their client.
//   Desk, Maker and handler: the client opened it, wrote a remark, said no, said yes.
//   Whoever creates projects: a quotation became final.   Everyone who worked on the lead: the project was created.
// Nobody is told about a step they took themselves.

use App\Domain\Boq\QuotationDelivery;
use App\Domain\Crm\BoqRequests;
use App\Domain\Crm\ConvertLead;
use App\Domain\Crm\LeadWork;
use App\Domain\Tenancy\Actions\AvailableMemberships;
use App\Support\WorkflowAlerts;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const BELL_PEOPLE = ['owner', 'mona', 'bela', 'esha', 'ekta', 'sara', 'sohan', 'vera', 'vik', 'lila'];

/** The kind of a BOQ-flow bell line, read from its key; null for lines of other flows. */
function bellKind(string $key): ?string
{
    return match (true) {
        str_starts_with($key, 'boq-request:') => 'request',
        str_starts_with($key, 'boq-given:') => 'given',
        str_starts_with($key, 'quote-reviewed:') => 'reviewed',
        str_starts_with($key, 'quote-review:') => 'to approve',
        str_starts_with($key, 'quote-sent:') => 'sent',
        str_starts_with($key, 'quote-remark:') => 'remark',
        str_starts_with($key, 'quote-rejected:') => 'rejected',
        str_starts_with($key, 'quote-final:') => 'final',
        str_starts_with($key, 'quote:') => 'opened',
        str_starts_with($key, 'project:') => 'project',
        default => null,
    };
}

/** @return array<string, array<string, mixed>> the BOQ-flow lines in this member's bell, by kind; links without host */
function bellOf(array $studio, string $who): array
{
    $user = $studio[$who]->user;
    $items = Desk::inStudio($studio, function () use ($studio, $user): array {
        $membership = app(AvailableMemberships::class)->query($user)->where('memberships.tenant_id', $studio['tenant'])->first();

        return $membership === null ? [] : app(WorkflowAlerts::class)->for($membership, $user->id, 60);
    });
    $lines = [];
    foreach ($items as $item) {
        // The bell is newest first: the first line of a kind is the latest event of that kind.
        if (($kind = bellKind($item['key'])) !== null && ! isset($lines[$kind])) {
            $lines[$kind] = ['href' => (string) preg_replace('#^https?://[^/]+#', '', $item['href'])] + $item;
        }
    }

    return $lines;
}

/** @return list<string> the keys of every line of one kind in this member's bell */
function bellKeys(array $studio, string $who, string $kind): array
{
    $user = $studio[$who]->user;
    $items = Desk::inStudio($studio, function () use ($studio, $user): array {
        $membership = app(AvailableMemberships::class)->query($user)->where('memberships.tenant_id', $studio['tenant'])->first();

        return $membership === null ? [] : app(WorkflowAlerts::class)->for($membership, $user->id, 60);
    });

    return array_values(array_filter(array_column($items, 'key'), fn (string $key): bool => bellKind($key) === $kind));
}

/**
 * Who hears what: member => kinds. Members who hear nothing are left out, so the result names both the
 * people who are told and, by their absence, everybody who is not.
 *
 * @return array<string, list<string>>
 */
function bellHeard(array $studio): array
{
    $heard = [];
    foreach (BELL_PEOPLE as $who) {
        $kinds = array_keys(bellOf($studio, $who));
        sort($kinds);
        if ($kinds !== []) {
            $heard[$who] = $kinds;
        }
    }

    return $heard;
}

/** Everybody in $people hears exactly $kinds. */
function bellExpect(array $people, array $kinds): array
{
    sort($kinds);
    $expected = array_fill_keys($people, $kinds);
    ksort($expected);

    return $expected;
}

function bellSorted(array $heard): array
{
    ksort($heard);

    return $heard;
}

function bellSuspend(array $studio, string ...$who): void
{
    foreach ($who as $name) {
        DB::table('memberships')->where('id', $studio[$name]->id)->update(['status' => 'suspended']);
    }
}

/** The client's private link of a sent quotation: [public address, key header]. */
function bellLink(TestCase $test, array $studio, object $quote): array
{
    $url = Desk::inStudio($studio, fn () => app(QuotationDelivery::class)->request($studio['bela']->user, $quote->public_id, 'link',
        ['request_key' => (string) Str::uuid(), 'revision' => (int) Desk::quoteRow($quote->public_id)->revision])['url']);
    $test->flushSession();
    auth()->forgetGuards();

    return ['http://forms.atelier.test/quotation/'.basename(parse_url($url, PHP_URL_PATH)), ['Authorization' => 'Bearer '.parse_url($url, PHP_URL_FRAGMENT)]];
}

/**
 * A quotation that Esha built, Bela approved and Esha sent to Sara's client.
 *
 * @return array{0: array<string, mixed>, 1: object, 2: array<string, mixed>, 3: object}
 */
function bellSent(TestCase $test): array
{
    [$studio, $lead, $boq, $quote] = Desk::quoted($test, 'approved');

    return [$studio, $lead, $boq, Desk::send($studio, $quote, 'esha')];
}

// ---------------------------------------------------------------- 1. a request waits for a BOQ Maker

it('rings a new BOQ request at the BOQ desk until it has a Maker', function (array $away, array $told): void {
    $studio = Desk::studio($this);
    bellSuspend($studio, ...$away);
    $lead = Desk::lead($studio, 'Alpha Client');

    expect(bellSorted(bellHeard($studio)))->toBe(bellExpect($told, ['request']));
    if ($told !== []) {
        expect(bellOf($studio, $told[0])['request'])
            ->title->toBe('New BOQ request: Alpha Client')->tag->toBe('BOQ request')->alert->toBeTrue()
            ->meta->toBe('Sent by Sara Sales · client confirmed: call · give it to a BOQ Maker')
            ->href->toBe('/boqs/leads/'.$lead->url_reference);
    }

    // Once the BOQ is given to a Maker the request is no longer waiting, and the Maker hears instead.
    Desk::give($studio, $lead, 'esha', in_array('bela', $away, true) ? 'owner' : 'bela');
    expect(bellHeard($studio))->toBe(['esha' => ['given']]);
})->with([
    'BOQ Lead and Manager run the desk' => [[], ['bela', 'mona']],
    'only the BOQ Lead' => [['mona'], ['bela']],
    'only the Manager' => [['bela'], ['mona']],
    'nobody but the Owner' => [['bela', 'mona'], ['owner']],
]);

it('does not ring a request for whoever sent it', function (string $handler, array $told): void {
    $studio = Desk::studio($this);
    Desk::lead($studio, 'Alpha Client', $handler);

    expect(bellSorted(bellHeard($studio)))->toBe(bellExpect($told, ['request']));
})->with([
    'sent by Sales' => ['sara', ['bela', 'mona']],
    'sent by the Manager for her own lead' => ['mona', ['bela']],
    'sent by the Owner for their own lead' => ['owner', ['bela', 'mona']],
]);

it('stops ringing a request that no longer waits', function (string $case): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Alpha Client');
    expect(bellHeard($studio))->not->toBe([]);

    match ($case) {
        'taken back by Sales' => Desk::inStudio($studio, fn () => app(BoqRequests::class)->cancel($lead->public_id, $studio['sara']->user->id, 'Client put it on hold')),
        'lead archived' => DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]),
        'older than a week' => DB::table('lead_boq_requests')->where('lead_id', $lead->id)->update(['created_at' => now()->subDays(8)]),
    };

    expect(bellHeard($studio))->toBe([]);
})->with(['taken back by Sales', 'lead archived', 'older than a week']);

it('rings again when the BOQ is taken back from its Maker', function (): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Alpha Client');
    Desk::give($studio, $lead, 'esha');
    Desk::give($studio, $lead, null);

    expect(bellSorted(bellHeard($studio)))->toBe(bellExpect(['bela', 'mona'], ['request']));
});

it('has no request line for a lead listed without a request', function (): void {
    $studio = Desk::studio($this);
    Desk::lead($studio, 'Alpha Client', 'sara', 'switch');

    expect(bellHeard($studio))->toBe([]);
});

// ---------------------------------------------------------------- 2. the BOQ is given to a Maker

it('tells the Maker the BOQ was given to them, and nobody else', function (string $maker, string $giver, array $told): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Alpha Client', 'sara', 'switch');
    Desk::give($studio, $lead, $maker, $giver);

    expect(bellHeard($studio))->toBe($told === [] ? [] : [$told[0] => ['given']]);
    if ($told !== []) {
        expect(bellOf($studio, $maker)['given'])
            ->title->toBe('BOQ given to you: Alpha Client')->tag->toBe('BOQ assigned')->alert->toBeTrue()
            ->meta->toBe('By '.$studio[$giver]->user->name.' · Call the client and start the BOQ')
            ->href->toBe('/boqs/leads/'.$lead->url_reference);
    }
})->with([
    'BOQ Lead gives it to an Estimator' => ['esha', 'bela', ['esha']],
    'Owner gives it to the other Estimator' => ['ekta', 'owner', ['ekta']],
    'BOQ Lead gives it to the Manager' => ['mona', 'bela', ['mona']],
    'Manager gives it to the BOQ Lead' => ['bela', 'mona', ['bela']],
    'BOQ Lead keeps it for herself' => ['bela', 'bela', []],
    'Owner keeps it' => ['owner', 'owner', []],
]);

it('moves the line when the BOQ moves to another Maker', function (): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Alpha Client', 'sara', 'switch');
    Desk::give($studio, $lead, 'esha');
    expect(bellHeard($studio))->toBe(['esha' => ['given']]);
    $first = bellOf($studio, 'esha')['given']['key'];

    Desk::give($studio, $lead, 'ekta');
    expect(bellHeard($studio))->toBe(['ekta' => ['given']]);

    // Given back to Esha later, it is a new event for her, not the one she already read.
    $this->travel(5)->minutes();
    Desk::give($studio, $lead, 'esha');
    expect(bellHeard($studio))->toBe(['esha' => ['given']])->and(bellOf($studio, 'esha')['given']['key'])->not->toBe($first);
});

it('drops the given line when it no longer applies', function (string $case): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Alpha Client', 'sara', 'switch');
    Desk::give($studio, $lead, 'esha');

    match ($case) {
        'taken back' => Desk::give($studio, $lead, null),
        'lead archived' => DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]),
        'lead left the BOQ list' => DB::table('leads')->where('id', $lead->id)->update(['boq_transferred_at' => null]),
        'given more than a week ago' => DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->update(['assigned_at' => now()->subDays(8)]),
    };

    expect(bellHeard($studio))->toBe([]);
})->with(['taken back', 'lead archived', 'lead left the BOQ list', 'given more than a week ago']);

// ---------------------------------------------------------------- 3. the review

it('rings a quotation sent for review at the BOQ desk', function (string $asker, array $away, array $told): void {
    [$studio, , , $quote] = Desk::quoted($this);
    DB::table('lead_boq_assignments')->where('tenant_id', $studio['tenant'])->update(['assigned_at' => now()->subDays(9)]);
    DB::table('lead_boq_requests')->where('tenant_id', $studio['tenant'])->update(['created_at' => now()->subDays(9)]);
    bellSuspend($studio, ...$away);
    Desk::as($this, $studio, $asker);
    $this->postJson($quote->url.'/review/request', ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision])->assertOk();

    expect(bellSorted(bellHeard($studio)))->toBe(bellExpect($told, ['to approve']));
    if ($told !== []) {
        expect(bellOf($studio, $told[0])['to approve'])
            ->title->toBe('Quotation to approve: Alpha Client')->tag->toBe('Quotation to approve')->alert->toBeTrue()
            ->meta->toBe($quote->number.' · ₹1,180.00 · from '.$studio[$asker]->user->name)
            ->href->toBe('/quotations/'.strtolower($quote->number));
    }
})->with([
    'asked by the Maker' => ['esha', [], ['bela', 'mona']],
    'asked by the Manager' => ['mona', [], ['bela']],
    'asked by the BOQ Lead' => ['bela', [], ['mona']],
    'only the Owner runs the desk' => ['esha', ['bela', 'mona'], ['owner']],
    'the Owner asked and runs the desk alone' => ['owner', ['bela', 'mona'], []],
]);

it('tells the Maker the verdict, and the desk no longer', function (string $verdict, string $reviewer, string $title, string $meta): void {
    [$studio, , , $quote] = Desk::quoted($this, 'pending');
    DB::table('lead_boq_assignments')->where('tenant_id', $studio['tenant'])->update(['assigned_at' => now()->subDays(9)]);
    DB::table('lead_boq_requests')->where('tenant_id', $studio['tenant'])->update(['created_at' => now()->subDays(9)]);
    Desk::as($this, $studio, $reviewer);
    $this->postJson($quote->url.'/review/'.$verdict, ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision]
        + ($verdict === 'return' ? ['remark' => 'Wardrobe rate is too low, please check it'] : []))->assertOk();

    expect(bellHeard($studio))->toBe(['esha' => ['reviewed']]);
    expect(bellOf($studio, 'esha')['reviewed'])->title->toBe($title)->alert->toBeTrue()
        ->meta->toBe(str_replace(':number', $quote->number, $meta))->href->toBe('/quotations/'.strtolower($quote->number));
})->with([
    'approved by the BOQ Lead' => ['approve', 'bela', 'Quotation approved: Alpha Client', ':number · approved by Bela BoqLead · send it to the client'],
    'approved by the Manager' => ['approve', 'mona', 'Quotation approved: Alpha Client', ':number · approved by Mona Manager · send it to the client'],
    'sent back by the BOQ Lead' => ['return', 'bela', 'Quotation sent back: Alpha Client', ':number · Wardrobe rate is too low, please check it'],
    'sent back by the Owner' => ['return', 'owner', 'Quotation sent back: Alpha Client', ':number · Wardrobe rate is too low, please check it'],
]);

it('tells whoever asked for the review as well as the Maker of the lead', function (): void {
    [$studio, , , $quote] = Desk::quoted($this);
    DB::table('lead_boq_assignments')->where('tenant_id', $studio['tenant'])->update(['assigned_at' => now()->subDays(9)]);
    DB::table('lead_boq_requests')->where('tenant_id', $studio['tenant'])->update(['created_at' => now()->subDays(9)]);
    Desk::as($this, $studio, 'mona');
    $this->postJson($quote->url.'/review/request', ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision])->assertOk();
    Desk::as($this, $studio, 'bela');
    $this->postJson($quote->url.'/review/approve', ['request_key' => (string) Str::uuid(), 'revision' => (int) Desk::quoteRow($quote->public_id)->revision])->assertOk();

    expect(bellSorted(bellHeard($studio)))->toBe(bellExpect(['esha', 'mona'], ['reviewed']));
});

it('drops the review lines when they no longer apply', function (string $state, string $case, array $left): void {
    [$studio, , $boq, $quote] = Desk::quoted($this, $state);
    DB::table('lead_boq_assignments')->where('tenant_id', $studio['tenant'])->update(['assigned_at' => now()->subDays(9)]);
    DB::table('lead_boq_requests')->where('tenant_id', $studio['tenant'])->update(['created_at' => now()->subDays(9)]);
    expect(bellHeard($studio))->not->toBe([]);

    match ($case) {
        'the BOQ was edited, the draft is out of date' => Desk::editBoq($studio, $boq),
        'the draft went to the client' => Desk::send($studio, $quote, 'bela'),
        'the lead was archived' => DB::table('leads')->where('id', $quote->lead_id)->update(['archived_at' => now()]),
        'a week passed' => DB::table('boq_quotations')->where('id', $quote->id)->update(['review_requested_at' => now()->subDays(8), 'reviewed_at' => now()->subDays(8)]),
    };

    expect(bellHeard($studio))->toBe($left);
})->with([
    'waiting, BOQ edited' => ['pending', 'the BOQ was edited, the draft is out of date', []],
    'waiting, lead archived' => ['pending', 'the lead was archived', []],
    'waiting, a week passed' => ['pending', 'a week passed', []],
    // Sent by the BOQ Lead: the handler hears that it went out, the Maker's "approved" line is over.
    'approved, sent to the client' => ['approved', 'the draft went to the client', ['sara' => ['sent']]],
    'approved, lead archived' => ['approved', 'the lead was archived', []],
    'sent back, a week passed' => ['returned', 'a week passed', []],
]);

// ---------------------------------------------------------------- 4. the quotation goes to the client

it('tells whoever handles the lead that the quotation went to their client', function (string $handler, string $sender, array $told): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'approved');
    DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $handler === 'nobody' ? null : $studio[$handler]->id]);
    DB::table('lead_boq_assignments')->where('tenant_id', $studio['tenant'])->update(['assigned_at' => now()->subDays(9)]);
    DB::table('lead_boq_requests')->where('tenant_id', $studio['tenant'])->update(['created_at' => now()->subDays(9)]);
    DB::table('boq_quotations')->where('id', $quote->id)->update(['reviewed_at' => now()->subDays(9)]);
    Desk::send($studio, $quote, $sender);

    expect(bellHeard($studio))->toBe($told === [] ? [] : [$told[0] => ['sent']]);
    if ($told !== []) {
        $sees = bellOf($studio, $told[0])['sent'];
        expect($sees)->title->toBe('Quotation sent to your client: Alpha Client')->tag->toBe('Quotation sent')
            ->meta->toBe($quote->number.' · ₹1,180.00 · call the client and record the answer');
        // Sales reads it from the lead; a member with BOQ access opens the quotation itself.
        expect($sees['href'])->toBe($told[0] === 'sara' ? '/leads/'.$lead->url_reference.'/quotations/'.strtolower($quote->number) : '/quotations/'.strtolower($quote->number));
    }
})->with([
    'Sales handles it, the Maker sent it' => ['sara', 'esha', ['sara']],
    'Sales handles it, the BOQ Lead sent it' => ['sara', 'bela', ['sara']],
    'the Manager handles it, the Maker sent it' => ['mona', 'esha', ['mona']],
    'the Owner handles it and sent it' => ['owner', 'owner', []],
    'nobody handles the lead' => ['nobody', 'esha', []],
]);

it('tells the people of the lead when the client opens the quotation', function (): void {
    [$studio, $lead, , $quote] = bellSent($this);
    DB::table('boq_quotations')->where('id', $quote->id)->update(['sent_at' => now()->subDays(9)]);
    DB::table('lead_boq_assignments')->where('tenant_id', $studio['tenant'])->update(['assigned_at' => now()->subDays(9)]);
    DB::table('lead_boq_requests')->where('tenant_id', $studio['tenant'])->update(['created_at' => now()->subDays(9)]);
    [$public, $key] = bellLink($this, $studio, $quote);
    expect(bellHeard($studio))->toBe([]);

    // The studio's own preview is not a client opening.
    $this->post($public.'/document', [], $key + ['X-Quotation-Preview' => '1'])->assertOk();
    expect(bellHeard($studio))->toBe([]);

    $this->post($public.'/document', [], $key)->assertOk();
    $this->post($public.'/document', [], $key)->assertOk();

    expect(bellSorted(bellHeard($studio)))->toBe(bellExpect(['owner', 'mona', 'bela', 'esha', 'sara'], ['opened']));
    expect(bellOf($studio, 'sara')['opened'])->title->toBe('Alpha Client opened quotation '.$quote->number)->meta->toBe('Opened 2 times')
        ->href->toBe('/leads/'.$lead->url_reference.'/quotations/'.strtolower($quote->number));
    expect(bellOf($studio, 'esha')['opened']['href'])->toBe('/quotations/'.strtolower($quote->number));
});

it('tells the people of the lead what the client wrote', function (): void {
    [$studio, $lead, , $quote] = bellSent($this);
    DB::table('boq_quotations')->where('id', $quote->id)->update(['sent_at' => now()->subDays(9)]);
    DB::table('lead_boq_assignments')->where('tenant_id', $studio['tenant'])->update(['assigned_at' => now()->subDays(9)]);
    DB::table('lead_boq_requests')->where('tenant_id', $studio['tenant'])->update(['created_at' => now()->subDays(9)]);
    [$public, $key] = bellLink($this, $studio, $quote);

    $this->postJson($public.'/remark', ['remark' => "Please change the wardrobe finish\nto laminate"], $key)->assertCreated();

    expect(bellSorted(bellHeard($studio)))->toBe(bellExpect(['owner', 'mona', 'bela', 'esha', 'sara'], ['remark']));
    expect(bellOf($studio, 'bela')['remark'])->title->toBe('Client asked for a change: Alpha Client')->tag->toBe('Client remark')->alert->toBeTrue()
        ->meta->toBe($quote->number.' · Please change the wardrobe finish to laminate')->href->toBe('/quotations/'.strtolower($quote->number));
    expect(bellOf($studio, 'sara')['remark']['href'])->toBe('/leads/'.$lead->url_reference.'/quotations/'.strtolower($quote->number));

    // Every remark is its own line: a second one is a new event.
    $first = bellKeys($studio, 'esha', 'remark');
    $this->travel(3)->minutes();
    $this->postJson($public.'/remark', ['remark' => 'Also remove the TV unit'], $key)->assertCreated();
    $both = bellKeys($studio, 'esha', 'remark');
    expect($first)->toHaveCount(1)->and($both)->toHaveCount(2)->and($both[1])->toBe($first[0])
        ->and(bellOf($studio, 'esha')['remark']['meta'])->toBe($quote->number.' · Also remove the TV unit');
});

it('keeps another Maker and another Sales member out of a lead that is not theirs', function (): void {
    [$studio, , , $quote] = bellSent($this);
    [$public, $key] = bellLink($this, $studio, $quote);
    $this->post($public.'/document', [], $key)->assertOk();
    $this->postJson($public.'/remark', ['remark' => 'Change the colour'], $key)->assertCreated();

    foreach (['ekta', 'sohan', 'vera', 'vik', 'lila'] as $outsider) {
        expect(bellOf($studio, $outsider))->toBe([], $outsider);
    }
    // When the BOQ moves to Ekta, Ekta hears about this lead and Esha no longer does.
    Desk::give($studio, (object) ['public_id' => DB::table('leads')->where('id', $quote->lead_id)->value('public_id')], 'ekta');
    expect(array_keys(bellOf($studio, 'ekta')))->toContain('opened', 'remark', 'given')->and(bellOf($studio, 'esha'))->toBe([]);
});

// ---------------------------------------------------------------- 5. the client's answer

it('tells the team the client said no', function (string $decider, array $told): void {
    [$studio, $lead, , $quote] = bellSent($this);
    DB::table('boq_quotations')->where('id', $quote->id)->update(['sent_at' => now()->subDays(9)]);
    DB::table('lead_boq_assignments')->where('tenant_id', $studio['tenant'])->update(['assigned_at' => now()->subDays(9)]);
    DB::table('lead_boq_requests')->where('tenant_id', $studio['tenant'])->update(['created_at' => now()->subDays(9)]);
    Desk::as($this, $studio, $decider);
    $this->postJson($quote->url.'/reject', ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision, 'reason' => 'Budget is too high'])->assertOk();

    expect(bellSorted(bellHeard($studio)))->toBe(bellExpect($told, ['rejected']));
    expect(bellOf($studio, 'esha')['rejected'])->title->toBe('Client said no to the quotation: Alpha Client')->tag->toBe('Quotation rejected')
        ->meta->toBe($quote->number.' · Budget is too high')->href->toBe('/quotations/'.strtolower($quote->number));
})->with([
    'recorded by Sales' => ['sara', ['owner', 'mona', 'bela', 'esha']],
    'recorded by the Owner' => ['owner', ['mona', 'bela', 'esha', 'sara']],
    'recorded by the Manager' => ['mona', ['owner', 'bela', 'esha', 'sara']],
]);

it('tells the team the quotation is final, and asks for the project', function (string $decider, array $told): void {
    [$studio, $lead, , $quote] = bellSent($this);
    DB::table('boq_quotations')->where('id', $quote->id)->update(['sent_at' => now()->subDays(9)]);
    DB::table('lead_boq_assignments')->where('tenant_id', $studio['tenant'])->update(['assigned_at' => now()->subDays(9)]);
    DB::table('lead_boq_requests')->where('tenant_id', $studio['tenant'])->update(['created_at' => now()->subDays(9)]);
    Desk::as($this, $studio, $decider);
    $this->postJson($quote->url.'/accept', ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision])->assertOk();

    expect(bellSorted(bellHeard($studio)))->toBe(bellExpect($told, ['final']));
    $deciderName = $studio[$decider]->user->name;
    // Whoever creates projects is asked to create it; the others read who recorded the yes.
    expect(bellOf($studio, 'esha')['final'])->title->toBe('Quotation final: Alpha Client')->tag->toBe('Quotation final')->alert->toBeTrue()
        ->meta->toBe($quote->number.' · ₹1,180.00 · marked final by '.$deciderName);
    expect(bellOf($studio, $decider === 'mona' ? 'owner' : 'mona')['final']['meta'])->toBe($quote->number.' · ₹1,180.00 · create the client & project');
    // The BOQ Lead creates projects too; the salesperson does not, and reads who recorded the yes.
    expect(bellOf($studio, 'bela')['final']['meta'])->toBe($quote->number.' · ₹1,180.00 · create the client & project');
    if ($decider !== 'sara') {
        expect(bellOf($studio, 'sara')['final']['meta'])->toBe($quote->number.' · ₹1,180.00 · marked final by '.$deciderName);
    }
})->with([
    'recorded by Sales' => ['sara', ['owner', 'mona', 'bela', 'esha']],
    'recorded by the Owner' => ['owner', ['mona', 'bela', 'esha', 'sara']],
    'recorded by the Manager' => ['mona', ['owner', 'bela', 'esha', 'sara']],
]);

it('replaces the final line by the project line once the project exists', function (string $creator, bool $visited, array $told): void {
    [$studio, $lead, , $quote] = bellSent($this);
    DB::table('boq_quotations')->where('id', $quote->id)->update(['sent_at' => now()->subDays(9)]);
    DB::table('lead_boq_assignments')->where('tenant_id', $studio['tenant'])->update(['assigned_at' => now()->subDays(9)]);
    DB::table('lead_boq_requests')->where('tenant_id', $studio['tenant'])->update(['created_at' => now()->subDays(9)]);
    if ($visited) {
        Desk::inStudio($studio, fn () => app(LeadWork::class)->schedule($lead->public_id, [
            'kind' => 'site_visit', 'starts_at' => now()->addDay()->toDateTimeString(), 'assignee' => $studio['vik']->public_id,
            'location' => 'Plot 12, Civil Lines', 'request_key' => (string) Str::uuid(),
        ], $studio['lila']->user->id));
    }
    Desk::as($this, $studio, 'sara');
    $this->postJson($quote->url.'/accept', ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision])->assertOk();
    $final = Desk::quoteRow($quote->public_id);

    Desk::inStudio($studio, fn () => app(ConvertLead::class)->convert($studio[$creator]->user, $final->public_id, [
        'request_key' => (string) Str::uuid(), 'revision' => (int) $final->revision,
        'lead_revision' => (int) DB::table('leads')->where('id', $lead->id)->value('revision'), 'project_name' => 'Alpha residence',
    ]));

    expect(bellSorted(bellHeard($studio)))->toBe(bellExpect($told, ['project']));
    expect(bellOf($studio, 'sara')['project'])->title->toBe('Project created: Alpha residence')->tag->toBe('New project')->alert->toBeTrue()
        ->meta->toBe('From Alpha Client · quotation '.$quote->number.' · by '.$studio[$creator]->user->name)
        ->href->toBe('/leads/'.$lead->url_reference);
    expect(bellOf($studio, 'esha')['project']['href'])->toStartWith('/conversions/');
    if ($visited) {
        expect(bellOf($studio, 'lila')['project']['href'])->toBe('/site-visits/clients/'.$lead->url_reference);
    }
})->with([
    'created by the Manager, no site visit' => ['mona', false, ['owner', 'bela', 'esha', 'sara']],
    'created by the Owner, no site visit' => ['owner', false, ['mona', 'bela', 'esha', 'sara']],
    'created by the Manager, the lead had a site visit' => ['mona', true, ['owner', 'bela', 'esha', 'sara', 'lila']],
]);

// ---------------------------------------------------------------- 6. limits

it('keeps every line inside its own studio', function (): void {
    [$studio, , , $quote] = bellSent($this);
    [$public, $key] = bellLink($this, $studio, $quote);
    $this->post($public.'/document', [], $key)->assertOk();
    $this->postJson($public.'/remark', ['remark' => 'Change the colour'], $key)->assertCreated();
    $other = Desk::studio($this);

    expect(bellHeard($studio))->not->toBe([])->and(bellHeard($other))->toBe([]);
});

it('rings for two hours, stays for seven days and then goes', function (int $ageMinutes, ?bool $rings): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Alpha Client', 'sara', 'switch');
    Desk::give($studio, $lead, 'esha');
    DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->update(['assigned_at' => now()->subMinutes($ageMinutes)]);

    $line = bellOf($studio, 'esha')['given'] ?? null;
    $rings === null ? expect($line)->toBeNull() : expect($line['alert'])->toBe($rings);
})->with([
    'just now' => [1, true],
    'an hour ago' => [60, true],
    'just under two hours' => [119, true],
    'just over two hours' => [121, false],
    'three days ago' => [3 * 1440, false],
    'just under seven days' => [7 * 1440 - 5, false],
    'just over seven days' => [7 * 1440 + 5, null],
]);

it('does not ring for members who left', function (): void {
    [$studio, , , $quote] = bellSent($this);
    [$public, $key] = bellLink($this, $studio, $quote);
    $this->postJson($public.'/remark', ['remark' => 'Change the colour'], $key)->assertCreated();
    bellSuspend($studio, 'esha', 'sara');

    expect(bellOf($studio, 'esha'))->toBe([])->and(bellOf($studio, 'sara'))->toBe([])->and(array_keys(bellOf($studio, 'bela')))->toContain('remark');
});

it('shows the bell lines and the opened quotations on the notifications page', function (string $who, bool $sees, ?string $link): void {
    [$studio, $lead, , $quote] = bellSent($this);
    [$public, $key] = bellLink($this, $studio, $quote);
    $this->post($public.'/document', [], $key)->assertOk();
    $this->postJson($public.'/remark', ['remark' => 'Change the colour'], $key)->assertCreated();
    Desk::as($this, $studio, $who);

    $page = $this->get(Desk::APP.'/notifications')->assertOk();
    if ($sees) {
        $page->assertSee('Client asked for a change: Alpha Client')->assertSee($quote->number)
            ->assertSee(str_replace([':lead', ':quote'], [$lead->url_reference, strtolower($quote->number)], $link), false);
    } else {
        $page->assertDontSee('Client asked for a change: Alpha Client')->assertDontSee($quote->number);
    }
})->with([
    'the handler' => ['sara', true, '/leads/:lead/quotations/:quote'],
    'the Maker of the lead' => ['esha', true, '/quotations/:quote'],
    'BOQ Lead' => ['bela', true, '/quotations/:quote'],
    'Owner' => ['owner', true, '/quotations/:quote'],
    'another Maker' => ['ekta', false, null],
    'another Sales member' => ['sohan', false, null],
    'Viewer' => ['vera', false, null],
    'Site Visitor Lead' => ['lila', false, null],
]);
