<?php

// The version printed on a quotation (V1, V2 …) counts what the client received.
//  1. The next quotation of a BOQ takes a new number only when the one before it reached the client.
//     A draft that was sent back, or replaced before it went out, hands its number on.
//  2. So the quotations a client holds are numbered V1, V2, V3 without a gap, whatever happened inside the studio.
//  3. The BOQ Builder names the version its button will make, and says what the client holds meanwhile.
//  4. Preparing a draft never says it was sent: the message tells the member what comes next.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\QuotationDelivery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function verRevision(array $boq): int
{
    return (int) DB::table('boq_templates')->where('public_id', $boq['scope'])->value('revision');
}

/** Changes the BOQ and prepares its next quotation with the builder's own button. */
function verNext(TestCase $test, array $studio, array $boq, string $by = 'esha'): object
{
    Desk::editBoq($studio, $boq);
    Desk::as($test, $studio, $by);

    return Desk::quoteRow($test->postJson(Desk::APP.'/boqs/'.$boq['scope'].'/prepare-quotation',
        ['request_key' => (string) Str::uuid(), 'revision' => verRevision($boq)])->assertOk()->json('quotation'));
}

/** What happens to the newest quotation before the BOQ is changed again; null leaves it a draft nobody reviewed. */
function verStep(array $studio, object $quote, ?string $step): object
{
    return match ($step) {
        null => $quote,
        'sent' => Desk::send($studio, $quote),
        'rejected' => Desk::setQuote($studio, Desk::send($studio, $quote), 'rejected'),
        default => Desk::setQuote($studio, $quote, $step),
    };
}

/** @return list<int> the versions of the quotations of a BOQ, oldest first */
function verEditions(array $boq, bool $sentOnly = false): array
{
    $scope = (int) DB::table('boq_templates')->where('public_id', $boq['scope'])->value('id');

    return DB::table('boq_quotations')->where('template_id', $scope)->when($sentOnly, fn ($rows) => $rows->whereNotNull('sent_at'))
        ->orderBy('id')->pluck('edition')->map(fn ($edition): int => (int) $edition)->all();
}

function verPrinted(object $quote): int
{
    return (int) json_decode(DB::table('boq_quotations')->where('id', $quote->id)->value('snapshot'), true, flags: JSON_THROW_ON_ERROR)['edition'];
}

// ---------------------------------------------------------------- 1. when the number moves on

it('gives the next quotation a new number only when the one before it reached the client', function (?string $state, int $edition): void {
    [$studio, , $boq, $quote] = Desk::quoted($this, $state);

    $next = verNext($this, $studio, $boq);

    expect($next->public_id)->not->toBe($quote->public_id)
        ->and((int) $next->edition)->toBe($edition)
        // The printed document carries the same number as the record.
        ->and(verPrinted($next))->toBe($edition)
        ->and((int) $next->previous_id)->toBe((int) $quote->id)
        // The earlier quotation keeps what it was given.
        ->and((int) Desk::quoteRow($quote->public_id)->edition)->toBe(1)
        ->and(verPrinted($quote))->toBe(1);
})->with([
    'a draft nobody reviewed' => [null, 1],
    'a draft waiting for review' => ['pending', 1],
    'a draft that was sent back' => ['returned', 1],
    'an approved draft that never went out' => ['approved', 1],
    'a quotation with the client' => ['sent', 2],
    'the final quotation' => ['accepted', 2],
    'a quotation the client refused' => ['rejected', 2],
    'a sent quotation already replaced' => ['superseded', 2],
]);

it('counts every way a quotation reaches the client, and no other step', function (string $path, int $edition): void {
    [$studio, , $boq, $quote] = Desk::quoted($this);
    Desk::fakeSending();
    Desk::as($this, $studio, 'bela');
    $key = (string) Str::uuid();
    [$suffix, $body] = match ($path) {
        'approved only' => ['/review/approve', ['request_key' => $key, 'revision' => (int) $quote->revision]],
        'sent back' => ['/review/return', ['request_key' => $key, 'revision' => (int) $quote->revision, 'remark' => 'Wardrobe rate is too low']],
        'marked as sent' => ['/mark-sent', ['request_key' => $key, 'channel' => 'manual']],
        'web link' => ['/delivery/link', ['request_key' => $key, 'revision' => (int) $quote->revision]],
        'WhatsApp with link' => ['/share', ['channel' => 'whatsapp', 'include' => 'weblink', 'phone' => '9876543210']],
        'WhatsApp with PDF' => ['/share', ['channel' => 'whatsapp', 'include' => 'pdf', 'phone' => '9876543210']],
    };
    expect($this->postJson($quote->url.$suffix, $body)->status())->toBeLessThan(300);

    expect((int) verNext($this, $studio, $boq)->edition)->toBe($edition);
})->with([
    'approved only' => ['approved only', 1],
    'sent back' => ['sent back', 1],
    'marked as sent' => ['marked as sent', 2],
    'web link' => ['web link', 2],
    'WhatsApp with link' => ['WhatsApp with link', 2],
    'WhatsApp with PDF' => ['WhatsApp with PDF', 2],
]);

