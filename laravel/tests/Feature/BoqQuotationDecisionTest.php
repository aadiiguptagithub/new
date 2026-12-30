<?php

// Phase 5 · the client's answer, and the project made from it.
//  1. Whoever handles the lead (Sales), and a member who may finalize (Owner, Manager), records the client's
//     yes or no. Sales does it from the lead, on a read-only page of the quotation the client received.
//  2. The answer is about the quotation as it was sent: a later change in the working BOQ does not block it.
//  3. An earlier version comes back when its replacement was turned down ("reopen").
//  4. A ₹0 quotation, an expired one, or one of an archived lead does not become final.
//  5. The project is made from the final quotation; a lead already closed as Won can still get its project.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Boq\BoqQuotations;
use App\Domain\Crm\ConvertLead;
use App\Domain\Entitlements\PlanConflict;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** The body of a decision: reject carries the client's reason. */
function decisionBody(object $quote, string $operation = 'accept', array $extra = []): array
{
    return $extra + ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision]
        + ($operation === 'reject' ? ['reason' => 'Budget is too high'] : []);
}

/** The body that turns the lead of a final quotation into a client and a project. */
function decisionConversion(object $lead, object $quote): array
{
    return ['request_key' => (string) Str::uuid(), 'revision' => (int) Desk::quoteRow($quote->public_id)->revision,
        'lead_revision' => (int) DB::table('leads')->where('id', $lead->id)->value('revision'), 'project_name' => 'Alpha residence'];
}

/**
 * V1 went to the client, the BOQ changed, V2 replaced it. $second is where V2 stands now.
 *
 * @return array{0: array<string, mixed>, 1: object, 2: array<string, mixed>, 3: object, 4: object}
 */
function decisionTwoVersions(TestCase $test, string $second = 'rejected'): array
{
    [$studio, $lead, $boq, $v1] = Desk::quoted($test, 'sent');
    Desk::editBoq($studio, $boq);
    $v2 = Desk::send($studio, Desk::quote($studio, $boq, 'esha'));
    if ($second !== 'sent') {
        $v2 = Desk::setQuote($studio, $v2, $second);
    }

    return [$studio, $lead, $boq, Desk::quoteRow($v1->public_id), $v2];
}

// ---------------------------------------------------------------- 1. who records the client's answer

it('lets the handler of the lead and the finalizers record the answer from the lead', function (string $who, string $operation, int $status): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    Desk::as($this, $studio, $who);

    $this->postJson(Desk::leadQuoteUrl($lead, $quote).'/'.$operation, decisionBody($quote, $operation))->assertStatus($status);

    $row = Desk::quoteRow($quote->public_id);
    $done = ['accept' => 'accepted', 'reject' => 'rejected'][$operation];
    expect($row->status)->toBe($status === 200 ? $done : 'sent')
        ->and((bool) $row->is_final)->toBe($status === 200 && $operation === 'accept');
    if ($status === 200) {
        expect((int) $row->decided_by)->toBe($studio[$who]->user->id);
    }
})->with([
    'Sales who handles the lead, yes' => ['sara', 'accept', 200],
    'Sales who handles the lead, no' => ['sara', 'reject', 200],
    'Owner, yes' => ['owner', 'accept', 200],
    'Owner, no' => ['owner', 'reject', 200],
    'Manager, yes' => ['mona', 'accept', 200],
    'Manager, no' => ['mona', 'reject', 200],
    'another Sales member, yes' => ['sohan', 'accept', 403],
    'another Sales member, no' => ['sohan', 'reject', 403],
    'BOQ Lead approves drafts, not answers' => ['bela', 'accept', 403],
    'the BOQ Maker' => ['esha', 'accept', 403],
    'the BOQ Maker, no' => ['esha', 'reject', 403],
    'Viewer' => ['vera', 'accept', 403],
    'Site Visitor' => ['vik', 'reject', 403],
    'Site Visitor Lead' => ['lila', 'accept', 403],
]);

it('applies the same rule on the BOQ side of the quotation', function (string $who, string $operation, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, 'sent');
    Desk::as($this, $studio, $who);

    $this->postJson($quote->url.'/'.$operation, decisionBody($quote, $operation))->assertStatus($status);
    expect(Desk::quoteRow($quote->public_id)->status)->toBe($status === 200 ? ['accept' => 'accepted', 'reject' => 'rejected'][$operation] : 'sent');
})->with([
    'Owner, yes' => ['owner', 'accept', 200],
    'Manager, no' => ['mona', 'reject', 200],
    'the handler, yes' => ['sara', 'accept', 200],
    'the handler, no' => ['sara', 'reject', 200],
    'another Sales member' => ['sohan', 'accept', 403],
    'BOQ Lead' => ['bela', 'accept', 403],
    'BOQ Lead, no' => ['bela', 'reject', 403],
    'the BOQ Maker' => ['esha', 'accept', 403],
    'another BOQ Maker' => ['ekta', 'reject', 403],
    'Viewer' => ['vera', 'accept', 403],
    'Site Visitor Lead' => ['lila', 'reject', 403],
]);

