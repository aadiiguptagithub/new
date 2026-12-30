<?php

// BOQ audit · the rules a BOQ and its quotation keep, each one tried from every side.
//   5  A BOQ whose quotation is with the client, is final or became a project cannot be archived.
//   4  Once the project exists no further quotation is prepared from the BOQ, and the page says so.
//   11 A quotation is addressed to the lead as the lead reads today, until it goes to the client.
//   14 A "valid until" date that has passed is refused, on the BOQ and when the quotation is prepared.
//   16 Installment percentages may miss 100 by their rounding only (33.33 × 3).
//   17 The plan counts quotations, not their versions.
//   19 An empty BOQ and a BOQ with unmeasured items say which of the two is the problem.

use App\Domain\Boq\BoqAccess;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Crm\ConvertLead;
use App\Support\DisplayTime;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** A lead on the desk, given to Esha, with her priced BOQ: [studio, lead, boq]. */
function ruleBoq(TestCase $test, string $leadName = 'Alpha Client', ?array $studio = null): array
{
    $studio ??= Desk::studio($test);
    Desk::plan($studio, ['boq_pdf_only' => false, 'personal_whatsapp' => true, 'storage_limit_bytes' => 1_073_741_824]);
    $lead = Desk::lead($studio, $leadName);
    Desk::give($studio, $lead, 'esha');

    return [$studio, $lead, Desk::boq($studio, $lead, 'esha')];
}

function ruleRevision(array $boq): int
{
    return (int) DB::table('boq_templates')->where('public_id', $boq['scope'])->value('revision');
}

function ruleScope(array $boq): object
{
    return DB::table('boq_templates')->where('public_id', $boq['scope'])->firstOrFail();
}

/** Saves the BOQ's quotation settings as a member; $fields replace the unchanged defaults. */
function ruleSettings(TestCase $test, array $studio, array $boq, array $fields, string $by = 'esha'): TestResponse
{
    Desk::as($test, $studio, $by);

    return $test->postJson(Desk::APP.'/boqs/'.$boq['scope'].'/settings', $fields + ['request_key' => (string) Str::uuid(), 'revision' => ruleRevision($boq),
        'budget' => '0', 'additional_charge' => '0', 'charge_tax_percent' => '0', 'charge_label' => 'Additional work']);
}

function ruleArchive(TestCase $test, array $studio, array $boq, string $by = 'bela', string $status = 'archived', string $prefix = '/boq-templates/'): TestResponse
{
    Desk::as($test, $studio, $by);

    return $test->postJson(Desk::APP.$prefix.$boq['scope'].'/update', ['request_key' => (string) Str::uuid(), 'revision' => ruleRevision($boq),
        'name' => ruleScope($boq)->name, 'status' => $status]);
}

/** The client said yes and the Manager created the project. */
function ruleProject(TestCase $test, array $studio, object $lead, object $quote): void
{
    $sent = $quote->sent_at === null ? Desk::send($studio, Desk::setQuote($studio, $quote, 'approved'), 'bela') : $quote;
    Desk::as($test, $studio, 'sara');
    $test->postJson($sent->url.'/accept', ['request_key' => (string) Str::uuid(), 'revision' => (int) Desk::quoteRow($sent->public_id)->revision])->assertOk();
    $final = Desk::quoteRow($sent->public_id);
    Desk::inStudio($studio, fn () => app(ConvertLead::class)->convert($studio['mona']->user, $final->public_id, [
        'request_key' => (string) Str::uuid(), 'revision' => (int) $final->revision,
        'lead_revision' => (int) DB::table('leads')->where('id', $lead->id)->value('revision'), 'project_name' => 'Alpha residence',
    ]));
}

function rulePrepare(TestCase $test, array $studio, array $boq, string $by = 'esha'): TestResponse
{
    Desk::as($test, $studio, $by);

    return $test->postJson(Desk::APP.'/boqs/'.$boq['scope'].'/prepare-quotation', ['request_key' => (string) Str::uuid(), 'revision' => ruleRevision($boq)]);
}

function ruleRecipient(object $quote): array
{
    return json_decode(DB::table('boq_quotations')->where('id', $quote->id)->value('snapshot'), true, flags: JSON_THROW_ON_ERROR)['recipient'];
}