it('follows the same rule whoever prepares the next quotation', function (string $who, ?string $state, int $edition): void {
    [$studio, , $boq] = Desk::quoted($this, $state);

    expect((int) verNext($this, $studio, $boq, $who)->edition)->toBe($edition);
})->with([
    'BOQ Maker after an unsent draft' => ['esha', 'returned', 1],
    'BOQ Maker after a sent quotation' => ['esha', 'sent', 2],
    'BOQ Lead after an unsent draft' => ['bela', 'pending', 1],
    'BOQ Lead after a sent quotation' => ['bela', 'sent', 2],
    'Manager after an unsent draft' => ['mona', null, 1],
    'Manager after a refused quotation' => ['mona', 'rejected', 2],
    'Owner after an unsent draft' => ['owner', 'approved', 1],
    'Owner after the final quotation' => ['owner', 'accepted', 2],
]);

// ---------------------------------------------------------------- 2. the client never sees a gap

it('numbers the quotations of a BOQ by what the client was sent', function (array $steps, array $editions): void {
    [$studio, , $boq, $quote] = Desk::quoted($this);
    foreach ($steps as $step) {
        verStep($studio, $quote, $step);
        $quote = verNext($this, $studio, $boq);
    }

    expect(verEditions($boq))->toBe($editions);
    // Whatever went on inside the studio, the client holds V1, V2, V3 … with no number missing or used twice.
    $sent = verEditions($boq, sentOnly: true);
    expect($sent)->toBe($sent === [] ? [] : range(1, count($sent)));
})->with([
    'three drafts, none sent' => [[null, null, null], [1, 1, 1, 1]],
    'sent back twice, then approved but not sent' => [['returned', 'returned', 'approved'], [1, 1, 1, 1]],
    'sent, then two drafts' => [['sent', null, null], [1, 2, 2, 2]],
    'sent back, sent, sent back, sent' => [['returned', 'sent', 'returned', 'sent'], [1, 1, 2, 2, 3]],
    'every one sent' => [['sent', 'sent', 'sent'], [1, 2, 3, 4]],
    'sent, refused, then a draft' => [['sent', 'rejected', null], [1, 2, 3, 3]],
    'waiting for review, sent, refused' => [['pending', 'sent', 'rejected'], [1, 1, 2, 3]],
    'sent back three times before the first one goes out' => [['returned', 'returned', 'returned', 'sent'], [1, 1, 1, 1, 2]],
]);

it('shows the client V1 on the first quotation they receive, however often it was sent back first', function (int $sentBack): void {
    [$studio, , $boq, $quote] = Desk::quoted($this);
    for ($round = 0; $round < $sentBack; $round++) {
        Desk::setQuote($studio, $quote, 'returned');
        $quote = verNext($this, $studio, $boq);
    }
    $quote = Desk::setQuote($studio, $quote, 'approved');
    $url = Desk::inStudio($studio, fn () => app(QuotationDelivery::class)->request($studio['bela']->user, $quote->public_id, 'link',
        ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision])['url']);
    $this->flushSession();
    auth()->forgetGuards();

    $document = $this->post('http://forms.atelier.test/quotation/'.basename(parse_url($url, PHP_URL_PATH)).'/document', [],
        ['Authorization' => 'Bearer '.parse_url($url, PHP_URL_FRAGMENT)]);

    $document->assertOk()->assertSee($quote->number);
    // The version stands alone in its own tag on the document.
    expect($document->getContent())->toMatch('/>\s*V1\s*</')->not->toMatch('/>\s*V[2-9]\s*</')
        ->and((int) Desk::quoteRow($quote->public_id)->edition)->toBe(1);
})->with(['never sent back' => [0], 'sent back once' => [1], 'sent back twice' => [2], 'sent back four times' => [4]]);