it('reads the right to decide from a custom role', function (array $permissions, bool $handler, int $status): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    $studio['custom'] = Desk::member($studio['tenant'], 'viewer', 'Casey Custom', $permissions);
    if ($handler) {
        DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $studio['custom']->id]);
    }
    Desk::as($this, $studio, 'custom');

    $this->postJson($quote->url.'/accept', decisionBody($quote))->assertStatus($status);
    expect(Desk::quoteRow($quote->public_id)->status)->toBe($status === 200 ? 'accepted' : 'sent');
})->with([
    'may finalize' => [['quotation.finalize', 'boq.view', 'workspace.read'], false, 200],
    'handles the lead' => [['leads.edit', 'workspace.read'], true, 200],
    'edits leads but does not handle this one' => [['leads.edit', 'workspace.read'], false, 403],
    'sees every lead but does not handle this one' => [['leads.edit', 'leads.view_all', 'workspace.read'], false, 403],
    'runs the BOQ desk only' => [['boq.edit', 'boq.lead', 'workspace.read'], false, 403],
    'a maker who may finalize, lead not given to them' => [['boq.edit', 'quotation.finalize', 'workspace.read'], false, 403],
    'reads leads only' => [['workspace.read'], false, 403],
]);

it('follows the lead when it moves to another handler', function (?string $newHandler, array $outcome): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    DB::table('leads')->where('id', $lead->id)->update(['assignee_id' => $newHandler === null ? null : $studio[$newHandler]->id]);

    foreach ($outcome as $who => $status) {
        Desk::as($this, $studio, $who);
        $this->postJson($quote->url.'/reject', ['revision' => 99] + decisionBody($quote, 'reject'))->assertStatus($status);
    }
    expect(Desk::quoteRow($quote->public_id)->status)->toBe('sent');
})->with([
    // A stale revision number makes an allowed member reach the "reload" answer (409) without deciding anything.
    'given to Sohan' => ['sohan', ['sara' => 403, 'sohan' => 409, 'owner' => 409]],
    'given to the Manager' => ['mona', ['sara' => 403, 'sohan' => 403, 'mona' => 409]],
    'left without a handler' => [null, ['sara' => 403, 'sohan' => 403, 'owner' => 409, 'mona' => 409]],
]);

it('does not count a handler who was removed from the studio', function (string $memberStatus, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, 'sent');
    Desk::as($this, $studio, 'sara');
    DB::table('memberships')->where('id', $studio['sara']->id)->update(['status' => $memberStatus]);

    $response = $this->postJson($quote->url.'/accept', decisionBody($quote));
    expect($response->status())->toBe($status)->and(Desk::quoteRow($quote->public_id)->status)->toBe($status === 200 ? 'accepted' : 'sent');
})->with(['active' => ['active', 200], 'suspended' => ['suspended', 403]]);

// ---------------------------------------------------------------- 2. what can be answered

it('answers only a quotation that is with the client', function (?string $state, string $operation, int $status): void {
    [$studio, , , $quote] = Desk::quoted($this, $state);
    Desk::as($this, $studio, 'owner');

    $response = $this->postJson($quote->url.'/'.$operation, decisionBody($quote, $operation))->assertStatus($status);
    if ($status === 409) {
        $response->assertJsonPath('message', 'Only a quotation that has been sent to the client can be accepted or rejected.');
    }
    $before = in_array($state, [null, 'pending', 'approved'], true) ? 'draft' : $state;
    expect(Desk::quoteRow($quote->public_id)->status)->toBe($status === 200 ? ['accept' => 'accepted', 'reject' => 'rejected'][$operation] : $before);
})->with([
    'sent, yes' => ['sent', 'accept', 200],
    'sent, no' => ['sent', 'reject', 200],
    'a draft, yes' => [null, 'accept', 409],
    'a draft, no' => [null, 'reject', 409],
    'a draft waiting for approval' => ['pending', 'accept', 409],
    'an approved draft that was not sent' => ['approved', 'accept', 409],
    'already final, yes again' => ['accepted', 'accept', 409],
    'already final, no' => ['accepted', 'reject', 409],
    'already rejected, yes' => ['rejected', 'accept', 409],
    'already rejected, no again' => ['rejected', 'reject', 409],
    'replaced by a newer version, yes' => ['superseded', 'accept', 409],
    'replaced by a newer version, no' => ['superseded', 'reject', 409],
]);

