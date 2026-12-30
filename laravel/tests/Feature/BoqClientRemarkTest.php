<?php

// Phase 5 · the client's remark.
//  1. At the bottom of the quotation's web link the client writes the change they want.
//  2. The remark stays with that version of the quotation, and shows to the BOQ team and to whoever handles the lead.
//  3. A quotation sent as a PDF only carries a signed link to a small page for the same note.
//  4. Only a live link of a quotation that is with the client takes a remark; five a day per quotation.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\Jobs\SendDirectQuotationEmail;
use App\Domain\Boq\QuotationDelivery;
use App\Domain\Boq\QuotationRemarks;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Tenancy\Actions\ManageCompanies;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/**
 * A quotation with the client and its private web link.
 *
 * @return array{0: array<string, mixed>, 1: object, 2: object, 3: string, 4: array<string, string>} studio, lead, quotation, public address, key header
 */
function remarkLink(TestCase $test, string $state = 'sent'): array
{
    [$studio, $lead, , $quote] = Desk::quoted($test, $state);
    $url = Desk::inStudio($studio, fn () => app(QuotationDelivery::class)->request($studio['owner']->user, $quote->public_id, 'link',
        ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision])['url']);
    $test->flushSession();
    auth()->forgetGuards();

    return [$studio, $lead, Desk::quoteRow($quote->public_id), 'http://forms.atelier.test/quotation/'.basename(parse_url($url, PHP_URL_PATH)),
        ['Authorization' => 'Bearer '.parse_url($url, PHP_URL_FRAGMENT)]];
}

/** The signed note address of a quotation, as the PDF-only message carries it. */
function remarkNoteUrl(array $studio, object $quote): string
{
    return Desk::inStudio($studio, fn () => app(QuotationDelivery::class)->noteUrl($quote, json_decode($quote->snapshot, true)));
}

function remarkRows(object $quote): Collection
{
    return DB::table('boq_quotation_remarks')->where('quotation_id', $quote->id)->orderBy('id')->get();
}

// ---------------------------------------------------------------- 1. writing on the web link

it('saves the client\'s remark with the quotation it was written on', function (): void {
    [$studio, $lead, $quote, $public, $key] = remarkLink($this);

    $this->postJson($public.'/remark', ['remark' => 'Please change the wardrobe finish to laminate', 'name' => 'Asha'], $key)
        ->assertCreated()->assertJsonCount(1, 'remarks')->assertJsonPath('remarks.0.body', 'Please change the wardrobe finish to laminate')
        ->assertJsonPath('remarks.0.name', 'Asha');

    $row = remarkRows($quote)->sole();
    expect((int) $row->tenant_id)->toBe($studio['tenant'])->and($row->body)->toBe('Please change the wardrobe finish to laminate')->and($row->author_name)->toBe('Asha')
        ->and(Desk::events($quote))->toContain('client_remark');
    $activity = DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'quotation.client_remark')->sole();
    expect($activity->body)->toBe('Client asked for a change on quotation '.$quote->number.': Please change the wardrobe finish to laminate')
        ->and($activity->user_id)->toBeNull();
    // The quotation itself is untouched: a remark is a note, not a decision.
    expect(Desk::quoteRow($quote->public_id)->status)->toBe('sent')->and(Desk::quoteRow($quote->public_id)->snapshot_hash)->toBe($quote->snapshot_hash);
});