// ---------------------------------------------------------------- 5. archiving a BOQ

it('archives a BOQ only while none of its quotations binds the studio', function (?string $state, int $status, ?string $says): void {
    if ($state === 'no quotation') {
        [$studio, , $boq] = ruleBoq($this);
        $number = null;
    } else {
        [$studio, , $boq, $quote] = Desk::quoted($this, $state === 'draft' ? null : ($state === 'queued for sending' ? 'approved' : $state));
        if ($state === 'queued for sending') {
            DB::table('boq_quotations')->where('id', $quote->id)->update(['status' => 'send_queued']);
        }
        $number = $quote->number;
    }

    $response = ruleArchive($this, $studio, $boq)->assertStatus($status);

    expect(ruleScope($boq)->status)->toBe($status === 200 ? 'archived' : 'active');
    if ($says !== null) {
        $response->assertJsonPath('message', str_replace(':number', (string) $number, $says));
    }
})->with([
    'no quotation yet' => ['no quotation', 200, null],
    'a draft nobody reviewed' => ['draft', 200, null],
    'a draft waiting for approval' => ['pending', 200, null],
    'an approved draft' => ['approved', 200, null],
    'a draft sent back' => ['returned', 200, null],
    'the client said no' => ['rejected', 200, null],
    'only a replaced version' => ['superseded', 200, null],
    'queued for sending' => ['queued for sending', 409, "Quotation :number of this BOQ is with the client. Record the client's answer before archiving the BOQ."],
    'with the client' => ['sent', 409, "Quotation :number of this BOQ is with the client. Record the client's answer before archiving the BOQ."],
    'final' => ['accepted', 409, 'Quotation :number of this BOQ is final, so the BOQ cannot be archived.'],
]);

it('refuses to archive for every member and on both addresses', function (string $who, string $prefix, int $status): void {
    [$studio, , $boq] = Desk::quoted($this, 'accepted');

    ruleArchive($this, $studio, $boq, $who, 'archived', $prefix)->assertStatus($status);

    expect(ruleScope($boq)->status)->toBe('active');
})->with([
    'Owner' => ['owner', '/boq-templates/', 409],
    'Manager' => ['mona', '/boq-templates/', 409],
    'BOQ Lead' => ['bela', '/boq-templates/', 409],
    'the Maker of the lead' => ['esha', '/boq-templates/', 409],
    'Owner on the API address' => ['owner', '/api/v1/boq-templates/', 409],
    'the Maker on the API address' => ['esha', '/api/v1/boq-templates/', 409],
    'another Maker cannot even open it' => ['ekta', '/boq-templates/', 404],
    'Sales has no BOQ access' => ['sara', '/boq-templates/', 403],
    'Viewer cannot change a BOQ' => ['vera', '/boq-templates/', 403],
]);

it('keeps a BOQ that became a project, whatever is tried', function (string $who): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, 'approved');
    ruleProject($this, $studio, $lead, $quote);

    ruleArchive($this, $studio, $boq, $who)->assertStatus(409)->assertJsonPath('message', 'A project was created from this BOQ, so it cannot be archived.');

    expect(ruleScope($boq)->status)->toBe('active');
})->with(['owner', 'mona', 'bela', 'esha']);

it('lets the studio start over after the client said no', function (): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, 'approved');
    $sent = Desk::send($studio, $quote, 'bela');
    ruleArchive($this, $studio, $boq)->assertStatus(409);

    Desk::as($this, $studio, 'sara');
    $this->postJson($sent->url.'/reject', ['request_key' => (string) Str::uuid(), 'revision' => (int) $sent->revision, 'reason' => 'Wants a different design'])->assertOk();
    ruleArchive($this, $studio, $boq)->assertOk();

    // The lead is free for a fresh BOQ, and the old quotation still reads as the client left it.
    $fresh = Desk::boq($studio, $lead, 'esha');
    expect($fresh['scope'])->not->toBe($boq['scope'])->and(Desk::quoteRow($quote->public_id)->status)->toBe('rejected');
});