it('needs the client\'s reason to record a no', function (mixed $reason, int $status): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    Desk::as($this, $studio, 'sara');
    $body = ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision] + ($reason === 'missing' ? [] : ['reason' => $reason]);

    $response = $this->postJson(Desk::leadQuoteUrl($lead, $quote).'/reject', $body)->assertStatus($status);
    if ($status === 422) {
        $response->assertJsonValidationErrors('reason');
    }
    $row = Desk::quoteRow($quote->public_id);
    expect($row->status)->toBe($status === 200 ? 'rejected' : 'sent')->and($row->rejection_reason)->toBe($status === 200 ? $reason : null);
})->with([
    'no reason field' => ['missing', 422],
    'empty reason' => ['', 422],
    'a short reason' => ['Too costly', 200],
    'a reason of 500 letters' => [str_repeat('r', 500), 200],
    'longer than 500 letters' => [str_repeat('r', 501), 422],
    'not text' => [['x'], 422],
]);

it('refuses a decision that is not well formed', function (string $operation, array $change, int $status): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    Desk::as($this, $studio, 'sara');
    $body = array_filter($change + decisionBody($quote, $operation), fn ($value) => $value !== 'drop');

    $this->postJson(Desk::leadQuoteUrl($lead, $quote).'/'.$operation, $body)->assertStatus($status);
    expect(Desk::quoteRow($quote->public_id)->status)->toBe('sent');
})->with([
    'an old revision number' => ['accept', ['revision' => 99], 409],
    'no revision' => ['accept', ['revision' => 'drop'], 422],
    'no request key' => ['reject', ['request_key' => 'drop'], 422],
    'a request key that is not a uuid' => ['accept', ['request_key' => 'abc'], 422],
    'a reason on a yes' => ['accept', ['reason' => 'because'], 422],
    'a tenant id slipped in' => ['accept', ['tenant_id' => 1], 422],
    'a status slipped in' => ['reject', ['status' => 'accepted'], 422],
    'a final flag slipped in' => ['reject', ['is_final' => true], 422],
]);

it('records a repeated click once', function (string $operation): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    Desk::as($this, $studio, 'sara');
    $body = decisionBody($quote, $operation);

    $first = $this->postJson(Desk::leadQuoteUrl($lead, $quote).'/'.$operation, $body)->assertOk()->json();
    $this->postJson(Desk::leadQuoteUrl($lead, $quote).'/'.$operation, $body)->assertOk()->assertExactJson($first);

    $kind = ['accept' => 'accepted', 'reject' => 'rejected'][$operation];
    expect(array_count_values(Desk::events($quote))[$kind])->toBe(1);
})->with(['accept', 'reject']);

it('keeps the quotation of another studio out of reach', function (string $operation): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    $other = Desk::studio($this);
    Desk::as($this, $other, 'owner');

    $this->postJson($quote->url.'/'.$operation, decisionBody($quote, $operation))->assertStatus(404);
    $this->postJson(Desk::leadQuoteUrl($lead, $quote).'/'.$operation, decisionBody($quote, $operation))->assertStatus(404);
    $this->get(Desk::leadQuoteUrl($lead, $quote))->assertStatus(404);
    expect(Desk::quoteRow($quote->public_id)->status)->toBe('sent');
})->with(['accept', 'reject', 'reopen']);

it('does not let a lead borrow the quotation of another lead', function (): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    $sohans = Desk::lead($studio, 'Beta Client', 'sohan');
    Desk::as($this, $studio, 'sohan');

    // Sohan handles Beta, not Alpha: Alpha's quotation does not open under Beta's address.
    $this->get(Desk::leadQuoteUrl($sohans, $quote))->assertStatus(404);
    $this->postJson(Desk::leadQuoteUrl($sohans, $quote).'/accept', decisionBody($quote))->assertStatus(404);
    $this->get(Desk::leadQuoteUrl($lead, $quote))->assertStatus(403);
    expect(Desk::quoteRow($quote->public_id)->status)->toBe('sent');
});

// ---------------------------------------------------------------- 3. the BOQ changed after sending

it('records the answer even when the BOQ was edited after the quotation went out', function (string $who, string $operation): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, 'sent');
    Desk::editBoq($studio, $boq);
    Desk::as($this, $studio, $who);

    $this->postJson(Desk::leadQuoteUrl($lead, $quote).'/'.$operation, decisionBody($quote, $operation))->assertOk();

    $row = Desk::quoteRow($quote->public_id);
    expect($row->status)->toBe(['accept' => 'accepted', 'reject' => 'rejected'][$operation])
        // The quotation is final at the rates it was sent with, not at the edited BOQ's.
        ->and($row->snapshot_hash)->toBe($quote->snapshot_hash);
})->with([
    'handler, yes' => ['sara', 'accept'],
    'handler, no' => ['sara', 'reject'],
    'owner, yes' => ['owner', 'accept'],
    'manager, no' => ['mona', 'reject'],
]);

