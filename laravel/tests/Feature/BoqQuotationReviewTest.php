<?php

// Phase 5 · no quotation reaches the client without approval.
//  1. A BOQ Maker sends a draft for review; whoever runs the BOQ desk approves it or sends it back with a remark.
//  2. A draft that is not approved cannot leave the studio on any path: mark as sent, web link, email,
//     WhatsApp, or as a PDF. A desk member approves by sending, and that is recorded.
//  3. Review is only for a draft that still matches its BOQ, on a lead that is not archived.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Boq\BoqQuotations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** The body every review and decision request carries. */
function reviewBody(object $quote, array $extra = []): array
{
    return ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision] + $extra;
}

/** One way a quotation leaves the studio: [method, path after the quotation URL, body]. */
function reviewSendPath(string $path, object $quote): array
{
    $key = (string) Str::uuid();

    return match ($path) {
        'mark as sent' => ['post', '/mark-sent', ['request_key' => $key, 'channel' => 'manual']],
        'web link' => ['post', '/delivery/link', ['request_key' => $key, 'revision' => (int) $quote->revision]],
        'queued email' => ['post', '/delivery/email', ['request_key' => $key, 'revision' => (int) $quote->revision]],
        'email with link' => ['post', '/share', ['channel' => 'email', 'include' => 'weblink', 'recipient_email' => 'client@example.test']],
        'email with PDF' => ['post', '/share', ['channel' => 'email', 'include' => 'pdf', 'recipient_email' => 'client@example.test']],
        'WhatsApp with link' => ['post', '/share', ['channel' => 'whatsapp', 'include' => 'weblink', 'phone' => '9876543210']],
        'WhatsApp with PDF' => ['post', '/share', ['channel' => 'whatsapp', 'include' => 'pdf', 'phone' => '9876543210']],
        'WhatsApp with both' => ['post', '/share', ['channel' => 'whatsapp', 'include' => 'both', 'phone' => '9876543210']],
    };
}

// ---------------------------------------------------------------- 1. asking for approval

it('lets the right members send a draft for review', function (string $who, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this);
    Desk::as($this, $studio, $who);

    $this->postJson($quote->url.'/review/request', reviewBody($quote))->assertStatus($status);

    $row = Desk::quoteRow($quote->public_id);
    expect($row->review_state)->toBe($status === 200 ? 'pending' : null)
        ->and($row->status)->toBe('draft');
    if ($status === 200) {
        expect((int) $row->review_requested_by)->toBe($studio[$who]->user->id)->and($row->review_requested_at)->not->toBeNull();
    }
})->with([
    'the BOQ Maker of the lead' => ['esha', 200],
    'another BOQ Maker cannot even open it' => ['ekta', 404],
    'BOQ Lead' => ['bela', 200],
    'Manager' => ['mona', 200],
    'Owner' => ['owner', 200],
    'Sales' => ['sara', 403],
    'Viewer' => ['vera', 403],
    'Site Visitor' => ['vik', 403],
    'Site Visitor Lead' => ['lila', 403],
]);

it('sends for review only from a state that needs it', function (?string $from, int $status, ?string $message): void {
    [$studio, , , $quote] = Desk::quoted($this, $from);
    Desk::as($this, $studio, 'esha');

    $response = $this->postJson($quote->url.'/review/request', reviewBody($quote))->assertStatus($status);
    if ($message !== null) {
        $response->assertJsonPath('message', $message);
    }

    $row = Desk::quoteRow($quote->public_id);
    expect($row->review_state)->toBe($status === 200 ? 'pending' : $from);
    if ($status === 200) {
        // An earlier verdict and its remark are cleared: the review starts again.
        expect($row->reviewed_by)->toBeNull()->and($row->reviewed_at)->toBeNull()->and($row->review_remark)->toBeNull();
    }
})->with([
    'a fresh draft' => [null, 200, null],
    'a draft that was sent back' => ['returned', 200, null],
    'already waiting' => ['pending', 409, 'This quotation is already waiting for approval.'],
    'already approved' => ['approved', 409, 'This quotation is already approved. It can be sent to the client.'],
]);

// ---------------------------------------------------------------- 2. approving

