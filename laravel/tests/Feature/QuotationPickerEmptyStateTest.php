<?php

// The Quotations page with no lead to pick: only a member who works on leads is offered "Add new lead".
// The BOQ team has no Leads page (the button used to take a BOQ Maker without a lead to a 403).

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('the empty Quotations page offers "Add new lead" only to a member who can add one', function (string $who, bool $adds) {
    $studio = Desk::studio($this);

    Desk::as($this, $studio, $who);
    $page = (string) $this->get(Desk::APP.'/quotations')->assertOk()->assertSee('No leads available yet')->getContent();

    expect(str_contains($page, 'Add new lead'))->toBe($adds)
        ->and(str_contains($page, '/leads?create=1'))->toBe($adds)
        ->and(str_contains($page, 'once its BOQ work reaches you from the BOQ desk'))->toBe(! $adds);
    // What is offered opens; what is not offered stays closed to the BOQ team.
    $this->followingRedirects()->get(Desk::APP.'/leads?create=1')->assertStatus($adds ? 200 : 403);
})->with([
    'Owner' => ['owner', true],
    'Manager' => ['mona', true],
    'the BOQ Lead' => ['bela', false],
    'a BOQ Maker' => ['esha', false],
    'the read-only viewer' => ['vera', false],
]);

test('a BOQ Maker without a lead keeps the empty page while the Maker of the lead gets the picker', function () {
    [$studio, $lead] = Desk::quoted($this, 'sent');

    Desk::as($this, $studio, 'ekta');
    $this->get(Desk::APP.'/quotations')->assertOk()->assertSee('No leads available yet')->assertDontSee('Add new lead')->assertDontSee($lead->name);

    Desk::as($this, $studio, 'esha');
    $this->get(Desk::APP.'/quotations?lead=none')->assertOk()->assertSee($lead->name)->assertDontSee('No leads available yet')->assertDontSee('Add new lead');
});

test('members without the Quotations page do not get it at all', function (string $who) {
    $studio = Desk::studio($this);

    Desk::as($this, $studio, $who);
    $this->get(Desk::APP.'/quotations')->assertForbidden();
})->with(['Sales' => ['sara'], 'a Site Visitor' => ['vik'], 'the Site Visitor Lead' => ['lila']]);

test('a search that finds nothing keeps its own message and never offers "Add new lead"', function (string $who) {
    $studio = Desk::studio($this);

    Desk::as($this, $studio, $who);
    $this->get(Desk::APP.'/quotations?q=nobody-by-this-name')->assertOk()->assertSee('No leads match your search')->assertDontSee('Add new lead');
})->with(['Owner' => ['owner'], 'a BOQ Maker' => ['esha']]);
