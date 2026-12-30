<?php

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Notifications\AccountInvitation;
use App\Domain\Tenancy\Actions\ManageCompanies;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Notifications\WorkspacePinIssued;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function pinOf(int $tenant): string
{
    return app(WorkspaceDeviceToken::class)->ensureTenantToken($tenant)['token'];
}

function pinMember(Tenant $tenant, string $role = 'sales', string $status = 'active'): User
{
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => $role, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);

    return $user;
}

function newCompany(array $extra = []): array
{
    return $extra + ['request_key' => (string) Str::uuid(), 'name' => 'Pin Mail Studio', 'slug' => 'pin-mail-'.Str::lower((string) Str::ulid()),
        'contact_name' => 'Studio Owner', 'contact_email' => 'owner-'.Str::lower(Str::random(12)).'@example.test'];
}

/** @return list<string> the addresses the PIN was mailed to */
function pinRecipients(int $tenant, ?bool $changed = null): array
{
    $emails = [];
    foreach (Notification::sentNotifications()[AnonymousNotifiable::class] ?? [] as $byClass) {
        foreach ($byClass[WorkspacePinIssued::class] ?? [] as $sent) {
            if ($sent['notification']->tenantId === $tenant && ($changed === null || $sent['notification']->changed === $changed)) {
                $emails[] = $sent['notifiable']->routes['mail'];
            }
        }
    }
    sort($emails);

    return $emails;
}

/** @return list<Email> */
function mailsTo(string $email): array
{
    return Mail::mailer('array')->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->filter(fn ($message) => $message->getTo()[0]->getAddress() === $email)->values()->all();
}

test('a company created with an owner password has its PIN emailed to the owner, who can then sign in', function () {
    Notification::fake();
    $this->withCredentials();
    $this->signIntoPanel(PlatformUser::factory()->create(['role' => 'owner', 'password' => 'acceptance-test-passphrase']));
    $payload = newCompany(['owner_password' => 'DirectOwner#Pass2026!', 'admin_password' => 'acceptance-test-passphrase']);

    $this->followingRedirects()->post('http://admin.atelier.test/companies', $payload)->assertOk()->assertSee('The workspace PIN is being emailed to the owner');
    // A repeated submit of the same form does not send a second email.
    $this->post('http://admin.atelier.test/companies', $payload)->assertRedirect();

    $tenant = Tenant::where('slug', $payload['slug'])->firstOrFail();
    expect(pinRecipients($tenant->id))->toBe([$payload['contact_email']]);
    Notification::assertSentOnDemand(WorkspacePinIssued::class, function (WorkspacePinIssued $notification, array $channels, object $owner) use ($tenant): bool {
        $mail = $notification->toMail($owner);
        expect($mail->subject)->toBe('Your workspace PIN for Pin Mail Studio')
            ->and((string) $mail->render())->toContain(pinOf($tenant->id))->toContain(route('workspace.login'));

        return true;
    });

    $login = $this->post('http://app.atelier.test/login', ['email' => $payload['contact_email'], 'password' => $payload['owner_password']])->assertRedirect('/login/workspace-token');
    $this->withCookie('atelier_workspace_session', $login->getCookie('atelier_workspace_session')->getValue())
        ->post('http://app.atelier.test/login/workspace-token', ['workspace_token' => pinOf($tenant->id)])->assertRedirect('/');
});

test('an invited owner gets the PIN inside the invitation, always the current one', function () {
    Notification::fake();
    $actor = PlatformUser::factory()->create(['role' => 'owner']);
    $payload = newCompany();
    app(ManageCompanies::class)->create($actor, $payload);
    $tenant = Tenant::where('slug', $payload['slug'])->firstOrFail();

    expect(pinRecipients($tenant->id))->toBe([]);
    $body = function (): string {
        $html = '';
        Notification::assertSentOnDemand(AccountInvitation::class, function (AccountInvitation $notification, array $channels, object $owner) use (&$html): bool {
            $html = (string) $notification->toMail($owner)->render();

            return true;
        });

        return $html;
    };
    $first = pinOf($tenant->id);
    expect($body())->toContain('Your workspace PIN is '.$first);

    // Changing the PIN before the invitation is accepted also reaches the invited owner.
    expect(app(ManageCompanies::class)->rotatePin($actor, $tenant->public_id, false))->toBe(1);
    expect(pinRecipients($tenant->id, changed: true))->toBe([$payload['contact_email']])
        ->and($body())->toContain('Your workspace PIN is '.pinOf($tenant->id))->not->toContain('Your workspace PIN is '.$first);
});