it('checks what the client wrote', function (mixed $remark, mixed $name, int $status, ?string $saved): void {
    [, , $quote, $public, $key] = remarkLink($this);
    $body = array_filter(['remark' => $remark, 'name' => $name], fn ($value) => $value !== 'missing');

    $response = $this->postJson($public.'/remark', $body, $key)->assertStatus($status);
    if ($status === 422) {
        $response->assertJsonStructure(['errors']);
    }
    expect(remarkRows($quote)->pluck('body')->all())->toBe($saved === null ? [] : [$saved]);
})->with([
    'a plain note' => ['Remove the TV unit', 'missing', 201, 'Remove the TV unit'],
    'spaces around it are trimmed' => ["  Remove the TV unit \n", null, 201, 'Remove the TV unit'],
    'several lines are kept' => ["Line one\nLine two", 'Asha', 201, "Line one\nLine two"],
    'a wall of blank lines is folded' => ["One\n\n\n\n\nTwo", null, 201, "One\n\nTwo"],
    'Hindi text' => ['अलमारी का रंग बदल दीजिए', 'आशा', 201, 'अलमारी का रंग बदल दीजिए'],
    '1000 letters' => [str_repeat('a', 1000), null, 201, str_repeat('a', 1000)],
    'no note' => ['missing', 'Asha', 422, null],
    'an empty note' => ['', null, 422, null],
    'only spaces' => ['     ', null, 422, null],
    '1001 letters' => [str_repeat('a', 1001), null, 422, null],
    'a note that is not text' => [['x'], null, 422, null],
    'a name longer than 80 letters' => ['Fine', str_repeat('n', 81), 422, null],
    'a name that is not text' => ['Fine', ['x'], 422, null],
]);

it('keeps what the client typed as plain text', function (): void {
    [$studio, $lead, $quote, $public, $key] = remarkLink($this);
    $typed = '<script>alert(1)</script> <b>bold</b> & "quotes"';

    $this->postJson($public.'/remark', ['remark' => $typed, 'name' => '<i>Asha</i>'], $key)->assertCreated();

    expect(remarkRows($quote)->sole()->body)->toBe($typed);
    // Wherever it is shown, it is shown as text.
    $this->post($public.'/document', [], $key)->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
    Desk::as($this, $studio, 'owner');
    $this->get($quote->url)->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
    $this->get(Desk::leadQuoteUrl($lead, $quote))->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<i>Asha</i>', false);
});

it('takes a remark only through a live link with its key', function (string $case, int $status): void {
    [, , $quote, $public, $key] = remarkLink($this);
    match ($case) {
        'no key' => $key = [],
        'a wrong key' => $key = ['Authorization' => 'Bearer '.str_repeat('a', 64)],
        'a key of the wrong shape' => $key = ['Authorization' => 'Bearer abc'],
        'the link was revoked' => DB::table('boq_quotation_deliveries')->where('quotation_id', $quote->id)->update(['revoked_at' => now()]),
        'the link expired' => DB::table('boq_quotation_deliveries')->where('quotation_id', $quote->id)->update(['expires_at' => now()->subMinute()]),
        'another address' => $public = 'http://forms.atelier.test/quotation/'.Str::ulid(),
        default => null,
    };

    $this->postJson($public.'/remark', ['remark' => 'Change the colour'], $key)->assertStatus($status);
    expect(remarkRows($quote))->toHaveCount($status === 201 ? 1 : 0);
})->with([
    'the right link' => ['the right link', 201],
    'no key' => ['no key', 404],
    'a wrong key' => ['a wrong key', 404],
    'a key of the wrong shape' => ['a key of the wrong shape', 404],
    'the link was revoked' => ['the link was revoked', 404],
    'the link expired' => ['the link expired', 404],
    'another address' => ['another address', 404],
]);

it('takes a remark only while the quotation is with the client or final', function (string $status, int $expected): void {
    [, , $quote, $public, $key] = remarkLink($this);
    DB::table('boq_quotations')->where('id', $quote->id)->update(['status' => $status, 'is_final' => $status === 'accepted']);

    $this->postJson($public.'/remark', ['remark' => 'Change the colour'], $key)->assertStatus($expected);
    expect(remarkRows($quote))->toHaveCount($expected === 201 ? 1 : 0);
})->with([
    'with the client' => ['sent', 201],
    'final' => ['accepted', 201],
    'rejected' => ['rejected', 404],
    'replaced by a newer version' => ['superseded', 404],
    'pulled back to a draft' => ['draft', 404],
]);