it('lets only the BOQ desk approve', function (string $who, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, 'pending');
    Desk::as($this, $studio, $who);

    $this->postJson($quote->url.'/review/approve', reviewBody($quote))->assertStatus($status);

    $row = Desk::quoteRow($quote->public_id);
    expect($row->review_state)->toBe($status === 200 ? 'approved' : 'pending');
    if ($status === 200) {
        expect((int) $row->reviewed_by)->toBe($studio[$who]->user->id)->and($row->reviewed_at)->not->toBeNull();
    }
})->with([
    'BOQ Lead' => ['bela', 200],
    'Manager' => ['mona', 200],
    'Owner' => ['owner', 200],
    'the maker cannot approve their own work' => ['esha', 403],
    'another maker' => ['ekta', 403],
    'Sales' => ['sara', 403],
    'Viewer' => ['vera', 403],
    'Site Visitor Lead' => ['lila', 403],
]);

it('reads the right to approve from a custom role', function (array $permissions, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, 'pending');
    $studio['custom'] = Desk::member($studio['tenant'], 'viewer', 'Casey Custom', $permissions);
    Desk::as($this, $studio, 'custom');

    $this->postJson($quote->url.'/review/approve', reviewBody($quote))->assertStatus($status);
    expect(Desk::quoteRow($quote->public_id)->review_state)->toBe($status === 200 ? 'approved' : 'pending');
})->with([
    'desk right with BOQ editing' => [['boq.edit', 'boq.lead', 'workspace.read'], 200],
    'desk right alone' => [['boq.lead', 'workspace.read'], 200],
    'BOQ editing without the desk right' => [['boq.edit', 'workspace.read'], 403],
    'may finalize but does not run the desk' => [['quotation.finalize', 'boq.view', 'workspace.read'], 403],
    'leads only' => [['leads.edit', 'leads.view_all', 'workspace.read'], 403],
]);

it('approves a draft from any state but approved', function (?string $from, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, $from);
    Desk::as($this, $studio, 'bela');

    $this->postJson($quote->url.'/review/approve', reviewBody($quote))->assertStatus($status);
    expect(Desk::quoteRow($quote->public_id)->review_state)->toBe('approved');
})->with([
    'never sent for review' => [null, 200],
    'waiting for approval' => ['pending', 200],
    'sent back earlier' => ['returned', 200],
    'already approved' => ['approved', 409],
]);

// ---------------------------------------------------------------- 3. sending back

it('lets only the BOQ desk send a draft back', function (string $who, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, 'pending');
    Desk::as($this, $studio, $who);

    $this->postJson($quote->url.'/review/return', reviewBody($quote, ['remark' => 'Wardrobe rate is too low']))->assertStatus($status);

    $row = Desk::quoteRow($quote->public_id);
    expect($row->review_state)->toBe($status === 200 ? 'returned' : 'pending')
        ->and($row->review_remark)->toBe($status === 200 ? 'Wardrobe rate is too low' : null);
})->with([
    'BOQ Lead' => ['bela', 200],
    'Manager' => ['mona', 200],
    'Owner' => ['owner', 200],
    'the maker' => ['esha', 403],
    'Sales' => ['sara', 403],
    'Viewer' => ['vera', 403],
]);

it('needs a remark to send a draft back', function (mixed $remark, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, 'pending');
    Desk::as($this, $studio, 'bela');
    $body = reviewBody($quote) + ($remark === 'missing' ? [] : ['remark' => $remark]);

    $response = $this->postJson($quote->url.'/review/return', $body)->assertStatus($status);
    if ($status === 422) {
        $response->assertJsonValidationErrors('remark');
    }
    expect(Desk::quoteRow($quote->public_id)->review_state)->toBe($status === 200 ? 'returned' : 'pending');
})->with([
    'no remark field' => ['missing', 422],
    'empty remark' => ['', 422],
    'only spaces' => ['    ', 422],
    'one word' => ['Rates', 200],
    'a long remark of 1000 letters' => [str_repeat('a', 1000), 200],
    'longer than 1000 letters' => [str_repeat('a', 1001), 422],
    'not text' => [['x'], 422],
]);