test('the queued PIN email never stores the PIN', function () {
    $actor = PlatformUser::factory()->create(['role' => 'owner']);
    $payload = newCompany(['owner_password' => 'DirectOwner#Pass2026!']);
    $notification = new WorkspacePinIssued(1);
    expect($notification)->toBeInstanceOf(ShouldBeEncrypted::class);

    app(ManageCompanies::class)->create($actor, $payload);
    $tenant = Tenant::where('slug', $payload['slug'])->firstOrFail();
    expect(serialize(new WorkspacePinIssued($tenant->id)))->not->toContain('"'.pinOf($tenant->id).'"');
    expect(DB::table('jobs')->where('queue', 'notifications')->where('payload', 'like', '%WorkspacePinIssued%')->exists())->toBeTrue();
});

test('website sign-up emails the PIN to the new owner', function () {
    Notification::fake();
    $email = 'signup-'.Str::lower(Str::random(12)).'@example.com';
    $this->post(route('workspace.register.store'), ['name' => 'Aarav Mehta', 'company_name' => 'Mehta Interiors', 'email' => $email,
        'password' => 'StrongPass#2026!', 'password_confirmation' => 'StrongPass#2026!'])->assertRedirect();

    $tenant = (int) DB::table('tenants')->where('contact_email', $email)->value('id');
    expect(pinRecipients($tenant))->toBe([$email]);
});

test('adding a co-worker emails them the PIN without their password', function () {
    $this->withCredentials();
    ['user' => $owner, 'tenant' => $tenant] = $this->entitlementFixture(false);
    $this->signIntoPanel($owner);
    $email = 'coworker-'.Str::lower(Str::random(12)).'@example.test';

    $this->followingRedirects()->post('http://app.atelier.test/team/members', ['name' => 'New Sales', 'email' => $email, 'role_choice' => 'sales', 'initial_password' => 'Coworker#Pass2026!'])
        ->assertOk()->assertSee('Co-worker added and activated. They can sign in with the password you set. The workspace PIN was emailed to them.');
    $mails = mailsTo($email);
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->getHtmlBody())->toContain(pinOf($tenant->id))->not->toContain('Coworker#Pass2026!');

    // Changing the role of someone who is already in does not send it again; letting them back in does.
    $this->postJson('http://app.atelier.test/team/members', ['name' => 'New Sales', 'email' => $email, 'role_choice' => 'manager'])
        ->assertCreated()->assertJsonPath('pin_email_sent', null);
    expect(mailsTo($email))->toHaveCount(1);
    DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', User::where('normalized_email', $email)->value('id'))->update(['status' => 'suspended']);
    $this->postJson('http://app.atelier.test/team/members', ['name' => 'New Sales', 'email' => $email, 'role_choice' => 'sales'])
        ->assertCreated()->assertJsonPath('pin_email_sent', true);
    expect(mailsTo($email))->toHaveCount(2);
});

test('someone who already uses another workspace gets the PIN in the invitation email', function () {
    $this->withCredentials();
    ['user' => $owner, 'tenant' => $tenant] = $this->entitlementFixture(false);
    $person = $this->entitlementFixture(false)['user'];
    $this->signIntoPanel($owner);

    $this->postJson('http://app.atelier.test/team/members', ['name' => 'Known', 'email' => $person->email, 'role_choice' => 'sales'])
        ->assertCreated()->assertJsonPath('pending_invitation', true)->assertJsonPath('pin_email_sent', null);
    $mails = mailsTo($person->email);
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->getTextBody())->toContain('enter '.pinOf($tenant->id).'.')->toContain('/team/invitations/');
});

test('the owner is told when the PIN email could not be sent', function () {
    $this->withCredentials();
    ['user' => $owner] = $this->entitlementFixture(false);
    $this->signIntoPanel($owner);
    config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]]);
    Mail::forgetMailers();

    $this->followingRedirects()->post('http://app.atelier.test/team/members', ['name' => 'New Sales', 'email' => 'nomail-'.Str::lower(Str::random(12)).'@example.test', 'role_choice' => 'sales', 'initial_password' => 'Coworker#Pass2026!'])
        ->assertOk()->assertSee('The workspace PIN email could not be sent, so give them the PIN shown on this page.');
});