it('still renames a BOQ whose quotation is final, and still archives a template', function (): void {
    [$studio, , $boq] = Desk::quoted($this, 'accepted');
    Desk::as($this, $studio, 'bela');
    $this->postJson(Desk::APP.'/boq-templates/'.$boq['scope'].'/update', ['request_key' => (string) Str::uuid(), 'revision' => ruleRevision($boq),
        'name' => 'Alpha villa BOQ', 'status' => 'active'])->assertOk();
    expect(ruleScope($boq))->name->toBe('Alpha villa BOQ')->status->toBe('active');

    $template = Desk::inStudio($studio, fn () => app(BoqTemplateService::class)->mutate('create', ['name' => 'Standard 2BHK', 'kind' => 'template', 'type' => 'project', 'request_key' => (string) Str::uuid()]));
    Desk::as($this, $studio, 'bela');
    $this->postJson(Desk::APP.'/boq-templates/'.$template['document'].'/update', ['request_key' => (string) Str::uuid(), 'revision' => 1,
        'name' => 'Standard 2BHK', 'status' => 'archived'])->assertOk();
    expect(DB::table('boq_templates')->where('public_id', $template['document'])->value('status'))->toBe('archived');
});

// ---------------------------------------------------------------- 4. after the project

it('prepares no further quotation once the project exists', function (string $who): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, 'approved');
    ruleProject($this, $studio, $lead, $quote);
    $before = DB::table('boq_quotations')->where('tenant_id', $studio['tenant'])->count();

    // Unchanged BOQ: the button opens the final quotation, nothing new is made.
    rulePrepare($this, $studio, $boq, $who)->assertOk()->assertJsonPath('quotation', $quote->public_id);

    // Changed BOQ: a new version is refused, with the reason.
    Desk::editBoq($studio, $boq);
    rulePrepare($this, $studio, $boq, $who)->assertStatus(409)->assertJsonPath('message', BoqQuotations::PROJECT_CREATED);

    expect(DB::table('boq_quotations')->where('tenant_id', $studio['tenant'])->count())->toBe($before)
        ->and(Desk::quoteRow($quote->public_id))->status->toBe('accepted')->is_final->toBe(1);
})->with(['owner', 'mona', 'bela', 'esha']);

it('refuses the quotation from a saved version too, once the project exists', function (): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, 'approved');
    ruleProject($this, $studio, $lead, $quote);
    Desk::editBoq($studio, $boq);
    $version = Desk::inStudio($studio, fn () => app(BoqWorkspace::class)->mutate($studio['owner']->user, $boq['scope'], 'snapshot', ['revision' => ruleRevision($boq), 'request_key' => (string) Str::uuid()])['version']);

    Desk::as($this, $studio, 'owner');
    $this->postJson(Desk::APP.'/api/v1/quotations', ['version' => $version, 'request_key' => (string) Str::uuid()])
        ->assertStatus(409)->assertJsonPath('message', BoqQuotations::PROJECT_CREATED);
});

it('shows on the BOQ page that the quotation is closed after the project', function (string $who, bool $edited): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, 'approved');
    Desk::as($this, $studio, $who);
    $this->get(Desk::APP.'/boqs/'.$boq['scope'])->assertOk()->assertSee('data-boq-prepare', false)->assertDontSee('data-boq-project-created', false);

    ruleProject($this, $studio, $lead, $quote);
    if ($edited) {
        Desk::editBoq($studio, $boq);
    }
    Desk::as($this, $studio, $who);
    $this->get(Desk::APP.'/boqs/'.$boq['scope'])->assertOk()
        ->assertSee('data-boq-project-created', false)->assertSee('The project is created.')->assertSee('data-boq-quotation-closed', false)
        ->assertSee($quote->number)->assertDontSee('data-boq-prepare', false)->assertDontSee('Prepare Quotation V');
})->with([
    'Owner, BOQ unchanged' => ['owner', false],
    'Owner, BOQ edited afterwards' => ['owner', true],
    'BOQ Lead, BOQ edited afterwards' => ['bela', true],
    'the Maker, BOQ unchanged' => ['esha', false],
    'the Maker, BOQ edited afterwards' => ['esha', true],
]);