it('keeps the sent quotation with the client while a newer draft waits', function (): void {
    [$studio, $lead, $boq, $v1] = Desk::quoted($this, 'sent');
    Desk::editBoq($studio, $boq);
    $draft = Desk::quote($studio, $boq, 'esha');
    expect(Desk::quoteRow($v1->public_id)->status)->toBe('sent')->and($draft->status)->toBe('draft');

    // The client says yes to what they have in hand: V1 becomes final although a V2 draft exists.
    Desk::as($this, $studio, 'sara');
    $this->postJson(Desk::leadQuoteUrl($lead, $v1).'/accept', decisionBody($v1))->assertOk();
    expect(Desk::quoteRow($v1->public_id)->status)->toBe('accepted');
});

// ---------------------------------------------------------------- 4. what cannot become final

it('does not make an expired quotation final, but lets it be rejected', function (string $operation, int $status): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    $quote = Desk::expire($quote);
    Desk::as($this, $studio, 'sara');

    $response = $this->postJson(Desk::leadQuoteUrl($lead, $quote).'/'.$operation, decisionBody($quote, $operation))->assertStatus($status);
    if ($status === 409) {
        $response->assertJsonPath('message', 'This quotation has expired. Revise its validity before recording acceptance.');
    }
})->with(['yes' => ['accept', 409], 'no' => ['reject', 200]]);

it('does not make a ₹0 quotation final', function (string $who): void {
    [$studio, , , $quote] = Desk::quoted($this, 'sent');
    $quote = Desk::zero($quote);
    Desk::as($this, $studio, $who);

    $this->postJson($quote->url.'/accept', decisionBody($quote))->assertStatus(409)->assertJsonPath('message', BoqQuotations::ZERO_TOTAL);
    expect(Desk::quoteRow($quote->public_id)->status)->toBe('sent');
    // It can still be closed as rejected.
    $this->postJson($quote->url.'/reject', decisionBody($quote, 'reject'))->assertOk();
})->with(['sara', 'owner', 'mona']);

it('does not prepare or send a quotation that totals ₹0', function (string $step): void {
    $studio = Desk::studio($this);
    Desk::plan($studio, ['boq_pdf_only' => false, 'personal_whatsapp' => true]);
    $lead = Desk::lead($studio, 'Zero Client');
    Desk::give($studio, $lead, 'esha');

    if ($step === 'prepare') {
        $boq = Desk::boq($studio, $lead, 'esha', '0');
        expect(fn () => Desk::quote($studio, $boq, 'esha'))->toThrow(PlanConflict::class, 'This BOQ totals ₹0. Add the rates of its items before preparing a quotation.');
        expect(DB::table('boq_quotations')->where('lead_id', $lead->id)->count())->toBe(0);

        return;
    }
    $quote = Desk::zero(Desk::quote($studio, Desk::boq($studio, $lead, 'esha'), 'esha'));
    Desk::as($this, $studio, 'owner');
    [$suffix, $body] = match ($step) {
        'mark as sent' => ['/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual']],
        'web link' => ['/delivery/link', ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision]],
        'WhatsApp' => ['/share', ['channel' => 'whatsapp', 'include' => 'weblink', 'phone' => '9876543210']],
    };
    $this->postJson($quote->url.$suffix, $body)->assertStatus(409)->assertJsonPath('message', BoqQuotations::ZERO_TOTAL);
    expect(Desk::quoteRow($quote->public_id)->status)->toBe('draft');
})->with(['prepare', 'mark as sent', 'web link', 'WhatsApp']);

it('allows only one final quotation for a lead', function (): void {
    [$studio, $lead, $boq, $v1] = Desk::quoted($this, 'accepted');
    // A newer version that reached the client while the first one stayed final (two members acting at the same moment).
    Desk::editBoq($studio, $boq);
    $other = Desk::setQuote($studio, Desk::quote($studio, $boq, 'esha'), 'sent');
    Desk::as($this, $studio, 'sara');

    $this->postJson(Desk::leadQuoteUrl($lead, $other).'/accept', decisionBody($other))
        ->assertStatus(409)->assertJsonPath('message', 'This lead already has a final quotation. Revise that quotation first.');
    expect(Desk::quoteRow($other->public_id)->status)->toBe('sent')->and(Desk::quoteRow($v1->public_id)->status)->toBe('accepted');
});