it('sends back from any state but sent back', function (?string $from, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, $from);
    Desk::as($this, $studio, 'bela');

    $this->postJson($quote->url.'/review/return', reviewBody($quote, ['remark' => 'Add the false ceiling']))->assertStatus($status);
    expect(Desk::quoteRow($quote->public_id)->review_state)->toBe('returned');
})->with([
    'never sent for review' => [null, 200],
    'waiting for approval' => ['pending', 200],
    'approved but not sent yet' => ['approved', 200],
    'already sent back' => ['returned', 409],
]);

// ---------------------------------------------------------------- 4. what can be reviewed

it('reviews only a draft', function (string $state, string $step): void {
    [$studio, , , $quote] = Desk::quoted($this, $state);
    Desk::as($this, $studio, 'bela');
    $before = Desk::quoteRow($quote->public_id);

    $this->postJson($quote->url.'/review/'.$step, reviewBody($quote, $step === 'return' ? ['remark' => 'Too late'] : []))
        ->assertStatus(409)->assertJsonPath('message', 'Only a draft can be reviewed. This quotation has already gone to the client or was replaced.');

    $after = Desk::quoteRow($quote->public_id);
    expect($after->review_state)->toBe($before->review_state)->and($after->status)->toBe($state)->and((int) $after->revision)->toBe((int) $before->revision);
})->with(['sent', 'accepted', 'rejected', 'superseded'])->with(['request', 'approve', 'return']);

it('does not review a draft that no longer matches its BOQ', function (string $step, string $who): void {
    [$studio, , $boq, $quote] = Desk::quoted($this, $step === 'request' ? null : 'pending');
    Desk::editBoq($studio, $boq);
    Desk::as($this, $studio, $who);

    $this->postJson($quote->url.'/review/'.$step, reviewBody($quote, $step === 'return' ? ['remark' => 'Fix'] : []))
        ->assertStatus(409)->assertJsonPath('message', BoqQuotations::STALE_SOURCE);
    expect(Desk::quoteRow($quote->public_id)->review_state)->toBe($step === 'request' ? null : 'pending');
})->with([
    'maker asks' => ['request', 'esha'],
    'desk approves' => ['approve', 'bela'],
    'desk sends back' => ['return', 'bela'],
]);

it('does not review the quotation of an archived lead', function (string $step, string $who): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, $step === 'request' ? null : 'pending');
    DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);
    Desk::as($this, $studio, $who);

    $this->postJson($quote->url.'/review/'.$step, reviewBody($quote, $step === 'return' ? ['remark' => 'Fix'] : []))
        ->assertStatus(409)->assertJsonPath('message', BoqQuotations::ARCHIVED_LEAD);
})->with([
    'owner asks' => ['request', 'owner'],
    'desk approves' => ['approve', 'bela'],
    'desk sends back' => ['return', 'mona'],
]);

it('refuses a review request that is not well formed', function (array $change, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, 'pending');
    Desk::as($this, $studio, 'bela');
    $body = array_filter($change + reviewBody($quote), fn ($value) => $value !== 'drop');

    $this->postJson($quote->url.'/review/approve', $body)->assertStatus($status);
    expect(Desk::quoteRow($quote->public_id)->review_state)->toBe('pending');
})->with([
    'an old revision number' => [['revision' => 99], 409],
    'no revision' => [['revision' => 'drop'], 422],
    'revision zero' => [['revision' => 0], 422],
    'no request key' => [['request_key' => 'drop'], 422],
    'a request key that is not a uuid' => [['request_key' => 'abc'], 422],
    'a tenant id slipped in' => [['tenant_id' => 1], 422],
    'a status slipped in' => [['status' => 'sent'], 422],
]);

it('does not know review steps other than the three', function (string $step): void {
    [$studio, , , $quote] = Desk::quoted($this, 'pending');
    Desk::as($this, $studio, 'owner');

    // "accept" and "reject" are decisions on a sent quotation, so on a draft they are refused, not treated as a review.
    $this->postJson($quote->url.'/review/'.$step, reviewBody($quote))->assertStatus(404);
    expect(Desk::quoteRow($quote->public_id)->review_state)->toBe('pending');
})->with(['approved', 'reopen', 'cancel', 'APPROVE']);