it('takes remarks after the plan of the studio ended, but not while the studio is suspended', function (string $case, int $status): void {
    [$studio, , $quote, $public, $key] = remarkLink($this);
    match ($case) {
        'studio suspended' => DB::table('tenants')->where('id', $studio['tenant'])->update(['status' => 'suspended']),
        'subscription ended' => DB::table('tenant_subscriptions')->where('tenant_id', $studio['tenant'])
            ->update(['status' => 'expired', 'starts_at' => '2026-01-01 00:00:00', 'ends_at' => '2026-02-01 00:00:00', 'grace_ends_at' => '2026-02-05 00:00:00']),
    };

    $this->postJson($public.'/remark', ['remark' => 'Change the colour'], $key)->assertStatus($status);
    expect(remarkRows($quote))->toHaveCount($status === 201 ? 1 : 0);
})->with([['studio suspended', 404], ['subscription ended', 201]]);

it('takes five remarks a day on one quotation', function (int $already, int $hoursAgo, int $status): void {
    [$studio, , $quote, $public, $key] = remarkLink($this);
    for ($i = 1; $i <= $already; $i++) {
        DB::table('boq_quotation_remarks')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'quotation_id' => $quote->id,
            'author_name' => null, 'body' => 'Earlier note '.$i, 'created_at' => now()->subHours($hoursAgo)]);
    }

    $response = $this->postJson($public.'/remark', ['remark' => 'One more'], $key)->assertStatus($status);
    if ($status === 422) {
        $response->assertJsonPath('errors.remark.0', 'You have already sent 5 notes today. Please call the studio for anything more.');
    }
    expect(remarkRows($quote))->toHaveCount($already + ($status === 201 ? 1 : 0));
})->with([
    'the first of the day' => [0, 1, 201],
    'the fifth of the day' => [4, 1, 201],
    'the sixth of the day' => [5, 1, 422],
    'well past the limit' => [9, 2, 422],
    'five written yesterday do not count' => [5, 25, 201],
    'five written 23 hours ago still count' => [5, 23, 422],
]);

it('counts the daily limit per quotation', function (): void {
    [$studio, , $quote, $public, $key] = remarkLink($this);
    foreach (range(1, 5) as $i) {
        $this->postJson($public.'/remark', ['remark' => 'Note '.$i], $key)->assertCreated();
    }
    $this->postJson($public.'/remark', ['remark' => 'Note 6'], $key)->assertStatus(422);

    // Another client's quotation in the same studio is not held back by it.
    $otherLead = Desk::lead($studio, 'Beta Client');
    Desk::give($studio, $otherLead, 'ekta');
    $other = Desk::setQuote($studio, Desk::quote($studio, Desk::boq($studio, $otherLead, 'ekta'), 'ekta'), 'sent');
    $url = Desk::inStudio($studio, fn () => app(QuotationDelivery::class)->request($studio['owner']->user, $other->public_id, 'link',
        ['request_key' => (string) Str::uuid(), 'revision' => (int) $other->revision])['url']);
    $this->postJson('http://forms.atelier.test/quotation/'.basename(parse_url($url, PHP_URL_PATH)).'/remark', ['remark' => 'Beta note'],
        ['Authorization' => 'Bearer '.parse_url($url, PHP_URL_FRAGMENT)])->assertCreated()->assertJsonCount(1, 'remarks');
    expect(remarkRows($quote))->toHaveCount(5)->and(remarkRows($other))->toHaveCount(1);
});

it('does not take a remark from the studio\'s own preview of the link', function (): void {
    [, , $quote, $public, $key] = remarkLink($this);

    $this->postJson($public.'/remark', ['remark' => 'Typed by staff'], $key + ['X-Quotation-Preview' => '1'])->assertStatus(403);
    expect(remarkRows($quote))->toHaveCount(0);
});

it('does not let one studio\'s link reach another studio\'s quotation', function (): void {
    [, , $quote, $public, $key] = remarkLink($this);
    [, , $otherQuote, $otherPublic, $otherKey] = remarkLink($this, 'sent');

    // The address of one with the key of the other opens nothing.
    $this->postJson($public.'/remark', ['remark' => 'Crossed'], $otherKey)->assertStatus(404);
    $this->postJson($otherPublic.'/remark', ['remark' => 'Crossed'], $key)->assertStatus(404);
    expect(remarkRows($quote))->toHaveCount(0)->and(remarkRows($otherQuote))->toHaveCount(0);

    $this->postJson($otherPublic.'/remark', ['remark' => 'Mine'], $otherKey)->assertCreated();
    expect(remarkRows($quote))->toHaveCount(0)->and((int) remarkRows($otherQuote)->sole()->tenant_id)->toBe((int) $otherQuote->tenant_id);
});