// ---------------------------------------------------------------- 11. who the quotation is addressed to

it('addresses a new quotation to the lead as the lead reads today', function (array $change): void {
    [$studio, $lead, $boq] = ruleBoq($this);
    // The BOQ version is saved first, with the old details in it.
    Desk::inStudio($studio, fn () => app(BoqWorkspace::class)->mutate($studio['esha']->user, $boq['scope'], 'snapshot', ['revision' => ruleRevision($boq), 'request_key' => (string) Str::uuid()]));
    $old = (array) DB::table('leads')->where('id', $lead->id)->first(['name', 'email', 'phone']);
    DB::table('leads')->where('id', $lead->id)->update($change);

    $quote = Desk::quoteRow(rulePrepare($this, $studio, $boq)->assertOk()->json('quotation'));

    expect(ruleRecipient($quote))->toMatchArray($change + $old)->id->toBe($lead->public_id);
    Desk::as($this, $studio, 'esha');
    $this->get($quote->url)->assertOk()->assertSee($change['name'] ?? $old['name']);
})->with([
    'the name was corrected' => [['name' => 'Alpha Mehta']],
    'the email was corrected' => [['email' => 'alpha.mehta@example.test']],
    'the phone was corrected' => [['phone' => '+919811122233']],
    'all three were corrected' => [['name' => 'Alpha Mehta', 'email' => 'alpha.mehta@example.test', 'phone' => '+919811122233']],
    'the email was removed' => [['email' => null]],
]);

it('brings a draft up to date with the lead the next time it is prepared, and keeps its review', function (?string $state): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, $state);
    DB::table('leads')->where('id', $lead->id)->update(['name' => 'Alpha Mehta', 'phone' => '+919811122233']);
    $eventsBefore = Desk::events($quote);

    rulePrepare($this, $studio, $boq)->assertOk()->assertJsonPath('quotation', $quote->public_id);

    $after = Desk::quoteRow($quote->public_id);
    expect(ruleRecipient($after))->name->toBe('Alpha Mehta')->phone->toBe('+919811122233')
        ->and((int) $after->revision)->toBe((int) $quote->revision + 1)
        ->and($after->status)->toBe('draft')->and($after->review_state)->toBe($state)
        ->and($after->snapshot_hash)->toBe(app(BoqQuotations::class)->fingerprint(json_decode($after->snapshot, true)))
        ->and(Desk::events($after))->toBe([...$eventsBefore, 'recipient_updated']);
    // The paper reads the new name and still verifies.
    Desk::as($this, $studio, 'esha');
    $this->get($after->url)->assertOk()->assertSeeInOrder(['Prepared for', 'Alpha Mehta'])->assertDontSee('Alpha Client</strong>', false);

    // Nothing changed since: preparing again touches nothing.
    rulePrepare($this, $studio, $boq)->assertOk();
    expect((int) Desk::quoteRow($quote->public_id)->revision)->toBe((int) $after->revision)->and(Desk::events($after))->toBe([...$eventsBefore, 'recipient_updated']);
})->with(['a fresh draft' => [null], 'waiting for approval' => ['pending'], 'approved' => ['approved'], 'sent back' => ['returned']]);

it('never changes a quotation that went to the client', function (string $state): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, $state);
    $before = Desk::quoteRow($quote->public_id);
    DB::table('leads')->where('id', $lead->id)->update(['name' => 'Alpha Mehta', 'email' => 'alpha.mehta@example.test', 'phone' => '+919811122233']);

    rulePrepare($this, $studio, $boq)->assertOk()->assertJsonPath('quotation', $quote->public_id);

    $after = Desk::quoteRow($quote->public_id);
    expect(ruleRecipient($after)['name'])->toBe('Alpha Client')
        ->and($after->snapshot_hash)->toBe($before->snapshot_hash)->and((int) $after->revision)->toBe((int) $before->revision)
        ->and(Desk::events($after))->not->toContain('recipient_updated');
})->with(['with the client' => ['sent'], 'final' => ['accepted']]);