test('the SaaS Admin sees the PIN after confirming, emails it again and changes it', function () {
    Notification::fake();
    $this->withCredentials();
    ['actor' => $actor, 'tenant' => $tenant, 'user' => $owner] = $this->entitlementFixture(false);
    $sales = pinMember($tenant);
    $suspended = pinMember($tenant, status: 'suspended');
    $pin = pinOf($tenant->id);
    $this->signIntoPanel($actor);
    $company = 'http://admin.atelier.test/companies/'.$tenant->public_id;

    $this->get($company.'?tab=access&reveal=1')->assertOk()->assertSee('Workspace PIN')->assertDontSee('<code class="token-code">'.$pin.'</code>', false);
    $this->getJson($company)->assertOk()->assertJsonMissingPath('workspacePin');
    $this->post($company.'/reveal-access')->assertRedirect();
    $this->get($company.'?tab=access&reveal=1')->assertOk()->assertSee('<code class="token-code">'.$pin.'</code>', false);

    $this->post($company.'/workspace-pin/email')->assertRedirect();
    expect(pinRecipients($tenant->id, changed: false))->toBe([$owner->email]);

    $this->followingRedirects()->post($company.'/workspace-pin')->assertOk()->assertSee('Workspace PIN changed. The new PIN is being emailed to 2 people.');
    $fresh = pinOf($tenant->id);
    $everyone = [$owner->email, $sales->email];
    sort($everyone);
    expect($fresh)->not->toBe($pin)
        ->and(pinRecipients($tenant->id, changed: true))->toBe($everyone)->not->toContain($suspended->email);
    $this->get($company.'?tab=access&reveal=1')->assertOk()->assertSee('<code class="token-code">'.$fresh.'</code>', false);

    $audit = DB::table('platform_audit_events')->where('tenant_id', $tenant->id)->where('action', 'like', 'company.workspace-pin.%')->pluck('changes', 'action');
    expect($audit->keys()->sort()->values()->all())->toBe(['company.workspace-pin.changed', 'company.workspace-pin.emailed'])
        ->and($audit->implode(' '))->not->toContain($pin)->not->toContain($fresh)->not->toContain('@');
});

test('only a SaaS Admin with company access may email or change a PIN, and not for a suspended company', function () {
    Notification::fake();
    $this->withCredentials();
    ['tenant' => $tenant] = $this->entitlementFixture(false);
    $pin = pinOf($tenant->id);
    $company = 'http://admin.atelier.test/companies/'.$tenant->public_id;

    $this->postJson($company.'/workspace-pin')->assertUnauthorized();
    foreach (['support', 'finance', 'operations'] as $role) {
        $this->signIntoPanel(PlatformUser::factory()->create(['role' => $role, 'password' => 'acceptance-test-passphrase']));
        $this->postJson($company.'/workspace-pin')->assertForbidden();
        $this->postJson($company.'/workspace-pin/email')->assertForbidden();
        $this->post('http://admin.atelier.test/logout');
        app('auth')->forgetGuards();
    }

    $this->signIntoPanel(PlatformUser::factory()->create(['role' => 'owner', 'password' => 'acceptance-test-passphrase']));
    $tenant->forceFill(['status' => 'suspended'])->save();
    $this->postJson($company.'/workspace-pin')->assertConflict();
    $this->postJson($company.'/workspace-pin/email')->assertConflict();
    expect(pinOf($tenant->id))->toBe($pin)->and(pinRecipients($tenant->id))->toBe([])
        ->and((new WorkspacePinIssued($tenant->id))->shouldSend(new AnonymousNotifiable, 'mail'))->toBeFalse();
});

test('a studio name cannot put a link into the PIN email', function () {
    $tenant = Tenant::create(['name' => 'Win http://evil.test/x <b>now</b>', 'slug' => 'pin-'.Str::ulid()]);
    $mail = (new WorkspacePinIssued($tenant->id))->toMail(new AnonymousNotifiable);
    expect($mail->subject)->not->toContain('evil.test')->and((string) $mail->render())->not->toContain('evil.test');
});