it('shows the client their earlier remarks when the link opens again', function (): void {
    [, , , $public, $key] = remarkLink($this);
    $this->post($public.'/document', [], $key)->assertOk()->assertSee('data-quotation-remark-source', false)->assertDontSee('data-remark-at', false);

    $this->postJson($public.'/remark', ['remark' => 'First note', 'name' => 'Asha'], $key)->assertCreated();
    $this->postJson($public.'/remark', ['remark' => 'Second note'], $key)->assertCreated()->assertJsonPath('remarks.0.body', 'Second note')->assertJsonPath('remarks.1.body', 'First note');

    $this->post($public.'/document', [], $key)->assertOk()->assertSeeInOrder(['Second note', 'First note'])->assertSee('data-remark-name="Asha"', false);
});

it('puts the remark box on the web link page', function (): void {
    [, , , $public] = remarkLink($this);

    $this->get($public)->assertOk()->assertSee('data-quotation-remark-form', false)->assertSee('Want a change in this quotation?')
        ->assertSee('data-remark-url="'.$public.'/remark"', false)->assertSee('maxlength="1000"', false);
});

// ---------------------------------------------------------------- 2. where the studio reads it

it('shows the remark to the members who work on the quotation', function (string $who, string $page, bool $shown): void {
    [$studio, $lead, $quote, $public, $key] = remarkLink($this);
    $this->postJson($public.'/remark', ['remark' => 'Please add a study table', 'name' => 'Asha'], $key)->assertCreated();
    Desk::as($this, $studio, $who);
    $url = ['quotation' => $quote->url, 'lead quotation' => Desk::leadQuoteUrl($lead, $quote), 'BOQ of the lead' => $lead->boqUrl][$page];

    $response = $this->get($url);
    $shown ? $response->assertOk()->assertSee('Please add a study table')->assertSee('Asha') : expect($response->status())->toBeIn([403, 404]);
})->with([
    'BOQ Maker on the quotation' => ['esha', 'quotation', true],
    'BOQ Maker on the BOQ page of the lead' => ['esha', 'BOQ of the lead', true],
    'BOQ Lead on the quotation' => ['bela', 'quotation', true],
    'BOQ Lead on the BOQ page of the lead' => ['bela', 'BOQ of the lead', true],
    'Owner on the quotation' => ['owner', 'quotation', true],
    'Sales on the lead\'s quotation page' => ['sara', 'lead quotation', true],
    'Manager on the lead\'s quotation page' => ['mona', 'lead quotation', true],
    'another BOQ Maker cannot open it' => ['ekta', 'quotation', false],
    'another Sales member cannot open it' => ['sohan', 'lead quotation', false],
]);

it('keeps each remark with its own version', function (): void {
    [$studio, $lead, $v1, $public, $key] = remarkLink($this);
    $this->postJson($public.'/remark', ['remark' => 'Remark on the first version'], $key)->assertCreated();

    // The BOQ team answers with a second version.
    $boq = ['scope' => DB::table('boq_templates')->where('id', $v1->template_id)->value('public_id')];
    Desk::editBoq($studio, $boq);
    $v2 = Desk::send($studio, Desk::quote($studio, $boq, 'esha'));

    expect(remarkRows($v1))->toHaveCount(1)->and(remarkRows($v2))->toHaveCount(0);
    Desk::as($this, $studio, 'esha');
    $this->get($v2->url)->assertOk()->assertDontSee('Remark on the first version');
    $this->get($v1->url)->assertOk()->assertSee('Remark on the first version');
    // The BOQ page of the lead lists the remarks of every version, each with its quotation number.
    $this->get($lead->boqUrl)->assertOk()->assertSee('Changes the client asked for')->assertSee('Remark on the first version')->assertSee($v1->number);
    // The old link stopped working once the new version went out.
    $this->postJson($public.'/remark', ['remark' => 'Too late'], $key)->assertStatus(404);
});