it('puts the corrected name on the next version and leaves the sent one as it went', function (string $state): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, $state);
    DB::table('leads')->where('id', $lead->id)->update(['name' => 'Alpha Mehta']);
    Desk::editBoq($studio, $boq);

    $next = Desk::quoteRow(rulePrepare($this, $studio, $boq)->assertOk()->json('quotation'));

    expect($next->public_id)->not->toBe($quote->public_id)->and((int) $next->edition)->toBe(2)
        ->and(ruleRecipient($next)['name'])->toBe('Alpha Mehta')
        ->and(ruleRecipient(Desk::quoteRow($quote->public_id))['name'])->toBe('Alpha Client');
})->with(['V1 is with the client' => ['sent'], 'the client said no to V1' => ['rejected']]);

// ---------------------------------------------------------------- 14. valid until

it('accepts a valid-until date only from today on', function (?string $date, int $status): void {
    $this->travelTo('2026-12-27 06:30:00'); // noon in India
    [$studio, , $boq] = ruleBoq($this);
    $value = match ($date) {
        null, '' => $date,
        'yesterday' => '2026-12-26', 'last week' => '2026-12-20', 'last year' => '2025-12-27',
        'today' => '2026-12-27', 'tomorrow' => '2026-12-28', 'next month' => '2027-01-27', 'next year' => '2027-12-27',
        default => $date,
    };

    $response = ruleSettings($this, $studio, $boq, ['quote_valid_until' => $value])->assertStatus($status);

    $saved = ruleScope($boq)->quote_valid_until;
    if ($status === 200) {
        expect($saved)->toBe($value === '' ? null : $value);
    } else {
        expect($saved)->toBeNull();
        $response->assertJsonValidationErrors('quote_valid_until');
    }
})->with([
    'yesterday' => ['yesterday', 422], 'last week' => ['last week', 422], 'last year' => ['last year', 422],
    'today' => ['today', 200], 'tomorrow' => ['tomorrow', 200], 'next month' => ['next month', 200], 'next year' => ['next year', 200],
    'left empty' => ['', 200], 'no date' => [null, 200],
    'day first' => ['27-12-2026', 422], 'not a date' => ['soon', 422], 'an impossible date' => ['2026-13-40', 422], 'a date with time' => ['2026-12-28 10:00', 422],
]);

it('says why a passed date is refused', function (): void {
    $this->travelTo('2026-12-27 06:30:00');
    [$studio, , $boq] = ruleBoq($this);

    ruleSettings($this, $studio, $boq, ['quote_valid_until' => '2026-12-26'])->assertStatus(422)
        ->assertJsonPath('errors.quote_valid_until.0', 'The "valid until" date has already passed. Choose today or a later date, or leave it empty.');
    ruleSettings($this, $studio, $boq, ['quote_valid_until' => '27/12/2026'])->assertStatus(422)
        ->assertJsonPath('errors.quote_valid_until.0', 'Choose the "valid until" date from the calendar.');
});

it('counts today by the Indian date, not the server clock', function (string $utc, string $date, int $status): void {
    $this->travelTo($utc);
    [$studio, , $boq] = ruleBoq($this);

    ruleSettings($this, $studio, $boq, ['quote_valid_until' => $date])->assertStatus($status);
})->with([
    'late evening UTC is already the 28th in India: the 27th has passed' => ['2026-12-27 20:00:00', '2026-12-27', 422],
    'late evening UTC: the 28th is today' => ['2026-12-27 20:00:00', '2026-12-28', 200],
    'just before midnight in India the 27th still counts' => ['2026-12-27 18:25:00', '2026-12-27', 200],
    'just after midnight in India it does not' => ['2026-12-27 18:35:00', '2026-12-27', 422],
]);

it('keeps the other settings saveable on a BOQ whose old date has passed, as long as the date is not sent again', function (): void {
    [$studio, , $boq] = ruleBoq($this);
    DB::table('boq_templates')->where('public_id', $boq['scope'])->update(['quote_valid_until' => now()->subDays(10)->toDateString()]);

    ruleSettings($this, $studio, $boq, ['budget' => '500000'])->assertOk();
    expect((int) ruleScope($boq)->budget_minor)->toBe(50000000);

    ruleSettings($this, $studio, $boq, ['quote_valid_until' => now()->subDays(10)->toDateString()])->assertStatus(422);
});