it('answers a repeated click once', function (string $step): void {
    [$studio, , , $quote] = Desk::quoted($this, $step === 'request' ? null : 'pending');
    Desk::as($this, $studio, $step === 'request' ? 'esha' : 'bela');
    $body = reviewBody($quote, $step === 'return' ? ['remark' => 'Check the rates'] : []);

    $first = $this->postJson($quote->url.'/review/'.$step, $body)->assertOk()->json();
    $this->postJson($quote->url.'/review/'.$step, $body)->assertOk()->assertExactJson($first);

    $kind = ['request' => 'review_requested', 'approve' => 'approved', 'return' => 'returned'][$step];
    expect(array_count_values(Desk::events($quote))[$kind])->toBe(1)
        ->and((int) Desk::quoteRow($quote->public_id)->revision)->toBe((int) $quote->revision + 1);
})->with(['request', 'approve', 'return']);

it('keeps the review of another studio out of reach', function (string $step): void {
    [$studio, , , $quote] = Desk::quoted($this, 'pending');
    $other = Desk::studio($this);
    Desk::as($this, $other, 'owner');

    $this->postJson($quote->url.'/review/'.$step, reviewBody($quote, ['remark' => 'x']))->assertStatus(404);
    expect(Desk::quoteRow($quote->public_id)->review_state)->toBe('pending');
})->with(['request', 'approve', 'return']);

it('records every step of the review on the quotation', function (): void {
    [$studio, , , $quote] = Desk::quoted($this);

    Desk::as($this, $studio, 'esha');
    $this->postJson($quote->url.'/review/request', reviewBody($quote))->assertOk()->assertJsonPath('review', 'pending');
    Desk::as($this, $studio, 'bela');
    $this->postJson($quote->url.'/review/return', reviewBody(Desk::quoteRow($quote->public_id), ['remark' => 'Wardrobe rate is too low']))->assertOk()->assertJsonPath('review', 'returned');
    Desk::as($this, $studio, 'esha');
    $this->postJson($quote->url.'/review/request', reviewBody(Desk::quoteRow($quote->public_id)))->assertOk();
    Desk::as($this, $studio, 'mona');
    $this->postJson($quote->url.'/review/approve', reviewBody(Desk::quoteRow($quote->public_id)))->assertOk()->assertJsonPath('review', 'approved');

    expect(array_values(array_intersect(Desk::events($quote), ['review_requested', 'returned', 'approved'])))
        ->toBe(['review_requested', 'returned', 'review_requested', 'approved']);
    $returned = DB::table('boq_quotation_events')->where('quotation_id', $quote->id)->where('kind', 'returned')->first();
    expect(json_decode($returned->details, true))->toBe(['remark' => 'Wardrobe rate is too low'])
        ->and((int) $returned->user_id)->toBe($studio['bela']->user->id);
    $row = Desk::quoteRow($quote->public_id);
    expect((int) $row->review_requested_by)->toBe($studio['esha']->user->id)->and((int) $row->reviewed_by)->toBe($studio['mona']->user->id);
});

// ---------------------------------------------------------------- 5. nothing leaves without approval

it('stops a BOQ Maker from sending a draft that is not approved', function (string $path, ?string $state): void {
    [$studio, , , $quote] = Desk::quoted($this, $state);
    Desk::fakeSending();
    Desk::as($this, $studio, 'esha');
    [$method, $suffix, $body] = reviewSendPath($path, $quote);

    $this->json($method, $quote->url.$suffix, $body)->assertStatus(409)->assertJsonPath('message', BoqQuotations::NEEDS_APPROVAL);

    $row = Desk::quoteRow($quote->public_id);
    expect($row->status)->toBe('draft')->and($row->sent_at)->toBeNull()->and($row->review_state)->toBe($state)
        ->and(DB::table('boq_quotation_deliveries')->where('quotation_id', $quote->id)->count())->toBe(0);
})->with(['mark as sent', 'web link', 'queued email', 'email with link', 'email with PDF', 'WhatsApp with link', 'WhatsApp with PDF', 'WhatsApp with both'])
    ->with(['never reviewed' => [null], 'waiting for approval' => ['pending'], 'sent back' => ['returned']]);