it('shows no remark card when the client wrote nothing', function (): void {
    [$studio, $lead, $quote] = remarkLink($this);
    Desk::as($this, $studio, 'owner');

    $this->get($quote->url)->assertOk()->assertDontSee('data-quotation-remarks-card', false);
    $this->get($lead->boqUrl)->assertOk()->assertDontSee('Changes the client asked for');
    $this->get(Desk::leadQuoteUrl($lead, $quote))->assertOk()->assertDontSee('data-quotation-remarks-card', false);
});

// ---------------------------------------------------------------- 3. quotations sent as a PDF only

it('opens the note page of a PDF-only quotation from its signed link', function (string $case, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, 'sent');
    Desk::plan($studio, ['boq_pdf_only' => true]);
    $url = remarkNoteUrl($studio, $quote);
    $url = match ($case) {
        'signature changed' => preg_replace('/signature=[a-f0-9]{6}/', 'signature=000000', $url),
        'no signature' => strtok($url, '?'),
        'address of another quotation' => str_replace($quote->public_id, (string) Str::ulid(), $url),
        'expiry pushed forward by hand' => preg_replace('/expires=\d+/', 'expires='.now()->addYears(5)->getTimestamp(), $url),
        default => $url,
    };

    $page = $this->get($url)->assertStatus($status);
    if ($status === 200) {
        $page->assertSee('Quotation '.$quote->number)->assertSee('Want a change in this quotation?')->assertSee('Prepared for Alpha Client')
            // The page is for the note only: the items and rates stay in the PDF.
            ->assertDontSee('Living room')->assertDontSee('Wardrobe');
    }
})->with([
    'the signed link' => ['the signed link', 200],
    'signature changed' => ['signature changed', 403],
    'no signature' => ['no signature', 403],
    'address of another quotation' => ['address of another quotation', 403],
    'expiry pushed forward by hand' => ['expiry pushed forward by hand', 403],
]);

it('saves a note from the signed page and comes back to it', function (): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    Desk::plan($studio, ['boq_pdf_only' => true]);
    $page = $this->get(remarkNoteUrl($studio, $quote))->assertOk();
    preg_match('/<form[^>]+action="([^"]+)"/', $page->getContent(), $form);
    $action = html_entity_decode($form[1]);

    $back = $this->post($action, ['remark' => 'Please use a matte finish', 'name' => 'Asha'])->assertStatus(303)->headers->get('Location');
    $this->get($back)->assertOk()->assertSee('data-quotation-note-sent', false)->assertSee('Please use a matte finish');

    expect(remarkRows($quote)->sole()->body)->toBe('Please use a matte finish')
        ->and(DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'quotation.client_remark')->count())->toBe(1);
    // A refresh of the page shows the note once; it is not sent again.
    $this->get($back)->assertOk();
    expect(remarkRows($quote))->toHaveCount(1);
});

it('checks a note written on the signed page', function (mixed $remark, int $status, ?string $message): void {
    [$studio, , , $quote] = Desk::quoted($this, 'sent');
    $page = $this->get(remarkNoteUrl($studio, $quote))->assertOk();
    preg_match('/<form[^>]+action="([^"]+)"/', $page->getContent(), $form);

    $response = $this->post(html_entity_decode($form[1]), ['remark' => $remark, 'name' => 'Asha'])->assertStatus($status);
    if ($message !== null) {
        // The page comes back with the reason and with what was typed.
        $response->assertSee($message)->assertSee('value="Asha"', false);
    }
    expect(remarkRows($quote))->toHaveCount($status === 303 ? 1 : 0);
})->with([
    'a note' => ['Change the handles', 303, null],
    'an empty note' => ['', 422, 'Write the change you want before sending.'],
    'only spaces' => ['   ', 422, 'Write the change you want before sending.'],
    'too long' => [str_repeat('a', 1001), 422, 'Keep the note under 1000 characters.'],
]);

