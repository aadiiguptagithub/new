<?php

// The saved BOQ version page shows the version note (or, without a note, the BOQ name) as it was typed.
// It used to print it escaped twice: "Client's change & more" read "Client&#039;s change &amp; more".
// Every case is a note or a name a studio really types; markup stays text and never runs.

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const SAVED_VERSION_APP = 'http://app.atelier.test';

/** Saves a version of a one-line BOQ of a lead with the given name and returns [studio, the address of that version's page]. */
function savedVersionPage(mixed $test, string $leadName, ?string $note): array
{
    $studio = Desk::studio($test);
    $boq = Desk::boq($studio, Desk::lead($studio, $leadName));
    Desk::as($test, $studio, 'owner');
    $saved = $test->postJson(SAVED_VERSION_APP.'/boqs/'.$boq['scope'].'/snapshot',
        ['request_key' => (string) Str::uuid(), 'revision' => $boq['revision']] + ($note === null ? [] : ['reason' => $note]))->assertOk()->json();

    return [$studio, SAVED_VERSION_APP.'/boqs/'.$boq['scope'].'/versions/'.$saved['version']];
}

it('shows the version note as it was typed', function (string $note) {
    [, $page] = savedVersionPage($this, 'Note Client', $note);

    $response = $this->get($page)->assertOk()->assertSee(e($note), false);
    if (e($note) !== $note) {
        // Escaped once, so the browser shows the note; never raw, never escaped twice.
        $response->assertDontSee(e(e($note)), false)->assertDontSee('<p>'.$note, false);
    }
})->with([
    'plain words' => ['Initial room-wise costing'],
    'an apostrophe' => ["Client's change after the site visit"],
    'an ampersand' => ['Kitchen & wardrobe rates revised'],
    'quotation marks' => ['Changed to "premium" laminate'],
    'less-than and greater-than' => ['Budget < 5 lakh, area > 900 sqft'],
    'markup' => ['Revised <b>rates</b> <script>alert(1)</script>'],
    'Hindi and an emoji' => ['रसोई की दरें बदलीं 🙂'],
    'all of them at once' => ["R&D's \"final\" <draft>"],
]);

it('shows the BOQ name as it is when the version has no note', function (string $leadName) {
    [, $page] = savedVersionPage($this, $leadName, null);
    $name = $leadName.' BOQ';

    $response = $this->get($page)->assertOk()->assertSee(e($name), false);
    if (e($name) !== $name) {
        $response->assertDontSee(e(e($name)), false);
    }
})->with([
    'a plain name' => ['Asha Verma'],
    'a name with an apostrophe' => ["D'Souza Residence"],
    'a name with an ampersand' => ['Mehta & Sons'],
    'a name with brackets' => ['Kapoor <3BHK>'],
]);

it('keeps the saved version page read-only for a viewer, with the same text', function (string $note) {
    [$studio, $page] = savedVersionPage($this, 'Viewer Client', $note);
    Desk::as($this, $studio, 'vera');

    $this->get($page)->assertOk()->assertSee(e($note), false)->assertDontSee(e(e($note)), false);
})->with(["Client's change & more", 'Budget < 5 lakh']);