it('lets a BOQ Maker send an approved draft on every path', function (string $path, string $expected): void {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    Desk::fakeSending();
    Desk::as($this, $studio, 'esha');
    [$method, $suffix, $body] = reviewSendPath($path, $quote);

    $response = $this->json($method, $quote->url.$suffix, $body);
    expect($response->status())->toBeLessThan(300);

    $row = Desk::quoteRow($quote->public_id);
    expect($row->status)->toBe($expected)->and($row->review_state)->toBe('approved')
        // The approval stays the reviewer's: sending does not rewrite who approved.
        ->and((int) $row->reviewed_by)->toBe($studio['bela']->user->id);
})->with([
    'mark as sent' => ['mark as sent', 'sent'],
    'web link' => ['web link', 'sent'],
    'queued email' => ['queued email', 'send_queued'],
    'email with link' => ['email with link', 'send_queued'],
    'email with PDF' => ['email with PDF', 'send_queued'],
    'WhatsApp with link' => ['WhatsApp with link', 'sent'],
    'WhatsApp with PDF' => ['WhatsApp with PDF', 'sent'],
    'WhatsApp with both' => ['WhatsApp with both', 'sent'],
]);

it('lets a desk member send a draft directly, and records that as the approval', function (string $who, string $path, ?string $state): void {
    [$studio, , , $quote] = Desk::quoted($this, $state);
    Desk::fakeSending();
    Desk::as($this, $studio, $who);
    [$method, $suffix, $body] = reviewSendPath($path, $quote);

    $response = $this->json($method, $quote->url.$suffix, $body);
    expect($response->status())->toBeLessThan(300);

    $row = Desk::quoteRow($quote->public_id);
    expect($row->status)->toBeIn(['sent', 'send_queued'])->and($row->review_state)->toBe('approved')
        ->and((int) $row->reviewed_by)->toBe($studio[$who]->user->id)->and($row->review_remark)->toBeNull();
    $approval = DB::table('boq_quotation_events')->where('quotation_id', $quote->id)->where('kind', 'approved')->get();
    expect($approval)->toHaveCount(1)
        ->and(json_decode($approval[0]->details, true))->toBe(['on_send' => true])
        ->and((int) $approval[0]->user_id)->toBe($studio[$who]->user->id);
})->with([
    'BOQ Lead marks a fresh draft sent' => ['bela', 'mark as sent', null],
    'BOQ Lead shares the link of a waiting draft' => ['bela', 'web link', 'pending'],
    'Manager emails a draft that was sent back' => ['mona', 'queued email', 'returned'],
    'Owner sends a fresh draft on WhatsApp' => ['owner', 'WhatsApp with link', null],
    'Owner emails the link of a waiting draft' => ['owner', 'email with link', 'pending'],
    'Manager sends the PDF of a fresh draft on WhatsApp' => ['mona', 'WhatsApp with PDF', null],
    'BOQ Lead emails the PDF of a draft sent back' => ['bela', 'email with PDF', 'returned'],
]);

it('does not approve again when a desk member sends an approved draft', function (): void {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    Desk::as($this, $studio, 'owner');

    $this->postJson($quote->url.'/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual'])->assertOk();

    $row = Desk::quoteRow($quote->public_id);
    expect($row->status)->toBe('sent')->and((int) $row->reviewed_by)->toBe($studio['bela']->user->id)
        ->and(DB::table('boq_quotation_events')->where('quotation_id', $quote->id)->where('kind', 'approved')->count())->toBe(0);
});

it('keeps the approval rule when the draft changes hands mid-way', function (): void {
    // Sent back after it was approved: the maker can no longer send it.
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    Desk::as($this, $studio, 'bela');
    $this->postJson($quote->url.'/review/return', reviewBody($quote, ['remark' => 'Wrong rate after all']))->assertOk();

    Desk::as($this, $studio, 'esha');
    $this->postJson($quote->url.'/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual'])
        ->assertStatus(409)->assertJsonPath('message', BoqQuotations::NEEDS_APPROVAL);
    $this->postJson($quote->url.'/review/request', reviewBody(Desk::quoteRow($quote->public_id)))->assertOk();
    $this->postJson($quote->url.'/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual'])->assertStatus(409);

    Desk::as($this, $studio, 'bela');
    $this->postJson($quote->url.'/review/approve', reviewBody(Desk::quoteRow($quote->public_id)))->assertOk();
    Desk::as($this, $studio, 'esha');
    $this->postJson($quote->url.'/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual'])->assertOk()->assertJsonPath('status', 'sent');
});

