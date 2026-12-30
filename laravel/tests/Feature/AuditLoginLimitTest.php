<?php

// The limit on wrong passwords, in the workspace and in SaaS Admin.
//  1. Sign-in attempts are counted on the account whose password is tried, whether the sender is signed out or signed in
//     to another account. Password-reset requests are counted the same way.
//  2. The count of one account never blocks another account, and the owner's own browser is still let through.
//  3. Pages that ask a signed-in person for their own password count on that person, whatever else the request carries.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Identity\Actions\KnownDevice;
use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Models\PlatformUser;
use App\Http\Middleware\RequireRecentConfirmation;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

// A browser sends its cookies with every request, the JSON ones too.
beforeEach(fn () => $this->withCredentials());

const AUDIT_LOGIN_HOSTS = ['workspace' => 'http://app.atelier.test', 'SaaS Admin' => 'http://admin.atelier.test'];
const AUDIT_LOGIN_PASSWORD = 'acceptance-test-passphrase';
// Wrong passwords one account may receive in 15 minutes, and reset requests.
const AUDIT_LOGIN_ACCOUNT_LIMIT = 30;
const AUDIT_LOGIN_RESET_LIMIT = 18;

/** An account that can sign in to the panel: a studio Owner, or a SaaS Admin owner. */
function auditLoginAccount(TestCase $test, string $panel): Account
{
    return $panel === 'workspace'
        ? (fn () => $this->entitlementFixture())->call($test)['user']
        : PlatformUser::factory()->create(['role' => 'owner', 'password' => AUDIT_LOGIN_PASSWORD]);
}

/** The next requests come from someone signed in to this account. */
function auditLoginSignedInAs(TestCase $test, Account $account): void
{
    (fn () => $this->signIntoPanel($account))->call($test);
}

/** The next requests come from a browser that is signed in to nothing. */
function auditLoginSignedOut(TestCase $test): void
{
    (fn () => $this->defaultCookies = [])->call($test);
    app('auth')->forgetGuards();
}

/** One sign-in attempt, each from its own address unless one is given. */
function auditLoginAttempt(TestCase $test, string $panel, string $email, string $password = 'a-wrong-guess', ?string $address = null): TestResponse
{
    static $next = 0;
    $address ??= '198.51.'.intdiv(++$next, 250).'.'.($next % 250 + 1);

    return $test->withServerVariables(['REMOTE_ADDR' => $address])
        ->postJson(AUDIT_LOGIN_HOSTS[$panel].'/login', ['email' => $email, 'password' => $password]);
}

/** Wrong passwords for one account, sent by the given sender ('nobody' or a signed-in account). */
function auditLoginGuesses(TestCase $test, string $panel, string $email, int $count, ?Account $sender): void
{
    $sender === null ? auditLoginSignedOut($test) : auditLoginSignedInAs($test, $sender);
    for ($n = 1; $n <= $count; $n++) {
        auditLoginAttempt($test, $panel, $email)->assertStatus(422);
    }
}

/**
 * The counters a request is held against.
 *
 * @return list<string>
 */
function auditLoginCounters(string $operation, string $panel, array $input, ?Account $signedIn = null): array
{
    $request = Request::create(AUDIT_LOGIN_HOSTS[$panel].'/'.$operation, 'POST', $input);
    $request->setUserResolver(fn () => $signedIn);

    return array_map(fn (Limit $limit): string => (string) $limit->key, RateLimiter::limiter($operation)($request));
}

/** Every case once for the workspace and once for SaaS Admin. */
function auditLoginOnEachPanel(array $cases): array
{
    $matrix = [];
    foreach (array_keys(AUDIT_LOGIN_HOSTS) as $panel) {
        foreach ($cases as $name => $case) {
            $matrix[$panel.' · '.$name] = [$panel, ...$case];
        }
    }

    return $matrix;
}

// ── Rule 1: the count follows the account that is being tried ───────────────────────────────────────────────────────

