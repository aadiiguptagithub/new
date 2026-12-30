<?php

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

// A signed link from a mail (team invitation, e-mail verification) that is too old, or that the mail program cut short,
// was answered with the framework's "Invalid signature." The page now says in plain words what happened and what to do.

const DEAD_LINK_MESSAGE = 'This link has expired or is incomplete, so it cannot be used. Ask for a new link and open that one.';

function deadLinkInvitee(array $company, User $user, string $status = 'invited'): array
{
    $publicId = (string) Str::ulid();
    DB::table('memberships')->insert([
        'public_id' => $publicId, 'tenant_id' => $company['tenant']->id, 'user_id' => $user->id,
        'role' => 'sales', 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return ['user' => $user, 'membership' => $publicId];
}

function deadLinkUrl(string $route, array $parameters, string $how): string
{
    URL::forceRootUrl('http://app.atelier.test');
    $good = URL::temporarySignedRoute($route, now()->addDay(), $parameters);

    return match ($how) {
        'good' => $good,
        'expired' => URL::temporarySignedRoute($route, now()->subMinute(), $parameters),
        'signature changed' => preg_replace('/signature=[0-9a-f]{4}/', 'signature=0000', $good),
        'signature cut short' => substr($good, 0, -20),
        'signature missing' => preg_replace('/[?&]signature=[0-9a-f]+/', '', $good),
        'expiry pushed forward' => preg_replace('/expires=\d+/', 'expires='.now()->addYear()->timestamp, $good),
        default => throw new InvalidArgumentException('Unknown link state: '.$how),
    };
}

test('a dead team invitation link is explained in plain words', function (string $how) {
    // the invited person already uses a studio of their own and is invited to a second one
    $invitee = deadLinkInvitee($this->entitlementFixture(false), $this->entitlementFixture(false)['user']);
    $this->signIntoPanel($invitee['user']);

    $this->get(deadLinkUrl('workspace.team.invitations.accept', ['membership' => $invitee['membership']], $how))
        ->assertForbidden()
        ->assertSee(DEAD_LINK_MESSAGE)
        ->assertDontSee('Invalid signature');
    expect(DB::table('memberships')->where('public_id', $invitee['membership'])->value('status'))->toBe('invited');
})->with(['expired', 'signature changed', 'signature cut short', 'signature missing', 'expiry pushed forward']);

test('a dead invitation link cannot be used to accept either', function (string $how) {
    // the invited person already uses a studio of their own and is invited to a second one
    $invitee = deadLinkInvitee($this->entitlementFixture(false), $this->entitlementFixture(false)['user']);
    $this->signIntoPanel($invitee['user']);

    $this->post(deadLinkUrl('workspace.team.invitations.accept.store', ['membership' => $invitee['membership']], $how))
        ->assertForbidden()
        ->assertSee(DEAD_LINK_MESSAGE);
    expect(DB::table('memberships')->where('public_id', $invitee['membership'])->value('status'))->toBe('invited');
})->with(['expired', 'signature changed', 'signature missing']);

test('a good invitation link still opens the accept page', function () {
    // the invited person already uses a studio of their own and is invited to a second one
    $invitee = deadLinkInvitee($this->entitlementFixture(false), $this->entitlementFixture(false)['user']);
    $this->signIntoPanel($invitee['user']);

    $this->get(deadLinkUrl('workspace.team.invitations.accept', ['membership' => $invitee['membership']], 'good'))
        ->assertOk()
        ->assertDontSee(DEAD_LINK_MESSAGE);
});

test('a dead e-mail verification link is explained in plain words', function (string $how) {
    $company = $this->entitlementFixture(false);
    $this->signIntoPanel($company['user']);
    $parameters = ['publicId' => $company['user']->public_id, 'hash' => sha1($company['user']->getEmailForVerification())];

    $this->get(deadLinkUrl('workspace.verification.verify', $parameters, $how))
        ->assertForbidden()
        ->assertSee(DEAD_LINK_MESSAGE)
        ->assertDontSee('Invalid signature');
})->with(['expired', 'signature changed', 'signature cut short', 'signature missing']);

test('other refusals keep their own sentence', function () {
    $company = $this->entitlementFixture(false);
    $this->signIntoPanel($company['user']);
    $parameters = ['publicId' => $company['user']->public_id, 'hash' => sha1($company['user']->getEmailForVerification())];

    // a good link for an address that is already verified
    $this->get(deadLinkUrl('workspace.verification.verify', $parameters, 'good'))
        ->assertForbidden()
        ->assertSee('This verification link has already been used.')
        ->assertDontSee(DEAD_LINK_MESSAGE);

    // someone else's invitation is not found, not "expired"
    $other = deadLinkInvitee($this->entitlementFixture(false), User::factory()->create());
    $this->get(deadLinkUrl('workspace.team.invitations.accept', ['membership' => $other['membership']], 'good'))
        ->assertNotFound()
        ->assertDontSee(DEAD_LINK_MESSAGE);
});

// The mail link keeps working after it was used (it then opens the workspace). The page used to go on saying
// "You have been invited ... Confirm below to activate access", as if the invitation had not been accepted yet.

test('the invitation page says what is true for the person: accept it, or already accepted', function (string $status, string $role, string $roleName) {
    $invitee = deadLinkInvitee($this->entitlementFixture(false), $this->entitlementFixture(false)['user'], $status);
    DB::table('memberships')->where('public_id', $invitee['membership'])->update(['role' => $role]);
    $this->signIntoPanel($invitee['user']);

    $page = $this->get(deadLinkUrl('workspace.team.invitations.accept', ['membership' => $invitee['membership']], 'good'))
        ->assertOk()
        ->assertSee($roleName);

    if ($status === 'invited') {
        $page->assertSee('You have been invited as')->assertSee('Accept &amp; open workspace', false)
            ->assertDontSee('You already accepted this invitation');
    } else {
        $page->assertSee('You already accepted this invitation')->assertSee('Open workspace')
            ->assertDontSee('You have been invited as')->assertDontSee('Confirm below to activate access');
    }
})->with([
    'invited sales' => ['invited', 'sales', 'Sales Co-worker'],
    'invited BOQ lead' => ['invited', 'boq_lead', 'BOQ Lead'],
    'invited viewer' => ['invited', 'viewer', 'Viewer'],
    'joined sales' => ['active', 'sales', 'Sales Co-worker'],
    'joined BOQ lead' => ['active', 'boq_lead', 'BOQ Lead'],
    'joined site visitor lead' => ['active', 'site_visitor_lead', 'Site Visitor Lead'],
]);

test('pressing the button accepts once and only opens the workspace afterwards', function (string $status) {
    $invitee = deadLinkInvitee($this->entitlementFixture(false), $this->entitlementFixture(false)['user'], $status);
    $this->signIntoPanel($invitee['user']);
    $link = deadLinkUrl('workspace.team.invitations.accept.store', ['membership' => $invitee['membership']], 'good');

    $this->post($link)->assertRedirect();
    $this->post($link)->assertRedirect();
    expect(DB::table('memberships')->where('public_id', $invitee['membership'])->value('status'))->toBe('active');
})->with(['invited', 'active']);

test('an invitation that was withdrawn is not offered at all', function (string $status) {
    $invitee = deadLinkInvitee($this->entitlementFixture(false), $this->entitlementFixture(false)['user'], $status);
    $this->signIntoPanel($invitee['user']);

    $this->get(deadLinkUrl('workspace.team.invitations.accept', ['membership' => $invitee['membership']], 'good'))
        ->assertNotFound();
})->with(['suspended', 'revoked']);
