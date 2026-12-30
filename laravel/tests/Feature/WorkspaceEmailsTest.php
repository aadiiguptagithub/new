<?php

// Every email of the workspace, for every role: it reaches that person, it looks like their studio, and what it
// asks for works. Who works for several studios, or for none yet, is written to in the look of the SaaS.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\WorkspaceRoles;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const STUDIO_LOOK = ['Kapoor Design Studio', '#047857', '#022c22', 'Sent with Atelier BOQ'];

beforeEach(function (): void {
    config(['queue.default' => 'sync', 'mail.default' => 'array']);
    $this->withCredentials();
    $this->withoutMiddleware(ThrottleRequests::class);
});

/** The owner is signed in to a studio with the Emerald theme. */
function mailStudio(TestCase $test): object
{
    $fixture = (fn () => $this->entitlementFixture())->call($test);
    DB::table('tenants')->where('id', $fixture['tenant']->id)->update(['name' => 'Kapoor Design Studio', 'ui_theme' => 'emerald']);
    (fn () => $this->signIntoPanel($fixture['user']))->call($test);

    return (object) ['id' => (int) $fixture['tenant']->id, 'owner' => $fixture['user'], 'pin' => app(WorkspaceDeviceToken::class)->ensureTenantToken($fixture['tenant']->id)['token']];
}

/** Saves settings of SaaS Admin on top of what is there. */
function saveSaas(string $section, array $values): void
{
    app(PlatformSettings::class)->change($section, fn (array $saved): array => $values + $saved);
}

/** @return array<string, Email> what went to one address, by subject */
function workspaceMails(string $email): array
{
    return Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($sent) => $sent->getOriginalMessage())
        ->filter(fn (Email $mail): bool => $mail->getTo()[0]->getAddress() === $email)->keyBy(fn (Email $mail): string => (string) $mail->getSubject())->all();
}

/** The address behind the button of an email. */
function mailButton(Email $mail): string
{
    preg_match('/<a href="([^"]+)"/', (string) $mail->getHtmlBody(), $link);

    return html_entity_decode($link[1] ?? '');
}

function expectLook(Email $mail, array $look = STUDIO_LOOK): void
{
    foreach ($look as $part) {
        expect($mail->getHtmlBody())->toContain($part);
    }
    expect($mail->getHtmlBody())->not->toContain('#c2410c')->not->toContain('data:image')->not->toContain('<script')
        ->and(trim((string) $mail->getTextBody()))->not->toBe('');
}

/** @return array<string, array{0: string}> */
function everyRole(): array
{
    return array_combine(array_keys(WorkspaceRoles::BUILTIN_ROLES), array_map(fn (string $role): array => [$role], array_keys(WorkspaceRoles::BUILTIN_ROLES)));
}

it('mails a new co-worker the password link, the address check and the PIN, and they get in', function (string $role): void {
    $studio = mailStudio($this);
    $email = $role.'-new@example.test';
    $this->post(Desk::APP.'/team/members', ['name' => 'Ravi Kumar', 'email' => $email, 'role_choice' => $role])->assertSessionHasNoErrors()->assertRedirect();
    $mails = workspaceMails($email);

    expect(array_keys($mails))->toEqualCanonicalizing(['Set your password for Kapoor Design Studio', 'Verify your Atelier BOQ email', 'Your workspace PIN for Kapoor Design Studio']);
    array_walk($mails, fn (Email $mail) => expectLook($mail));
    $first = $mails['Set your password for Kapoor Design Studio'];
    expect($first->getHtmlBody())->toContain('Ravi Kumar', $email, 'Set password')->not->toContain('reset was requested')
        ->and($mails['Your workspace PIN for Kapoor Design Studio']->getTextBody())->toContain($studio->pin);

    // The links of the mails do what they say, and the new password and the PIN open the workspace.
    $this->flushSession();
    $this->app['auth']->forgetGuards();
    $link = mailButton($first);
    $this->get($link)->assertOk();
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
    $this->post(Desk::APP.'/reset-password', ['token' => basename((string) parse_url($link, PHP_URL_PATH)), 'email' => $query['email'], 'password' => 'Ravi-first-pass-26!', 'password_confirmation' => 'Ravi-first-pass-26!'])->assertSessionHasNoErrors()->assertRedirect();
    $login = $this->post(Desk::APP.'/login', ['email' => $email, 'password' => 'Ravi-first-pass-26!'])->assertSessionHasNoErrors()->assertRedirect();
    expect($login->headers->get('Location'))->not->toEndWith('/login');
})->with(everyRole());