it('does not work on the quotation of an archived lead', function (string $step, string $who, int $status): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, in_array($step, ['accept', 'reject'], true) ? 'sent' : null);
    DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);
    Desk::fakeSending();

    if ($step === 'prepare') {
        Desk::editBoq($studio, $boq);
        expect(fn () => Desk::quote($studio, $boq, $who))->toThrow(PlanConflict::class, BoqQuotations::ARCHIVED_LEAD);

        return;
    }
    Desk::as($this, $studio, $who);
    [$suffix, $body] = match ($step) {
        'accept', 'reject' => ['/'.$step, decisionBody($quote, $step)],
        'mark as sent' => ['/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual']],
        'web link' => ['/delivery/link', ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision]],
        'email' => ['/share', ['channel' => 'email', 'include' => 'weblink', 'recipient_email' => 'client@example.test']],
        'WhatsApp' => ['/share', ['channel' => 'whatsapp', 'include' => 'weblink', 'phone' => '9876543210']],
    };
    $response = $this->postJson($quote->url.$suffix, $body)->assertStatus($status);
    if ($status === 409) {
        $response->assertJsonPath('message', BoqQuotations::ARCHIVED_LEAD);
    }
})->with([
    'prepare a new quotation' => ['prepare', 'owner', 409],
    'mark a draft as sent' => ['mark as sent', 'owner', 409],
    'share the link of a draft' => ['web link', 'bela', 409],
    'email a draft' => ['email', 'mona', 409],
    'WhatsApp a draft' => ['WhatsApp', 'owner', 409],
    'make it final' => ['accept', 'owner', 409],
    // Closing the paperwork of an archived lead stays possible.
    'record the rejection' => ['reject', 'owner', 200],
]);

// ---------------------------------------------------------------- 5. reopening an earlier version

it('brings an earlier version back after its replacement was turned down', function (string $who): void {
    [$studio, $lead, , $v1, $v2] = decisionTwoVersions($this, 'rejected');
    expect($v1->status)->toBe('superseded')->and($v2->status)->toBe('rejected');
    Desk::as($this, $studio, $who);

    $this->postJson(Desk::leadQuoteUrl($lead, $v1).'/reopen', decisionBody($v1, 'reopen'))->assertOk()->assertJsonPath('status', 'sent');

    $row = Desk::quoteRow($v1->public_id);
    expect($row->status)->toBe('sent')->and((bool) $row->is_final)->toBeFalse()->and($row->decided_by)->toBeNull()
        ->and(Desk::events($v1))->toContain('reopened');
    // And the client's yes can now be recorded on it.
    $this->postJson(Desk::leadQuoteUrl($lead, $v1).'/accept', decisionBody($row))->assertOk();
    expect(Desk::quoteRow($v1->public_id)->status)->toBe('accepted')->and(Desk::quoteRow($v2->public_id)->status)->toBe('rejected');
})->with(['sara', 'owner', 'mona']);

it('lets only those who record the answer reopen a version', function (string $who, int $status): void {
    [$studio, , , $v1] = decisionTwoVersions($this, 'rejected');
    Desk::as($this, $studio, $who);

    $this->postJson($v1->url.'/reopen', decisionBody($v1, 'reopen'))->assertStatus($status);
    expect(Desk::quoteRow($v1->public_id)->status)->toBe($status === 200 ? 'sent' : 'superseded');
})->with([
    'the handler' => ['sara', 200],
    'Owner' => ['owner', 200],
    'another Sales member' => ['sohan', 403],
    'BOQ Lead' => ['bela', 403],
    'the BOQ Maker' => ['esha', 403],
    'Viewer' => ['vera', 403],
]);

it('reopens only when nothing else of the lead is with the client', function (string $second, string $message): void {
    [$studio, $lead, , $v1, $v2] = decisionTwoVersions($this, $second);
    Desk::as($this, $studio, 'sara');

    $this->postJson(Desk::leadQuoteUrl($lead, $v1).'/reopen', decisionBody($v1, 'reopen'))
        ->assertStatus(409)->assertJsonPath('message', str_replace(':number', $v2->number, $message));
    expect(Desk::quoteRow($v1->public_id)->status)->toBe('superseded');
})->with([
    'the newer version is still with the client' => ['sent', 'Quotation :number of this lead is still with the client. Record the client\'s decision on it before reopening an earlier version.'],
    'the newer version is final' => ['accepted', 'Quotation :number of this lead is still with the client. Record the client\'s decision on it before reopening an earlier version.'],
]);

it('does not reopen what was never replaced after being sent', function (?string $state, string $message): void {
    [$studio, , , $quote] = Desk::quoted($this, $state === 'superseded-draft' ? null : $state);
    if ($state === 'superseded-draft') {
        DB::table('boq_quotations')->where('id', $quote->id)->update(['status' => 'superseded', 'sent_at' => null]);
    }
    Desk::as($this, $studio, 'owner');

    $this->postJson($quote->url.'/reopen', decisionBody($quote, 'reopen'))->assertStatus(409)->assertJsonPath('message', $message);
})->with([
    'a draft' => [null, 'Only an earlier version that was sent to the client and then replaced can be reopened.'],
    'a quotation still with the client' => ['sent', 'Only an earlier version that was sent to the client and then replaced can be reopened.'],
    'a final quotation' => ['accepted', 'Only an earlier version that was sent to the client and then replaced can be reopened.'],
    'a rejected quotation' => ['rejected', 'Only an earlier version that was sent to the client and then replaced can be reopened.'],
    'a draft that was replaced before it was ever sent' => ['superseded-draft', 'Only an earlier version that was sent to the client and then replaced can be reopened.'],
]);