it('prepares no quotation from a BOQ whose valid-until date has passed', function (int $daysAgo, bool $refused): void {
    [$studio, , $boq] = ruleBoq($this);
    DB::table('boq_templates')->where('public_id', $boq['scope'])->update(['quote_valid_until' => DisplayTime::now()->subDays($daysAgo)->toDateString()]);

    $response = rulePrepare($this, $studio, $boq);

    if ($refused) {
        $response->assertStatus(409)->assertJsonPath('message', BoqQuotations::PAST_VALIDITY);
        expect(DB::table('boq_quotations')->where('tenant_id', $studio['tenant'])->count())->toBe(0);

        // With a new date the same BOQ is quoted.
        ruleSettings($this, $studio, $boq, ['quote_valid_until' => DisplayTime::now()->addDays(15)->toDateString()])->assertOk();
        rulePrepare($this, $studio, $boq)->assertOk();
        expect(DB::table('boq_quotations')->where('tenant_id', $studio['tenant'])->count())->toBe(1);
    } else {
        $response->assertOk();
    }
})->with(['passed yesterday' => [1, true], 'passed a month ago' => [30, true], 'ends today' => [0, false], 'ends tomorrow' => [-1, false]]);

// ---------------------------------------------------------------- 16. installments

it('takes installment percentages that total 100 within their rounding', function (array $percents, int $status, ?string $says = null): void {
    [$studio, , $boq] = ruleBoq($this);
    $rows = [];
    foreach ($percents as $index => $percent) {
        $rows[] = ['label' => 'Stage '.($index + 1), 'percent' => $percent];
    }

    $response = ruleSettings($this, $studio, $boq, ['payment_schedule_present' => true, 'installments' => $rows])->assertStatus($status);

    $saved = ruleScope($boq)->payment_schedule;
    if ($status === 200) {
        expect(array_column(json_decode((string) $saved, true), 'label'))->toBe(array_column($rows, 'label'));
    } else {
        expect($saved)->toBeNull();
        if ($says !== null) {
            $response->assertJsonPath('errors.installments.0', $says);
        }
    }
})->with([
    'one installment of 100' => [['100'], 200],
    'two halves' => [['50', '50'], 200],
    'three equal thirds (99.99)' => [['33.33', '33.33', '33.33'], 200],
    'thirds with the last one rounded up' => [['33.33', '33.33', '33.34'], 200],
    'two parts of a third (99.99)' => [['33.33', '66.66'], 200],
    'six equal sixths (100.02)' => [['16.67', '16.67', '16.67', '16.67', '16.67', '16.67'], 200],
    'seven equal sevenths (100.03)' => [['14.29', '14.29', '14.29', '14.29', '14.29', '14.29', '14.29'], 200],
    'the usual 40-40-20' => [['40', '40', '20'], 200],
    'decimals that add up' => [['12.5', '37.5', '50'], 200],
    'three decimals are rounded to two' => [['33.333', '33.333', '33.334'], 200],
    'a single 99.99 is not 100' => [['99.99'], 422, 'Payment installment percentages must total 100% (currently 99.99%).'],
    'thirds short by two hundredths' => [['33.33', '33.33', '33.32'], 422, 'Payment installment percentages must total 100% (currently 99.98%).'],
    'sevenths rounded down (99.96)' => [['14.28', '14.28', '14.28', '14.28', '14.28', '14.28', '14.28'], 422, 'Payment installment percentages must total 100% (currently 99.96%).'],
    'ten short' => [['40', '40', '10'], 422, 'Payment installment percentages must total 100% (currently 90%).'],
    'ten over' => [['60', '50'], 422, 'Payment installment percentages must total 100% (currently 110%).'],
    'half a percent over' => [['50', '50.5'], 422, 'Payment installment percentages must total 100% (currently 100.5%).'],
]);