it('takes a note on the signed page only with a valid signature', function (string $case, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, 'sent');
    $signed = Desk::inStudio($studio, fn () => URL::temporarySignedRoute('public.quotation.note.store', now()->addDay(), ['quote' => $quote->public_id]));
    $url = match ($case) {
        'no signature' => strtok($signed, '?'),
        // The page and its form share one address, so the link the client holds is the key for both.
        'the signed link of the page itself' => remarkNoteUrl($studio, $quote),
        'the signed address of the form' => $signed,
        'signature changed' => preg_replace('/signature=[a-f0-9]{6}/', 'signature=ffffff', $signed),
        'expired' => Desk::inStudio($studio, fn () => URL::temporarySignedRoute('public.quotation.note.store', now()->subMinute(), ['quote' => $quote->public_id])),
    };

    $this->post($url, ['remark' => 'Change the handles'])->assertStatus($status);
    expect(remarkRows($quote))->toHaveCount($status === 303 ? 1 : 0);
})->with([
    'the signed address of the form' => ['the signed address of the form', 303],
    'the signed link of the page itself' => ['the signed link of the page itself', 303],
    'no signature' => ['no signature', 403],
    'signature changed' => ['signature changed', 403],
    'expired' => ['expired', 403],
]);

it('opens the signed note page only while the quotation is with the client or final', function (?string $state, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, $state);

    $this->get(remarkNoteUrl($studio, $quote))->assertStatus($status);
})->with([
    'sent' => ['sent', 200],
    'final' => ['accepted', 200],
    'rejected' => ['rejected', 404],
    'replaced' => ['superseded', 404],
    'a draft' => [null, 404],
    'an approved draft that was not sent' => ['approved', 404],
]);

it('applies the daily limit on the signed page too', function (): void {
    [$studio, , , $quote] = Desk::quoted($this, 'sent');
    foreach (range(1, 5) as $i) {
        DB::table('boq_quotation_remarks')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'quotation_id' => $quote->id,
            'author_name' => null, 'body' => 'Earlier note '.$i, 'created_at' => now()->subHour()]);
    }
    $page = $this->get(remarkNoteUrl($studio, $quote))->assertOk()->assertSee('Earlier note 5');
    preg_match('/<form[^>]+action="([^"]+)"/', $page->getContent(), $form);

    $this->post(html_entity_decode($form[1]), ['remark' => 'A sixth'])->assertStatus(422)->assertSee('You have already sent 5 notes today.');
    expect(remarkRows($quote))->toHaveCount(5);
});

it('puts the note link in a message that carries only the PDF', function (string $channel, string $include, bool $pdfOnlyPlan, bool $noteLink): void {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    Desk::plan($studio, ['boq_pdf_only' => $pdfOnlyPlan, 'personal_whatsapp' => true]);
    Desk::fakeSending();
    Desk::as($this, $studio, 'bela');

    $result = $this->postJson($quote->url.'/share', ['channel' => $channel, 'include' => $include, 'phone' => '9876543210', 'recipient_email' => 'client@example.test'])->assertOk()->json();

    $text = $channel === 'whatsapp' ? rawurldecode((string) parse_url($result['whatsapp_url'], PHP_URL_QUERY))
        : (string) Bus::dispatched(SendDirectQuotationEmail::class)->first()->bodyText;
    $note = 'forms.atelier.test/quotation-note/'.$quote->public_id;
    $noteLink ? expect($text)->toContain('Want a change? Write it here: ')->toContain($note)
        : expect($text)->not->toContain($note)->toContain('Want a change? Write it at the bottom of that page.');
})->with([
    'WhatsApp, PDF only, PDF-only plan' => ['whatsapp', 'pdf', true, true],
    'email, PDF only, PDF-only plan' => ['email', 'pdf', true, true],
    'WhatsApp, PDF only, full plan' => ['whatsapp', 'pdf', false, true],
    'email, PDF only, full plan' => ['email', 'pdf', false, true],
    'WhatsApp, web link' => ['whatsapp', 'weblink', false, false],
    'email, web link' => ['email', 'weblink', false, false],
    'WhatsApp, link and PDF' => ['whatsapp', 'both', false, false],
]);