it('walks the whole road with the real buttons: sent back, fixed, sent, revised', function (): void {
    [$studio, , $boq, $first] = Desk::quoted($this);
    $body = fn (object $quote, array $more = []): array => ['request_key' => (string) Str::uuid(), 'revision' => (int) Desk::quoteRow($quote->public_id)->revision] + $more;

    // The Maker asks, the BOQ Lead sends it back: that draft never reached the client.
    Desk::as($this, $studio, 'esha');
    $this->postJson($first->url.'/review/request', $body($first))->assertOk();
    Desk::as($this, $studio, 'bela');
    $this->postJson($first->url.'/review/return', $body($first, ['remark' => 'Wardrobe rate is too low']))->assertOk();

    $fixed = verNext($this, $studio, $boq);
    expect((int) $fixed->edition)->toBe(1);
    Desk::as($this, $studio, 'esha');
    $this->postJson($fixed->url.'/review/request', $body($fixed))->assertOk();
    Desk::as($this, $studio, 'bela');
    $this->postJson($fixed->url.'/review/approve', $body($fixed))->assertOk();
    // Approved is still inside the studio: a change now keeps V1.
    $again = verNext($this, $studio, $boq);
    expect((int) $again->edition)->toBe(1);

    Desk::as($this, $studio, 'bela');
    $this->postJson($again->url.'/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual'])->assertOk();
    $revised = verNext($this, $studio, $boq);
    expect((int) $revised->edition)->toBe(2)
        // V1 stays with the client until V2 goes out.
        ->and(Desk::quoteRow($again->public_id)->status)->toBe('sent');
    Desk::as($this, $studio, 'bela');
    $this->postJson($revised->url.'/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual'])->assertOk();

    expect(Desk::quoteRow($again->public_id)->status)->toBe('superseded')
        ->and(verEditions($boq))->toBe([1, 1, 1, 2])
        ->and(verEditions($boq, sentOnly: true))->toBe([1, 2]);
});

it('keeps the numbers of one BOQ apart from those of another', function (): void {
    [$studio, , $boq, $quote] = Desk::quoted($this, 'sent');
    $beta = Desk::lead($studio, 'Beta Client');
    Desk::give($studio, $beta, 'esha');
    $betaBoq = Desk::boq($studio, $beta, 'esha');

    $betaFirst = Desk::quote($studio, $betaBoq, 'esha');
    $alphaSecond = verNext($this, $studio, $boq);
    $betaSecond = verNext($this, $studio, $betaBoq);

    expect((int) $betaFirst->edition)->toBe(1)
        ->and((int) $alphaSecond->edition)->toBe(2)
        ->and((int) $betaSecond->edition)->toBe(1)
        ->and((int) Desk::quoteRow($quote->public_id)->edition)->toBe(1);
});

it('works the number out from the quotation before it', function (?array $previous, int $edition): void {
    expect(BoqQuotations::nextEdition($previous === null ? null : (object) $previous))->toBe($edition);
})->with([
    'the first quotation of a BOQ' => [null, 1],
    'after an unsent V1' => [['edition' => 1, 'sent_at' => null], 1],
    'after a sent V1' => [['edition' => 1, 'sent_at' => '2026-12-27 10:00:00'], 2],
    'after an unsent V4' => [['edition' => 4, 'sent_at' => null], 4],
    'after a sent V4' => [['edition' => 4, 'sent_at' => '2026-12-27 10:00:00'], 5],
    'the number comes as text from the database' => [['edition' => '7', 'sent_at' => '2026-12-27 10:00:00'], 8],
]);

// ---------------------------------------------------------------- 3. what the BOQ Builder says

