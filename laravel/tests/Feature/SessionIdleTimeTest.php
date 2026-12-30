<?php

// How long a sign-in lasts: SaaS Admin 1 hour without work and 8 hours in all, a workspace 3 hours without work and 24 hours in all.

use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** Signs in as the given person and answers the address of a page of their panel. */
function idleSignIn(TestCase $test, string $who): string
{
    if ($who === 'admin') {
        $admin = PlatformUser::factory()->create(['password' => 'acceptance-test-passphrase']);
        (fn () => $this->signIntoPanel($admin))->call($test);

        return 'http://admin.atelier.test/security';
    }
    Desk::as($test, Desk::studio($test), $who);

    return 'http://app.atelier.test/notifications';
}

test('without work a sign-in ends after its time, not before', function (string $who, int $minutes, bool $stillIn) {
    $page = idleSignIn($this, $who);
    $this->get($page)->assertOk();
    $this->travel($minutes)->minutes();
    $answer = $this->get($page);
    $stillIn ? $answer->assertOk() : $answer->assertRedirectContains('/login');
})->with([
    'SaaS Admin, 21 minutes' => ['admin', 21, true], 'SaaS Admin, 59 minutes' => ['admin', 59, true], 'SaaS Admin, 61 minutes' => ['admin', 61, false],
    'Owner, 61 minutes' => ['owner', 61, true], 'Owner, 179 minutes' => ['owner', 179, true], 'Owner, 181 minutes' => ['owner', 181, false],
    'Sales, 179 minutes' => ['sara', 179, true], 'Sales, 181 minutes' => ['sara', 181, false],
]);

test('work keeps a sign-in open until its longest time', function (string $who, int $step, int $times) {
    $page = idleSignIn($this, $who);
    $this->get($page)->assertOk();
    foreach (range(1, $times) as $visit) {
        $this->travel($step)->minutes();
        $this->get($page)->assertOk();
    }
    $this->travel($step)->minutes();
    $this->get($page)->assertRedirectContains('/login');
})->with([
    'SaaS Admin, 8 hours' => ['admin', 50, 9], 'Owner, 24 hours' => ['owner', 170, 8], 'Sales, 24 hours' => ['sara', 170, 8],
]);

test('the security page of SaaS Admin names the time that is in force', function () {
    $this->get(idleSignIn($this, 'admin'))->assertOk()->assertSee('Sessions expire after 60 minutes of inactivity or 8 hours from sign-in.');
});
