<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, PlanCatalogue::class);

// A studio can close its own ticket but never reopen it (only Platform Support can). The studio page must therefore
// not offer a "Reopen ticket" button that can only be refused: it shows the closed state and the way to a new ticket.

/** A studio with one ticket in the given state, its owner signed in. Bound to the test: `studioTicket()->call($this, 'closed')`. */
function studioTicket(): Closure
{
    return function (string $state): array {
        $company = $this->entitlementFixture(false);
        $this->withCredentials();
        $this->signIntoPanel($company['user']);
        $this->post('http://app.atelier.test/support/tickets', ['request_key' => (string) Str::uuid(), 'subject' => 'Printer of quotations', 'body' => 'First message'])->assertRedirect();
        $ticket = DB::table('support_tickets')->where('tenant_id', $company['tenant']->id)->firstOrFail();
        if ($state === 'closed') {
            $this->patch('http://app.atelier.test/support/tickets/'.$ticket->public_id, ['state' => 'closed', 'revision' => $ticket->revision])->assertRedirect();
            $ticket = DB::table('support_tickets')->where('id', $ticket->id)->firstOrFail();
            expect($ticket->state)->toBe('closed');
        }

        return [$company, $ticket];
    };
}

it('shows a closed ticket to the studio without a reopen button and with the way to a new ticket', function (string $address): void {
    [, $ticket] = studioTicket()->call($this, 'closed');

    $this->get('http://app.atelier.test/'.$address.'/'.$ticket->public_id)->assertOk()
        ->assertSee('Closed')
        ->assertSee('This ticket is closed, so it cannot take new messages.')
        ->assertSee('Open a new ticket')
        ->assertSee('data-dialog-open="new-support-ticket"', false)
        ->assertDontSee('Reopen ticket')
        ->assertDontSee('Close ticket')
        ->assertDontSee('Send reply')
        ->assertDontSee('name="state" value="open"', false);
})->with(['support/tickets', 'support-tickets', 'tickets']);

it('still offers the studio Close ticket and the reply box while the ticket is open', function (string $address): void {
    [, $ticket] = studioTicket()->call($this, 'open');

    $this->get('http://app.atelier.test/'.$address.'/'.$ticket->public_id)->assertOk()
        ->assertSee('Close ticket')
        ->assertSee('Send reply')
        ->assertSee('name="state" value="closed"', false)
        ->assertDontSee('Reopen ticket')
        ->assertDontSee('Open a new ticket')
        ->assertDontSee('This ticket is closed');
})->with(['support/tickets', 'support-tickets', 'tickets']);

it('keeps refusing a direct reopen from the studio, whatever is sent', function (string $address, array $body): void {
    [, $ticket] = studioTicket()->call($this, 'closed');
    $url = 'http://app.atelier.test/'.$address.'/'.$ticket->public_id;

    $this->patchJson($url, array_replace(['state' => 'open', 'revision' => $ticket->revision], $body))
        ->assertConflict()
        ->assertJsonPath('message', 'Closed tickets cannot be reopened by workspace members. Open a new support ticket instead.');
    $this->postJson($url.'/reply', ['body' => 'one more thing', 'request_key' => (string) Str::uuid()])->assertConflict();

    $after = DB::table('support_tickets')->where('id', $ticket->id)->firstOrFail();
    expect($after->state)->toBe('closed')
        ->and((int) $after->revision)->toBe((int) $ticket->revision)
        ->and(DB::table('support_messages')->where('ticket_id', $ticket->id)->count())->toBe(1);
})->with(['support/tickets', 'support-tickets', 'tickets'])->with([
    'the current revision' => [[]],
    'an old revision' => [['revision' => 1]],
    'a future revision' => [['revision' => 99]],
]);

it('lets the studio start a new ticket after one was closed', function (): void {
    [$company, $ticket] = studioTicket()->call($this, 'closed');

    $this->post('http://app.atelier.test/support/tickets', ['request_key' => (string) Str::uuid(), 'subject' => 'Printer again', 'body' => 'Follow-up to the closed ticket'])->assertRedirect();

    expect(DB::table('support_tickets')->where('tenant_id', $company['tenant']->id)->where('state', 'open')->count())->toBe(1)
        ->and(DB::table('support_tickets')->where('id', $ticket->id)->value('state'))->toBe('closed');
});

it('keeps Reopen ticket for Platform Support, where it works', function (string $address): void {
    [, $ticket] = studioTicket()->call($this, 'closed');
    $this->planActor('support');
    $url = 'http://admin.atelier.test/'.$address.'/'.$ticket->public_id;

    $this->get($url)->assertOk()
        ->assertSee('Reopen ticket')
        ->assertSee('name="state" value="open"', false)
        ->assertDontSee('Open a new ticket');
    $this->patch($url, ['state' => 'open', 'revision' => $ticket->revision])->assertRedirect();

    expect(DB::table('support_tickets')->where('id', $ticket->id)->value('state'))->toBe('open');
})->with(['tickets', 'support-tickets']);

it('never shows another studio the closed ticket', function (string $address): void {
    [, $ticket] = studioTicket()->call($this, 'closed');
    $other = $this->entitlementFixture(false);
    $this->signIntoPanel($other['user']);

    $this->get('http://app.atelier.test/'.$address.'/'.$ticket->public_id)->assertNotFound();
    $this->patchJson('http://app.atelier.test/'.$address.'/'.$ticket->public_id, ['state' => 'open', 'revision' => $ticket->revision])->assertNotFound();
})->with(['support/tickets', 'support-tickets', 'tickets']);