it('names on the builder button the version it will make, and says what the client holds', function (?string $state, string $button, string $note): void {
    [$studio, , $boq, $quote] = Desk::quoted($this, $state);
    Desk::editBoq($studio, $boq);
    Desk::as($this, $studio, 'esha');

    $page = $this->get(Desk::APP.'/boqs/'.$boq['scope'])->assertOk();

    $page->assertSee($button)->assertSee(str_replace('{number}', $quote->number, $note))
        // Nothing is sent by this button: the old wording that said so is gone.
        ->assertDontSee('Publish &amp; Send', false)->assertDontSee('until you publish');
})->with([
    'draft nobody reviewed' => [null, 'Convert to Quotation V1', 'Quotation V1 ({number}) has not gone to the client; the new draft takes its place.'],
    'draft waiting for review' => ['pending', 'Convert to Quotation V1', 'Quotation V1 ({number}) has not gone to the client; the new draft takes its place.'],
    'draft sent back' => ['returned', 'Convert to Quotation V1', 'Quotation V1 ({number}) has not gone to the client; the new draft takes its place.'],
    'approved, not sent' => ['approved', 'Convert to Quotation V1', 'Quotation V1 ({number}) has not gone to the client; the new draft takes its place.'],
    'with the client' => ['sent', 'Prepare Quotation V2', 'Quotation V1 ({number}) stays with the client until V2 is approved and sent.'],
    'final' => ['accepted', 'Prepare Quotation V2', 'Quotation V1 ({number}) stays with the client until V2 is approved and sent.'],
]);

it('offers the next number on the builder once the client has refused', function (): void {
    [$studio, , $boq] = Desk::quoted($this, 'rejected');
    Desk::editBoq($studio, $boq);
    Desk::as($this, $studio, 'esha');

    $this->get(Desk::APP.'/boqs/'.$boq['scope'])->assertOk()->assertSee('Prepare Quotation V2')->assertDontSee('Convert to Quotation V1');
});

it('tells on a sent quotation that it stays with the client until the next one is approved and sent', function (string $state): void {
    [$studio, , $boq, $quote] = Desk::quoted($this, $state);
    Desk::editBoq($studio, $boq);
    Desk::as($this, $studio, 'esha');

    $this->get($quote->url)->assertOk()
        ->assertSee('stay active until the next version is approved and sent to the client')
        ->assertSee('Continue BOQ &amp; prepare next version', false)
        ->assertDontSee('publish the next quotation version')->assertDontSee('publish next version');
})->with(['with the client' => ['sent'], 'final' => ['accepted']]);

// ---------------------------------------------------------------- 4. the message after preparing

it('says what comes next after a draft is prepared from the builder', function (string $who, string $message): void {
    [$studio, , $boq] = Desk::quoted($this, 'sent');
    Desk::editBoq($studio, $boq);
    Desk::as($this, $studio, $who);

    // The member lands on the quotation page, with the message shown there.
    $page = $this->followingRedirects()->post(Desk::APP.'/boqs/'.$boq['scope'].'/prepare-quotation', ['request_key' => (string) Str::uuid(), 'revision' => verRevision($boq)]);

    $made = DB::table('boq_quotations')->where('tenant_id', $studio['tenant'])->orderByDesc('id')->first();
    $page->assertOk()->assertSee('Quotation V2 ('.$made->number.') '.$message)->assertDontSee('published and ready to share');
    expect($made->status)->toBe('draft')->and($made->sent_at)->toBeNull();
})->with([
    'BOQ Maker' => ['esha', 'is ready as a draft. Send it for review; it goes to the client after approval.'],
    'BOQ Lead' => ['bela', 'is ready as a draft. Approve it or send it to the client.'],
    'Manager' => ['mona', 'is ready as a draft. Approve it or send it to the client.'],
    'Owner' => ['owner', 'is ready as a draft. Approve it or send it to the client.'],
]);

it('opens the quotation the BOQ version already has instead of promising a new draft', function (string $state, string $status): void {
    [$studio, , $boq, $quote] = Desk::quoted($this, $state);
    Desk::as($this, $studio, 'bela');

    $page = $this->followingRedirects()->post(Desk::APP.'/boqs/'.$boq['scope'].'/prepare-quotation', ['request_key' => (string) Str::uuid(), 'revision' => verRevision($boq)]);

    $page->assertOk()->assertSee('Quotation V1 ('.$quote->number.') '.($status === 'draft'
        ? 'is ready as a draft. Approve it or send it to the client.' : 'is the quotation of this BOQ version.'));
    expect(DB::table('boq_quotations')->where('tenant_id', $studio['tenant'])->count())->toBe(1)
        ->and(Desk::quoteRow($quote->public_id)->status)->toBe($status);
})->with([
    'approved draft' => ['approved', 'draft'],
    'with the client' => ['sent', 'sent'],
    'final' => ['accepted', 'accepted'],
]);