it('explains a wrong installment row', function (array $row, string $field, string $says): void {
    [$studio, , $boq] = ruleBoq($this);

    $errors = ruleSettings($this, $studio, $boq, ['payment_schedule_present' => true, 'installments' => [$row, ['label' => 'Rest', 'percent' => '50']]])
        ->assertStatus(422)->json('errors');

    expect($errors[$field][0] ?? null)->toBe($says);

    expect(ruleScope($boq)->payment_schedule)->toBeNull();
})->with([
    'zero percent' => [['label' => 'Advance', 'percent' => '0'], 'installments.0.percent', 'An installment percentage must be more than 0.'],
    'a negative percent' => [['label' => 'Advance', 'percent' => '-10'], 'installments.0.percent', 'An installment percentage must be more than 0.'],
    'more than 100' => [['label' => 'Advance', 'percent' => '150'], 'installments.0.percent', 'An installment percentage cannot be more than 100.'],
    'words' => [['label' => 'Advance', 'percent' => 'half'], 'installments.0.percent', 'Enter each installment percentage as a number, for example 40.'],
    'a percent without a name' => [['label' => '', 'percent' => '50'], 'installments.0.label', 'Enter an installment name.'],
    'a name without a percent' => [['label' => 'Advance', 'percent' => ''], 'installments.0.percent', 'Enter an installment percentage.'],
]);

it('splits the quotation total over the installments to the last paisa', function (array $percents, array $labels): void {
    [$studio, , $boq] = ruleBoq($this);
    $rows = [];
    foreach ($percents as $index => $percent) {
        $rows[] = ['label' => 'Stage '.($index + 1), 'percent' => $percent];
    }
    ruleSettings($this, $studio, $boq, ['payment_schedule_present' => true, 'installments' => $rows])->assertOk();

    $quote = Desk::quoteRow(rulePrepare($this, $studio, $boq)->assertOk()->json('quotation'));
    $schedule = json_decode($quote->snapshot, true)['payment_schedule'];

    // 10 sqft at ₹100 + 18% GST = ₹1,180.00
    expect(array_sum(array_column($schedule, 'amount_minor')))->toBe(118000)
        ->and(array_map(fn (array $stage): string => (string) $stage['percent'], $schedule))->toBe($labels);
})->with([
    'thirds: the last stage takes the rest' => [['33.33', '33.33', '33.33'], ['33.33', '33.33', '33.34']],
    'sixths: the last stage takes the rest' => [['16.67', '16.67', '16.67', '16.67', '16.67', '16.67'], ['16.67', '16.67', '16.67', '16.67', '16.67', '16.65']],
    '40-40-20 stays as typed' => [['40', '40', '20'], ['40', '40', '20']],
    'one stage' => [['100'], ['100']],
]);

// ---------------------------------------------------------------- 17. the plan limit

it('counts a quotation once, whatever its number of versions', function (int $limit, int $allowedBoqs): void {
    $studio = Desk::studio($this);
    Desk::plan($studio, ['quotation_limit' => $limit]);
    $made = 0;
    foreach (['Alpha Client', 'Beta Client', 'Gamma Client'] as $index => $name) {
        [, , $boq] = ruleBoq($this, $name, $studio);
        Desk::plan($studio, ['quotation_limit' => $limit]);
        if ($index >= $allowedBoqs) {
            expect(fn () => Desk::quote($studio, $boq, 'esha'))->toThrow(ValidationException::class, "Your current plan allows up to {$limit} quotations. Upgrade your plan in Billing to create more.");

            continue;
        }
        // Three versions of the same quotation, each sent before the next is made: only the first one counts.
        $first = $latest = Desk::quote($studio, $boq, 'esha');
        foreach ([2, 3] as $edition) {
            Desk::send($studio, $latest);
            Desk::editBoq($studio, $boq);
            $latest = Desk::quote($studio, $boq, 'esha');
            expect((int) $latest->edition)->toBe($edition);
        }
        $made++;
        expect(BoqAccess::quotationsUsed($studio['tenant']))->toBe($made)->and($first->edition)->toBe(1);
    }

    expect(DB::table('boq_quotations')->where('tenant_id', $studio['tenant'])->count())->toBe($made * 3);
})->with([
    'a plan with one quotation' => [1, 1],
    'a plan with two quotations' => [2, 2],
    'a plan with three quotations' => [3, 3],
    'no limit' => [0, 3],
]);