it('mails the login details to a co-worker', function (string $role): void {
    $studio = mailStudio($this);
    $member = Desk::member($studio->id, $role, 'Asha Rao');
    $this->post(Desk::APP.'/team/members/'.$member->public_id.'/send-credentials', ['new_password' => 'Fresh-pass-2026!', 'admin_password' => 'acceptance-test-passphrase'])->assertSessionHasNoErrors()->assertRedirect();
    $mail = workspaceMails($member->user->email)['Your login credentials for Kapoor Design Studio'];

    expectLook($mail);
    expect($mail->getHtmlBody())->toContain('Asha Rao', 'Fresh-pass-2026!', $studio->pin)->and(mailButton($mail))->toBe(route('workspace.login'));
    // Nobody sets the password of an Owner.
})->with(array_diff_key(everyRole(), ['owner' => 1]));

it('mails a forgotten password and the sign-in code', function (string $role): void {
    $studio = mailStudio($this);
    $user = Desk::member($studio->id, $role, 'Asha Rao')->user;
    saveSaas('captcha', ['require_workspace_email_otp' => true]);
    $this->flushSession();
    $this->app['auth']->forgetGuards();

    $this->post(Desk::APP.'/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors()->assertRedirect();
    $reset = workspaceMails($user->email)['Reset your Atelier BOQ password'];
    expectLook($reset);
    $this->get(mailButton($reset))->assertOk();

    $this->post(Desk::APP.'/login', ['email' => $user->email, 'password' => 'acceptance-test-passphrase'])->assertSessionHasNoErrors()->assertRedirect();
    $code = workspaceMails($user->email)['Sign-in verification · Your verification code'];
    expectLook($code);
    expect(preg_match('/^\s*(\d{6})\s*$/m', (string) $code->getTextBody()))->toBe(1);
})->with(everyRole());

it('mails an invitation to somebody who already works for another studio, in the look of the one that invites', function (string $role): void {
    $studio = mailStudio($this);
    $known = User::factory()->create(['name' => 'Known Person']);
    $this->post(Desk::APP.'/team/members', ['name' => 'Known Person', 'email' => $known->email, 'role_choice' => $role])->assertSessionHasNoErrors()->assertRedirect();
    $mails = workspaceMails($known->email);

    expect(array_keys($mails))->toBe(['Workspace invitation · Kapoor Design Studio']);
    $mail = reset($mails);
    expectLook($mail);
    expect($mail->getTextBody())->toContain($studio->pin)->and(mailButton($mail))->toContain('/team/invitations/');
})->with(['sales' => ['sales'], 'estimator' => ['estimator'], 'site_visitor' => ['site_visitor']]);

it('mails a new lead to the co-worker it is given to', function (): void {
    $studio = mailStudio($this);
    $sara = Desk::member($studio->id, 'sales', 'Sara Sales');
    $lead = Desk::inStudio(['tenant' => $studio->id], fn (): object => app(LeadDirectory::class)->record(['name' => 'Meera http://evil.example/x', 'source' => 'manual', 'phone' => '+919812345678'], 'manual:'.Str::uuid(), $studio->owner->id));
    // A distribution rule says whether its leads are mailed.
    foreach ([false, true] as $wanted) {
        app(LeadDistributor::class)->notifyAssignedMember($studio->id, DB::table('leads')->where('id', $lead->id)->first(), ['send_email' => $wanted, 'assignee_id' => $sara->id, 'rule_name' => 'Meta leads']);
    }
    $mails = array_filter(workspaceMails($sara->user->email), fn (string $subject): bool => str_contains($subject, 'Meera'), ARRAY_FILTER_USE_KEY);

    expect($mails)->toHaveCount(1);
    $mail = reset($mails);
    expectLook($mail);
    expect(mailButton($mail))->toContain('/leads/')->and($mail->getHtmlBody())->not->toContain('href="http://evil.example');
});

it('writes in the look of the SaaS to somebody without exactly one studio', function (int $studios, string $status, bool $studioLook): void {
    saveSaas('branding', ['brand_theme' => 'lagoon']);
    $user = User::factory()->create();
    foreach (range(1, max(1, $studios)) as $number) {
        $tenant = (fn () => $this->entitlementFixture())->call($this)['tenant'];
        DB::table('tenants')->where('id', $tenant->id)->update(['name' => 'Kapoor Design Studio', 'ui_theme' => 'emerald']);
        $studios > 0 && DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => 'sales', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }
    $this->post(Desk::APP.'/forgot-password', ['email' => $user->email])->assertRedirect();

    expectLook(workspaceMails($user->email)['Reset your Atelier BOQ password'], $studioLook ? STUDIO_LOOK : ['Atelier BOQ', '#0f766e', '#0b3b3a']);
})->with(['one studio' => [1, 'active', true], 'two studios' => [2, 'active', false], 'none' => [0, 'active', false], 'left the studio' => [1, 'revoked', false]]);