it('does not reopen an expired version, one of an archived lead, or one of a lead that is already a project', function (string $case, string $message): void {
    [$studio, $lead, , $v1, $v2] = decisionTwoVersions($this, 'rejected');
    match ($case) {
        'expired' => $v1 = Desk::expire($v1),
        'archived' => DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]),
        'converted' => (function () use ($studio, $lead, $v2): void {
            // The lead became a project from another quotation of it.
            $final = Desk::setQuote($studio, $v2, 'accepted');
            Desk::inStudio($studio, fn () => app(ConvertLead::class)->convert($studio['owner']->user, $final->public_id, decisionConversion($lead, $final)));
            DB::table('boq_quotations')->where('id', $final->id)->update(['status' => 'rejected', 'is_final' => false]);
        })(),
    };
    Desk::as($this, $studio, 'owner');

    $this->postJson($v1->url.'/reopen', decisionBody($v1, 'reopen'))->assertStatus(409)->assertJsonPath('message', $message);
    expect(Desk::quoteRow($v1->public_id)->status)->toBe('superseded');
})->with([
    'expired' => ['expired', 'This quotation has expired. Prepare a new version with a new validity date instead of reopening it.'],
    'archived' => ['archived', BoqQuotations::ARCHIVED_LEAD],
    'converted' => ['converted', 'This lead is already a project. Its quotations are closed.'],
]);

it('closes a reopened version again when a newer one goes to the client', function (): void {
    [$studio, $lead, $boq, $v1] = decisionTwoVersions($this, 'rejected');
    Desk::as($this, $studio, 'sara');
    $this->postJson(Desk::leadQuoteUrl($lead, $v1).'/reopen', decisionBody($v1, 'reopen'))->assertOk();

    Desk::editBoq($studio, $boq);
    $v3 = Desk::send($studio, Desk::quote($studio, $boq, 'esha'));

    expect($v3->status)->toBe('sent')->and(Desk::quoteRow($v1->public_id)->status)->toBe('superseded');
});

// ---------------------------------------------------------------- 6. the quotation as the lead's handler reads it

it('opens the client\'s quotation from the lead for those who may work on the lead', function (string $who, int $status): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    Desk::as($this, $studio, $who);

    $page = $this->get(Desk::leadQuoteUrl($lead, $quote))->assertStatus($status);
    if ($status === 200) {
        $page->assertSee('data-lead-quotation="sent"', false)->assertSee($quote->number)->assertSee('Alpha Client')->assertSee('Waiting for the client');
    }
})->with([
    'the handler' => ['sara', 200],
    'Owner' => ['owner', 200],
    'Manager' => ['mona', 200],
    'another Sales member' => ['sohan', 403],
    'BOQ Lead has the BOQ pages instead' => ['bela', 403],
    'the BOQ Maker' => ['esha', 403],
    'Viewer' => ['vera', 403],
    'Site Visitor' => ['vik', 403],
    'Site Visitor Lead' => ['lila', 403],
]);

it('shows the handler only what went to the client', function (?string $state, int $status): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, $state);
    Desk::as($this, $studio, 'sara');

    $this->get(Desk::leadQuoteUrl($lead, $quote))->assertStatus($status);
})->with([
    'a fresh draft' => [null, 404],
    'a draft waiting for approval' => ['pending', 404],
    'a draft sent back' => ['returned', 404],
    'an approved draft not sent yet' => ['approved', 404],
    'sent' => ['sent', 200],
    'final' => ['accepted', 200],
    'rejected' => ['rejected', 200],
    'replaced' => ['superseded', 200],
]);

it('offers on that page the step that fits the quotation', function (string $who, string $state, array $sees, array $hidden): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, $state);
    Desk::as($this, $studio, $who);

    $page = $this->get(Desk::leadQuoteUrl($lead, $quote))->assertOk()->assertSee('data-lead-quotation="'.$state.'"', false);
    foreach ($sees as $text) {
        $page->assertSee($text, false);
    }
    foreach ($hidden as $text) {
        $page->assertDontSee($text, false);
    }
})->with([
    'handler, with the client' => ['sara', 'sent', ['Client said yes · mark final', 'Client said no', 'Call client'], ['Open this version again', 'Open in BOQ &amp; quotations']],
    'handler, final' => ['sara', 'accepted', ['Final', 'Marked final', 'Sara Sales'], ['Client said yes', 'Client said no', 'Open this version again']],
    'handler, rejected' => ['sara', 'rejected', ['Rejected', 'Too costly'], ['Client said yes', 'Client said no']],
    'handler, replaced with nothing to reopen it for' => ['sara', 'superseded', ['Replaced by a newer version'], ['Client said yes', 'Client said no']],
    'owner, with the client' => ['owner', 'sent', ['Client said yes · mark final', 'Client said no', 'Open in BOQ &amp; quotations'], []],
    'manager, final' => ['mona', 'accepted', ['Final', 'Open in BOQ &amp; quotations'], ['Client said yes']],
]);