it('still lets a studio at its limit revise the quotations it has', function (string $state, int $edition): void {
    [$studio, , $boq, $quote] = Desk::quoted($this, $state);
    Desk::plan($studio, ['quotation_limit' => 1]);
    Desk::editBoq($studio, $boq);

    $next = Desk::quote($studio, $boq, 'esha');

    // A draft that never went out keeps its version number for the one that replaces it.
    expect((int) $next->edition)->toBe($edition)->and($next->public_id)->not->toBe($quote->public_id)->and(BoqAccess::quotationsUsed($studio['tenant']))->toBe(1);
})->with(['after a draft' => ['approved', 1], 'after it was sent' => ['sent', 2], 'after the client said no' => ['rejected', 2]]);

it('counts each studio on its own', function (): void {
    [$studio] = Desk::quoted($this, 'sent');
    [$other] = Desk::quoted($this, 'sent');
    [, , $boq] = ruleBoq($this, 'Beta Client', $other);
    Desk::quote($other, $boq, 'esha');

    expect(BoqAccess::quotationsUsed($studio['tenant']))->toBe(1)->and(BoqAccess::quotationsUsed($other['tenant']))->toBe(2);
});

// ---------------------------------------------------------------- 19. what stops a BOQ version

it('says whether the BOQ is empty or which items still need a measurement', function (int $priced, int $unmeasured, ?string $says): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Alpha Client');
    Desk::give($studio, $lead, 'esha');
    if ($priced > 0) {
        $boq = Desk::boq($studio, $lead, 'esha');
    } else {
        $scope = Desk::inStudio($studio, fn () => app(BoqTemplateService::class)->mutate('create', ['name' => 'Alpha BOQ', 'kind' => 'scope', 'type' => 'project', 'lead' => $lead->public_id, 'request_key' => (string) Str::uuid()]));
        $room = Desk::inStudio($studio, fn () => app(BoqTemplateService::class)->mutate('group', ['name' => 'Living room', 'type' => 'room', 'revision' => 1, 'request_key' => (string) Str::uuid()], $scope['document']));
        $boq = ['scope' => $scope['document'], 'room' => $room['group']];
    }
    // More lines from the rate library, left without a measurement.
    $item = DB::table('boq_catalogue_item_versions as version')->join('boq_catalogue_items as item', 'item.current_version_id', '=', 'version.id')
        ->where('item.tenant_id', $studio['tenant'])->value('version.public_id');
    for ($i = 0; $i < $unmeasured; $i++) {
        if ($item === null) {
            $other = ruleBoq($this, 'Library Client '.$i, $studio);
            $item = DB::table('boq_catalogue_item_versions as version')->join('boq_catalogue_items as item', 'item.current_version_id', '=', 'version.id')
                ->where('item.tenant_id', $studio['tenant'])->value('version.public_id');
        }
        Desk::inStudio($studio, fn () => app(BoqTemplateService::class)->mutate('line', ['group' => $boq['room'], 'catalogue_version' => $item, 'quantity' => '5',
            'revision' => ruleRevision($boq), 'request_key' => (string) Str::uuid()], $boq['scope']));
    }

    foreach (['snapshot', 'prepare-quotation'] as $step) {
        Desk::as($this, $studio, 'esha');
        $response = $this->postJson(Desk::APP.'/boqs/'.$boq['scope'].'/'.$step, ['request_key' => (string) Str::uuid(), 'revision' => ruleRevision($boq)]);
        $says === null ? $response->assertOk() : $response->assertStatus(409)->assertJsonPath('message', $says);
    }
})->with([
    'a room and nothing in it' => [0, 0, 'This BOQ has no items yet. Add at least one item with its measurement before saving a version.'],
    'one item, not measured' => [0, 1, '1 item still needs a measurement. Calculate it before saving a BOQ version.'],
    'a priced item and one not measured' => [1, 1, '1 item still needs a measurement. Calculate it before saving a BOQ version.'],
    'a priced item and three not measured' => [1, 3, '3 items still need a measurement. Calculate them before saving a BOQ version.'],
    'everything measured' => [1, 0, null],
]);