it('needs a fresh approval for every new version', function (): void {
    [$studio, , $boq, $first] = Desk::quoted($this, 'sent');
    Desk::editBoq($studio, $boq);
    $second = Desk::quote($studio, $boq, 'esha');
    expect($second->public_id)->not->toBe($first->public_id)->and($second->review_state)->toBeNull();

    Desk::as($this, $studio, 'esha');
    $this->postJson($second->url.'/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual'])
        ->assertStatus(409)->assertJsonPath('message', BoqQuotations::NEEDS_APPROVAL);
    // The version already with the client stays with the client until the new one is approved and sent.
    expect(Desk::quoteRow($first->public_id)->status)->toBe('sent');

    Desk::as($this, $studio, 'bela');
    $this->postJson($second->url.'/review/approve', reviewBody($second))->assertOk();
    Desk::as($this, $studio, 'esha');
    $this->postJson($second->url.'/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual'])->assertOk();
    expect(Desk::quoteRow($second->public_id)->status)->toBe('sent')->and(Desk::quoteRow($first->public_id)->status)->toBe('superseded');
});

// ---------------------------------------------------------------- 6. the PDF of a draft

it('keeps the PDF of an unapproved draft inside the BOQ desk', function (string $who, ?string $state, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, $state);
    Desk::fakeSending();
    Desk::as($this, $studio, $who);

    $response = $this->get($quote->url.'/download.pdf')->assertStatus($status);
    if ($status === 409) {
        $response->assertSee('This draft is not approved yet. Its PDF opens once the BOQ Lead approves it.');
    }
})->with([
    'maker, fresh draft' => ['esha', null, 409],
    'maker, waiting for approval' => ['esha', 'pending', 409],
    'maker, sent back' => ['esha', 'returned', 409],
    'maker, approved' => ['esha', 'approved', 200],
    'maker, sent' => ['esha', 'sent', 200],
    'viewer, fresh draft' => ['vera', null, 409],
    'viewer, approved' => ['vera', 'approved', 200],
    'viewer, final' => ['vera', 'accepted', 200],
    'BOQ Lead, fresh draft' => ['bela', null, 200],
    'Manager, sent back' => ['mona', 'returned', 200],
    'Owner, waiting' => ['owner', 'pending', 200],
    'another maker cannot open it at all' => ['ekta', 'approved', 404],
    'Sales has no BOQ pages' => ['sara', 'sent', 403],
]);

it('does not queue the PDF of an unapproved draft for a maker', function (string $who, ?string $state, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, $state);
    Desk::fakeSending();
    Desk::as($this, $studio, $who);

    $this->postJson($quote->url.'/delivery/pdf', ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision])->assertStatus($status);
    expect(DB::table('boq_quotation_deliveries')->where('quotation_id', $quote->id)->count())->toBe($status === 202 ? 1 : 0)
        // Making a PDF is not sending: the draft stays a draft and nobody is recorded as approving it.
        ->and(Desk::quoteRow($quote->public_id)->status)->toBe('draft')
        ->and(Desk::quoteRow($quote->public_id)->review_state)->toBe($state);
})->with([
    'maker, fresh draft' => ['esha', null, 409],
    'maker, waiting' => ['esha', 'pending', 409],
    'maker, sent back' => ['esha', 'returned', 409],
    'maker, approved' => ['esha', 'approved', 202],
    'BOQ Lead, fresh draft' => ['bela', null, 202],
    'Owner, waiting' => ['owner', 'pending', 202],
    'Viewer cannot make documents' => ['vera', 'approved', 403],
]);

// ---------------------------------------------------------------- 7. what the quotation page shows