it('gives a note link that opens', function (): void {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    Desk::plan($studio, ['boq_pdf_only' => true, 'personal_whatsapp' => true]);
    Desk::fakeSending();
    Desk::as($this, $studio, 'bela');
    $result = $this->postJson($quote->url.'/share', ['channel' => 'whatsapp', 'include' => 'pdf', 'phone' => '9876543210'])->assertOk()->json();

    preg_match('~https?://\S+/quotation-note/\S+~', rawurldecode((string) parse_url($result['whatsapp_url'], PHP_URL_QUERY)), $found);
    $this->flushSession();
    auth()->forgetGuards();
    $this->get($found[0])->assertOk()->assertSee('Quotation '.$quote->number);
    // A PDF-only plan still has no web page of the whole quotation.
    expect(DB::table('boq_quotation_deliveries')->where('quotation_id', $quote->id)->where('mode', 'link')->count())->toBe(0);
});

// ---------------------------------------------------------------- 4. housekeeping

it('reads the remarks of a lead newest first with their quotation', function (): void {
    [$studio, $lead, $quote, $public, $key] = remarkLink($this);
    $this->postJson($public.'/remark', ['remark' => 'First'], $key)->assertCreated();
    $this->postJson($public.'/remark', ['remark' => 'Second'], $key)->assertCreated();

    $list = Desk::inStudio($studio, fn () => app(QuotationRemarks::class)->ofLead((int) $lead->id));
    expect($list->pluck('body')->all())->toBe(['Second', 'First'])->and($list[0]->number)->toBe($quote->number)
        ->and(Desk::inStudio($studio, fn () => app(QuotationRemarks::class)->of((int) $quote->id))->pluck('body')->all())->toBe(['Second', 'First']);
    // Another studio reading the same ids gets nothing.
    $other = Desk::studio($this);
    expect(Desk::inStudio($other, fn () => app(QuotationRemarks::class)->ofLead((int) $lead->id)))->toHaveCount(0)
        ->and(Desk::inStudio($other, fn () => app(QuotationRemarks::class)->of((int) $quote->id)))->toHaveCount(0);
});

it('removes the remarks with their quotation, lead or company', function (string $what): void {
    [$studio, $lead, $quote, $public, $key] = remarkLink($this);
    $this->postJson($public.'/remark', ['remark' => 'To be removed'], $key)->assertCreated();
    expect(remarkRows($quote))->toHaveCount(1);

    if ($what === 'company') {
        $tenant = DB::table('tenants')->where('id', $studio['tenant'])->first();
        app(ManageCompanies::class)->delete(PlatformUser::factory()->create(['role' => 'owner']), $tenant->public_id,
            ['request_key' => (string) Str::uuid(), 'revision' => (int) $tenant->revision]);
        expect(DB::table('tenants')->where('id', $studio['tenant'])->exists())->toBeFalse();
        foreach (['boq_quotation_remarks', 'lead_boq_assignments', 'lead_boq_requests', 'boq_quotations', 'leads'] as $table) {
            expect(DB::table($table)->where('tenant_id', $studio['tenant'])->count())->toBe(0, $table);
        }

        return;
    }
    DB::table('boq_quotation_deliveries')->where('quotation_id', $quote->id)->delete();
    DB::table('boq_quotation_events')->where('quotation_id', $quote->id)->delete();
    DB::table('boq_quotations')->where('id', $quote->id)->delete();
    expect(remarkRows($quote))->toHaveCount(0);
})->with(['quotation', 'company']);

it('does not expose a remark of another studio through the reviewed quotation page', function (): void {
    [, , $quote, $public, $key] = remarkLink($this);
    $this->postJson($public.'/remark', ['remark' => 'Private to studio one'], $key)->assertCreated();
    $other = Desk::studio($this);
    Desk::as($this, $other, 'owner');

    $this->get($quote->url)->assertStatus(404);
    $this->get(Desk::APP.'/quotations')->assertOk()->assertDontSee('Private to studio one');
    expect(BoqQuotations::CLIENT_STATUS)->toHaveKey('sent');
});