it('reads the quotation without the buttons for a member who sees every lead but cannot decide', function (): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    $studio['custom'] = Desk::member($studio['tenant'], 'viewer', 'Casey Custom', ['leads.edit', 'leads.view_all', 'workspace.read']);
    Desk::as($this, $studio, 'custom');

    $this->get(Desk::leadQuoteUrl($lead, $quote))->assertOk()->assertSee('The member who handles this lead records the client')
        ->assertDontSee('Client said yes')->assertDontSee('Client said no');
});

it('shows on that page why a yes is not possible', function (string $case, string $text): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    $case === 'expired' ? Desk::expire($quote) : DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);
    Desk::as($this, $studio, $case === 'expired' ? 'sara' : 'owner');

    $this->get(Desk::leadQuoteUrl($lead, $quote))->assertOk()->assertSee($text)->assertDontSee('Client said yes · mark final');
})->with([
    'expired' => ['expired', 'This quotation is past its validity date, so it cannot be made final.'],
    'archived lead' => ['archived', 'This lead is archived. Restore it before recording the client'],
]);

it('offers to reopen on the page only when that is possible', function (string $second, bool $offered): void {
    [$studio, $lead, , $v1] = decisionTwoVersions($this, $second);
    Desk::as($this, $studio, 'sara');

    $page = $this->get(Desk::leadQuoteUrl($lead, $v1))->assertOk()->assertSee('Versions sent to this client');
    $offered ? $page->assertSee('Open this version again') : $page->assertDontSee('Open this version again');
})->with([
    'the newer version was rejected' => ['rejected', true],
    'the newer version is with the client' => ['sent', false],
    'the newer version is final' => ['accepted', false],
]);

it('walks the browser forms of the page', function (): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'sent');
    Desk::as($this, $studio, 'sara');
    $url = Desk::leadQuoteUrl($lead, $quote);

    // A no without a reason comes back to the page and changes nothing.
    $this->post($url.'/reject', ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision])->assertRedirect();
    expect(Desk::quoteRow($quote->public_id)->status)->toBe('sent');

    $this->followingRedirects()->post($url.'/accept', decisionBody($quote))->assertOk()
        ->assertSee('Quotation '.$quote->number.' marked final.')->assertSee('data-lead-quotation="accepted"', false);
});

it('lists the sent quotations on the lead for whoever handles it', function (string $who, ?string $state, bool $listed): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, $state);
    Desk::as($this, $studio, $who);

    $page = $this->get(Desk::APP.'/leads/'.$lead->url_reference)->assertOk();
    $link = '/leads/'.$lead->url_reference.'/quotations/';
    $listed ? $page->assertSee('Quotations sent to the client')->assertSee($link, false)->assertSee($quote->number)
        : $page->assertDontSee('Quotations sent to the client')->assertDontSee($link, false);
})->with([
    'handler, sent' => ['sara', 'sent', true],
    'handler, final' => ['sara', 'accepted', true],
    'handler, rejected' => ['sara', 'rejected', true],
    'handler, replaced' => ['sara', 'superseded', true],
    'handler, only a draft exists' => ['sara', null, false],
    'handler, draft waiting for approval' => ['sara', 'pending', false],
    'handler, approved but not sent' => ['sara', 'approved', false],
    'owner, sent' => ['owner', 'sent', true],
    'manager, sent' => ['mona', 'sent', true],
]);

it('labels the lead\'s quotation button by what is left to do', function (string $state, string $label): void {
    [$studio, $lead] = Desk::quoted($this, $state);
    Desk::as($this, $studio, 'sara');

    $this->get(Desk::APP.'/leads/'.$lead->url_reference)->assertOk()->assertSee('data-lead-quotation-row="'.$state.'"', false)->assertSee($label, false);
})->with([
    'with the client' => ['sent', 'Record client&#039;s answer'],
    'final' => ['accepted', 'View quotation'],
    'rejected' => ['rejected', 'View quotation'],
]);

// ---------------------------------------------------------------- 7. the project