it('blocks further guesses on an account once its limit is reached, whoever sends them', function (string $panel, string $first, string $then) {
    $target = auditLoginAccount($this, $panel);
    $other = auditLoginAccount($this, $panel);
    $sender = fn (string $who): ?Account => $who === 'signed in to another account' ? $other : null;

    auditLoginGuesses($this, $panel, $target->email, AUDIT_LOGIN_ACCOUNT_LIMIT, $sender($first));

    $sender($then) === null ? auditLoginSignedOut($this) : auditLoginSignedInAs($this, $other);
    auditLoginAttempt($this, $panel, $target->email)->assertStatus(429);
    // Even the right password is refused while the account is blocked.
    auditLoginAttempt($this, $panel, $target->email, AUDIT_LOGIN_PASSWORD)->assertStatus(429);
})->with(auditLoginOnEachPanel([
    // name => [who sends the first 30 guesses, who sends the next one]
    'signed-out guesses, then a signed-out sender' => ['signed out', 'signed out'],
    'signed-out guesses, then someone signed in to another account' => ['signed out', 'signed in to another account'],
    'guesses by someone signed in to another account, then a signed-out sender' => ['signed in to another account', 'signed out'],
    'guesses by someone signed in to another account, who keeps going' => ['signed in to another account', 'signed in to another account'],
]));

it('adds up guesses sent by signed-out and signed-in senders on the same account', function (string $panel, int $signedOut, int $signedIn) {
    $target = auditLoginAccount($this, $panel);
    $other = auditLoginAccount($this, $panel);

    auditLoginGuesses($this, $panel, $target->email, $signedOut, null);
    auditLoginGuesses($this, $panel, $target->email, $signedIn, $other);

    auditLoginAttempt($this, $panel, $target->email)->assertStatus(429);
})->with(auditLoginOnEachPanel([
    // name => [guesses while signed out, guesses while signed in to another account]
    'half and half' => [15, 15],
    'one signed out, the rest signed in' => [1, 29],
    'all but one signed out' => [29, 1],
]));

it('counts five guesses a minute from one address on the account tried, not on the sender', function (string $panel, bool $signedIn) {
    $target = auditLoginAccount($this, $panel);
    $other = auditLoginAccount($this, $panel);
    $third = auditLoginAccount($this, $panel);
    $signedIn ? auditLoginSignedInAs($this, $other) : auditLoginSignedOut($this);

    for ($n = 1; $n <= 5; $n++) {
        auditLoginAttempt($this, $panel, $target->email, address: '203.0.113.9')->assertStatus(422);
    }

    auditLoginAttempt($this, $panel, $target->email, address: '203.0.113.9')->assertStatus(429);
    // The same sender and address may still try a different account.
    auditLoginAttempt($this, $panel, $third->email, address: '203.0.113.9')->assertStatus(422);
})->with(auditLoginOnEachPanel([
    'signed-out sender' => [false],
    'sender signed in to another account' => [true],
]));

it('counts every spelling of an email on the same account', function (string $panel, string $spelling, bool $signedIn) {
    $target = auditLoginAccount($this, $panel);
    $other = auditLoginAccount($this, $panel);
    $typed = match ($spelling) {
        'capitals' => Str::upper($target->email),
        'spaces around it' => '  '.$target->email.' ',
        'mixed capitals' => Str::ucfirst($target->email),
    };

    expect(auditLoginCounters('login', $panel, ['email' => $typed], $signedIn ? $other : null))
        ->toBe(auditLoginCounters('login', $panel, ['email' => $target->email]));
})->with(auditLoginOnEachPanel([
    'capitals, signed out' => ['capitals', false],
    'capitals, signed in to another account' => ['capitals', true],
    'spaces around it, signed out' => ['spaces around it', false],
    'spaces around it, signed in to another account' => ['spaces around it', true],
    'mixed capitals, signed in to another account' => ['mixed capitals', true],
]));