it('shows each member the review step that is theirs', function (string $who, ?string $state, array $sees, array $hidden): void {
    [$studio, , , $quote] = Desk::quoted($this, $state);
    Desk::as($this, $studio, $who);

    $page = $this->get($quote->url)->assertOk()->assertSee('data-quotation-review="'.($state ?? 'none').'"', false);
    foreach ($sees as $text) {
        $page->assertSee($text, false);
    }
    foreach ($hidden as $text) {
        $page->assertDontSee($text, false);
    }
})->with([
    'maker, fresh draft: ask for review, nothing to send' => ['esha', null,
        ['Not sent for review', 'Send for review', 'data-quotation-export-locked'], ['Approve quotation', 'Mark as sent', 'Send via Email', 'Download PDF']],
    'maker, waiting: only waits' => ['esha', 'pending',
        ['Waiting for approval', 'data-quotation-export-locked'], ['Send for review', 'Approve quotation', 'Mark as sent', 'Send via Email']],
    'maker, sent back: reads the remark, asks again' => ['esha', 'returned',
        ['Sent back for changes', 'Wardrobe rate is too low', 'Send for review again'], ['Approve quotation', 'Mark as sent']],
    'maker, approved: may send' => ['esha', 'approved',
        ['Approved', 'Mark as sent', 'Download PDF'], ['Send for review', 'Approve quotation', 'data-quotation-export-locked']],
    'BOQ Lead, fresh draft: approve, send back or send' => ['bela', null,
        ['Approve quotation', 'Send back with a remark', 'Mark as sent', 'Download PDF'], ['Send for review', 'data-quotation-export-locked']],
    'BOQ Lead, waiting: approve or send back' => ['bela', 'pending',
        ['Waiting for approval', 'Approve quotation', 'Send back with a remark'], ['Send for review']],
    'BOQ Lead, sent back: may still approve' => ['bela', 'returned',
        ['Sent back for changes', 'Approve quotation'], ['Send for review', 'Send back with a remark']],
    'Owner, approved: may take the approval back' => ['owner', 'approved',
        ['Approved', 'Send back with a remark', 'Mark as sent'], ['Approve quotation', 'Send for review']],
    'Viewer, fresh draft: reads only' => ['vera', null,
        ['Not sent for review', 'data-quotation-export-locked'], ['Send for review', 'Approve quotation', 'Mark as sent', 'Download PDF']],
]);

it('shows who reviewed a quotation after it has gone to the client', function (string $state): void {
    [$studio, , , $quote] = Desk::quoted($this, $state);
    Desk::as($this, $studio, 'esha');

    $this->get($quote->url)->assertOk()->assertSee('data-quotation-review="approved"', false)->assertSee('Approved by Bela BoqLead')
        ->assertDontSee('Approve quotation')->assertDontSee('Send for review')->assertDontSee('Send back with a remark');
})->with(['sent', 'accepted', 'rejected', 'superseded']);

it('says on the page why a stale or archived draft cannot be reviewed', function (string $case, string $text): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, 'pending');
    $case === 'stale' ? Desk::editBoq($studio, $boq) : DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);
    Desk::as($this, $studio, 'bela');

    $this->get($quote->url)->assertOk()->assertSee($text)->assertDontSee('Approve quotation')->assertDontSee('Send back with a remark')->assertDontSee('Mark as sent');
})->with([
    'BOQ changed after the draft' => ['stale', 'The BOQ was edited after this draft was prepared.'],
    'lead archived' => ['archived', BoqQuotations::ARCHIVED_LEAD],
]);

it('follows the page buttons through the browser forms', function (): void {
    [$studio, , , $quote] = Desk::quoted($this);

    Desk::as($this, $studio, 'esha');
    $this->post($quote->url.'/review/request', reviewBody($quote))->assertRedirect();
    $this->get($quote->url)->assertOk()->assertSee('Sent for review by Esha Estimator');

    Desk::as($this, $studio, 'bela');
    $this->post($quote->url.'/review/return', reviewBody(Desk::quoteRow($quote->public_id), ['remark' => 'Add the TV unit']))->assertRedirect();
    $this->get($quote->url)->assertOk()->assertSee('Sent back by Bela BoqLead')->assertSee('Add the TV unit');

    // A missing remark comes back to the page with the reason, and nothing changes.
    $this->post($quote->url.'/review/approve', reviewBody(Desk::quoteRow($quote->public_id)))->assertRedirect();
    $this->post($quote->url.'/review/return', reviewBody(Desk::quoteRow($quote->public_id), ['remark' => '']))->assertRedirect();
    expect(Desk::quoteRow($quote->public_id)->review_state)->toBe('approved');
    $this->get($quote->url)->assertOk()->assertSee('Approved by Bela BoqLead');
});