it('makes the project from the final quotation', function (string $case, int $status, ?string $message): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, in_array($case, ['only sent', 'a draft'], true) ? ($case === 'a draft' ? null : 'sent') : 'accepted');
    $closedAs = fn (string $code) => DB::table('leads')->where('id', $lead->id)
        ->update(['status_id' => DB::table('lead_statuses')->where('tenant_id', $studio['tenant'])->where('code', $code)->value('id')]);
    match ($case) {
        'BOQ edited after the client agreed' => Desk::editBoq($studio, $boq),
        'lead already closed as Won' => $closedAs('won'),
        'lead closed as Lost' => $closedAs('lost'),
        'lead archived' => DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]),
        default => null,
    };
    Desk::as($this, $studio, 'owner');

    $response = $this->postJson(Desk::APP.'/api/v1/quotations/'.$quote->public_id.'/conversion', decisionConversion($lead, $quote))->assertStatus($status);
    if ($message !== null) {
        $response->assertJsonPath('message', $message);
    }
    expect(DB::table('projects')->where('tenant_id', $studio['tenant'])->where('lead_id', $lead->id)->count())->toBe($status === 201 ? 1 : 0);
    if ($status === 201) {
        $leadRow = DB::table('leads')->where('id', $lead->id)->first();
        expect(DB::table('lead_statuses')->where('id', $leadRow->status_id)->value('code'))->toBe('won');
    }
})->with([
    'final quotation' => ['final', 201, null],
    'BOQ edited after the client agreed' => ['BOQ edited after the client agreed', 201, null],
    'lead already closed as Won' => ['lead already closed as Won', 201, null],
    'lead closed as Lost' => ['lead closed as Lost', 409, 'This lead is closed as "Lost". Move it to an open or Won status before creating the project.'],
    'lead archived' => ['lead archived', 409, 'This lead is archived. Restore it before converting it to a client.'],
    'only sent, the client has not said yes' => ['only sent', 409, ConvertLead::NOT_FINAL],
    'a draft' => ['a draft', 409, ConvertLead::NOT_FINAL],
]);

it('lets Owner, Manager and the BOQ Lead create the project, and nobody else', function (string $who, int $status): void {
    [$studio, $lead, , $quote] = Desk::quoted($this, 'accepted');
    Desk::as($this, $studio, $who);

    $this->postJson(Desk::APP.'/api/v1/quotations/'.$quote->public_id.'/conversion', decisionConversion($lead, $quote))->assertStatus($status);
    expect(DB::table('projects')->where('lead_id', $lead->id)->count())->toBe($status === 201 ? 1 : 0);
})->with([
    'Owner' => ['owner', 201],
    'Manager' => ['mona', 201],
    'BOQ Lead, who runs the BOQ desk' => ['bela', 201],
    'Sales who handles the lead' => ['sara', 403],
    'another Sales member' => ['sohan', 403],
    'the BOQ Maker' => ['esha', 403],
    'the other BOQ Maker' => ['ekta', 403],
    'Site Visitor' => ['vik', 403],
    'Site Visitor Lead' => ['lila', 403],
    'Viewer' => ['vera', 403],
]);

it('offers the convert button on the lead as soon as the quotation is final', function (string $case, bool $offered): void {
    [$studio, $lead, $boq, $quote] = Desk::quoted($this, $case === 'only sent' ? 'sent' : 'accepted');
    match ($case) {
        'BOQ edited afterwards' => Desk::editBoq($studio, $boq),
        'closed as Won by hand' => DB::table('leads')->where('id', $lead->id)->update(['status_id' => DB::table('lead_statuses')->where('tenant_id', $studio['tenant'])->where('code', 'won')->value('id')]),
        'closed as Lost' => DB::table('leads')->where('id', $lead->id)->update(['status_id' => DB::table('lead_statuses')->where('tenant_id', $studio['tenant'])->where('code', 'lost')->value('id')]),
        default => null,
    };
    Desk::as($this, $studio, 'owner');

    $page = $this->get(Desk::APP.'/leads/'.$lead->url_reference.'?tab=commercial');
    $page = $page->isRedirect() ? $this->get($page->headers->get('Location')) : $page;
    $link = '/quotations/'.$quote->public_id.'/conversion';
    $offered ? $page->assertOk()->assertSee($link, false) : $page->assertOk()->assertDontSee($link, false);
})->with([
    'final' => ['final', true],
    'BOQ edited afterwards' => ['BOQ edited afterwards', true],
    'closed as Won by hand' => ['closed as Won by hand', true],
    'closed as Lost' => ['closed as Lost', false],
    'only sent' => ['only sent', false],
]);

it('reads a won status by its code or its name', function (string $code, string $name, bool $won): void {
    expect(ConvertLead::isWon((object) ['code' => $code, 'name' => $name]))->toBe($won);
})->with([
    'the default Won' => ['won', 'Won', true],
    'a renamed code' => ['deal_won', 'Closed', true],
    'converted' => ['converted', 'Converted', true],
    'named by the studio' => ['custom_1', 'Deal Won 🎉', true],
    'upper case code' => ['WON', 'Done', true],
    'Lost' => ['lost', 'Lost', false],
    'Not interested' => ['not_interested', 'Not interested', false],
    'Junk' => ['junk', 'Junk / spam', false],
]);