it('counts sign-in and password reset on the account named in the request', function (string $panel, string $operation) {
    $target = auditLoginAccount($this, $panel);
    $other = auditLoginAccount($this, $panel);
    $signedOut = auditLoginCounters($operation, $panel, ['email' => $target->email]);

    expect($signedOut)->toHaveCount(3)
        ->and(auditLoginCounters($operation, $panel, ['email' => $target->email], $other))->toBe($signedOut)
        ->and(auditLoginCounters($operation, $panel, ['email' => $target->email], $target))->toBe($signedOut)
        // A different account has its own counters, apart from the one for the address.
        ->and(array_intersect(auditLoginCounters($operation, $panel, ['email' => $other->email], $other), $signedOut))->toBe([1 => $signedOut[1]]);
})->with(auditLoginOnEachPanel([
    'sign-in' => ['login'],
    'password reset' => ['reset'],
]));

it('holds password-reset requests against the account they name, whoever sends them', function (string $panel, string $first, string $then) {
    $target = auditLoginAccount($this, $panel);
    $other = auditLoginAccount($this, $panel);
    $request = function (int $n) use ($panel, $target): TestResponse {
        return $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$n])
            ->postJson(AUDIT_LOGIN_HOSTS[$panel].'/forgot-password', ['email' => $target->email]);
    };

    $first === 'signed out' ? auditLoginSignedOut($this) : auditLoginSignedInAs($this, $other);
    for ($n = 1; $n <= AUDIT_LOGIN_RESET_LIMIT; $n++) {
        expect($request($n)->status())->not->toBe(429);
    }

    $then === 'signed out' ? auditLoginSignedOut($this) : auditLoginSignedInAs($this, $other);
    $request(AUDIT_LOGIN_RESET_LIMIT + 1)->assertStatus(429);
})->with(auditLoginOnEachPanel([
    // name => [who sends the first 18 requests, who sends the next one]
    'signed-out requests, then someone signed in to another account' => ['signed out', 'signed in to another account'],
    'requests by someone signed in to another account, then a signed-out sender' => ['signed in to another account', 'signed out'],
    'signed-out requests only' => ['signed out', 'signed out'],
]));

// ── Rule 2: other accounts and the owner's own browser are not caught by it ─────────────────────────────────────────

it('leaves every other account free to sign in while one account is blocked', function (string $panel, bool $signedIn) {
    $target = auditLoginAccount($this, $panel);
    $other = auditLoginAccount($this, $panel);
    $third = auditLoginAccount($this, $panel);
    auditLoginGuesses($this, $panel, $target->email, AUDIT_LOGIN_ACCOUNT_LIMIT, $signedIn ? $other : null);
    auditLoginAttempt($this, $panel, $target->email)->assertStatus(429);

    // The sender's own account, and a third one, were not counted.
    auditLoginAttempt($this, $panel, $third->email)->assertStatus(422);
    auditLoginSignedOut($this);
    auditLoginAttempt($this, $panel, $other->email, AUDIT_LOGIN_PASSWORD)->assertRedirect();
    auditLoginSignedOut($this);
    auditLoginAttempt($this, $panel, $third->email, AUDIT_LOGIN_PASSWORD)->assertRedirect();
})->with(auditLoginOnEachPanel([
    'guesses sent signed out' => [false],
    'guesses sent while signed in to another account' => [true],
]));

it('still lets the owner in from a browser that has signed in to the account before', function (string $panel, string $browser, int $status) {
    $target = auditLoginAccount($this, $panel);
    $other = auditLoginAccount($this, $panel);
    auditLoginGuesses($this, $panel, $target->email, AUDIT_LOGIN_ACCOUNT_LIMIT, null);

    $remembered = match ($browser) {
        'the owner\'s own browser' => $target,
        'a browser that knows another account' => $other,
        default => null,
    };
    if ($remembered !== null) {
        $name = KnownDevice::cookieName($remembered->panel());
        app(KnownDevice::class)->remember($remembered->panel(), $remembered);
        $this->withCookie($name, Cookie::queued($name)->getValue());
    }
    if ($browser === 'a browser signed in to another account') {
        auditLoginSignedInAs($this, $other);
    }

    auditLoginAttempt($this, $panel, $target->email, AUDIT_LOGIN_PASSWORD)->assertStatus($status);
})->with(auditLoginOnEachPanel([
    // name => [browser, answer to the right password after 30 wrong ones from elsewhere]
    'the owner\'s own browser is let in' => ['the owner\'s own browser', 302],
    'a browser that knows another account is blocked' => ['a browser that knows another account', 429],
    'a browser signed in to another account is blocked' => ['a browser signed in to another account', 429],
    'an unknown browser is blocked' => ['an unknown browser', 429],
]));

// ── Rule 3: asking a signed-in person for their own password ────────────────────────────────────────────────────────

it('counts own-password checks on the signed-in account, whatever email the request carries', function (string $panel, string $operation) {
    $account = auditLoginAccount($this, $panel);
    $other = auditLoginAccount($this, $panel);
    $plain = auditLoginCounters($operation, $panel, [], $account);

    expect($plain)->toHaveCount(3)
        ->and(auditLoginCounters($operation, $panel, ['email' => $other->email], $account))->toBe($plain)
        ->and(auditLoginCounters($operation, $panel, ['email' => 'made-up-'.Str::random(6).'@example.test'], $account))->toBe($plain)
        ->and(auditLoginCounters($operation, $panel, ['email' => ['an', 'array']], $account))->toBe($plain)
        // Another signed-in account has its own counters, apart from the one for the address.
        ->and(array_intersect(auditLoginCounters($operation, $panel, [], $other), $plain))->toBe([1 => $plain[1]]);
})->with(auditLoginOnEachPanel([
    'password confirmation' => ['confirm-access'],
    'email verification' => ['verification'],
    'sign-in code' => ['otp'],
    'sign-in code resend' => ['otp-resend'],
]));

it('signs a person out after ten wrong entries of their own password and counts nobody else', function (string $panel, string $page) {
    $studio = $this->entitlementFixture();
    $account = $panel === 'workspace' ? $studio['user'] : $studio['actor'];
    $colleague = auditLoginAccount($this, $panel);
    $host = AUDIT_LOGIN_HOSTS[$panel];
    $member = DB::table('memberships')->where('user_id', $studio['user']->id)->value('public_id');
    [$url, $field] = match ($page) {
        'confirm access' => [$host.'/confirm-access', 'password'],
        'send credentials' => [$host.'/team/members/'.$member.'/send-credentials', 'admin_password'],
        'reveal company access' => [$host.'/companies/'.$studio['tenant']->public_id.'/reveal-access', 'admin_password'],
    };
    // Each wrong entry comes from a new address and names somebody else's email.
    $wrong = fn (int $n): TestResponse => $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$n])
        ->post($url, [$field => 'wrong-'.$n, 'email' => $n % 2 === 0 ? $colleague->email : 'someone-'.$n.'@example.test']);
    $misses = fn (Account $who): int => (int) RateLimiter::attempts(RequireRecentConfirmation::lockKey($who->panel(), (string) $who->getAuthIdentifier()));
    $signedIn = fn (): bool => ! str_ends_with((string) $this->get($host.'/')->headers->get('Location'), '/login');
    $events = fn (string $action): int => DB::table('security_events')->where('actor_id', $account->id)->where('action', $action)->count();
    auditLoginSignedInAs($this, $account);

    for ($n = 1; $n <= 9; $n++) {
        expect($wrong($n)->status())->toBe(302);
    }
    expect($misses($account))->toBe(9)
        ->and($misses($colleague))->toBe(0)
        ->and($events('password.confirm.failed'))->toBe(9)
        ->and($events('password.confirm.lockout'))->toBe(0)
        ->and($signedIn())->toBeTrue();

    expect($wrong(10)->status())->toBeIn([302, 429]);
    expect($events('password.confirm.lockout'))->toBe(1)
        ->and($misses($colleague))->toBe(0)
        ->and($signedIn())->toBeFalse();
})->with([
    // panel, page that asks for the password
    'SaaS Admin · confirm access page' => ['SaaS Admin', 'confirm access'],
    'SaaS Admin · password box on a protected action' => ['SaaS Admin', 'reveal company access'],
    'workspace · password box on a protected action' => ['workspace', 'send credentials'],
]);
