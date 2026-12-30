<?php

// Cancelling a checkout order that is still open, by hand and in the nightly clean-up.
//  1. An order that never received its Razorpay ID is looked up once more; whatever Razorpay answers, cancelling ends
//     with a clear result: cancelled, or refused with the reason. Never a server error.
//  2. An order Razorpay holds a payment for, or cannot confirm right now, is never cancelled.
//  3. Only the Owner of the company the order belongs to can cancel it.
//  4. The nightly clean-up closes every stale order it can; one it cannot close is skipped and the rest still close.
// Razorpay is never called for real: its answers are faked per order. Every rule is checked with several cases.

use App\Console\Commands\ExpireStaleBillingOrders;
use App\Infrastructure\Billing\RazorpayGateway;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const AUDIT_BILLING_APP = 'http://app.atelier.test';

beforeEach(function () {
    Http::preventStrayRequests();
    $this->withoutMiddleware(ThrottleRequests::class);
    config(['billing.razorpay_test_checkout' => true]);
    DB::table('platform_settings')->updateOrInsert(['section' => 'gateway'], [
        'revision' => 1, 'sealed_value' => Crypt::encryptString(json_encode([
            'gateway_mode' => 'test', 'key_id' => 'rzp_test_auditFixture', 'gateway_secret' => 'audit-fixture-only',
            'gateway_account_id' => 'acc_auditFixture', 'webhook_secret' => 'audit-webhook-fixture',
        ], JSON_THROW_ON_ERROR)), 'updated_at' => now(),
    ]);
    auditBillingRazorpay()->exchangeArray([]);
    Http::fake(['https://api.razorpay.com/v1/*' => fn (Request $request) => auditBillingRazorpayAnswer($request)]);
});

/**
 * What the faked Razorpay knows, keyed by our order's public ID:
 * ['knows' => yes|no|unreachable|two orders|other amount, 'id' => its order ID, 'payments' => none|failed|authorized|captured|error|unreachable].
 */
function auditBillingRazorpay(): ArrayObject
{
    static $book;

    return $book ??= new ArrayObject;
}

function auditBillingRazorpayAnswer(Request $request): mixed
{
    $book = auditBillingRazorpay()->getArrayCopy();
    $path = (string) parse_url($request->url(), PHP_URL_PATH);
    if (preg_match('#/orders/(order_[A-Za-z0-9]+)/payments\z#', $path, $found) === 1) {
        $entry = collect($book)->firstWhere('id', $found[1]) ?? [];

        return match ($entry['payments'] ?? 'none') {
            'unreachable' => Http::failedConnection(),
            'error' => Http::response(['error' => ['description' => 'Server error']], 500),
            'none' => Http::response(['items' => []]),
            default => Http::response(['items' => [['status' => $entry['payments']]]]),
        };
    }
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
    $receipt = (string) ($query['receipt'] ?? '');
    $entry = $book[Str::after($receipt, 'aboq_')] ?? ['knows' => 'no'];
    $order = ['entity' => 'order', 'id' => $entry['id'] ?? 'order_none', 'receipt' => $receipt, 'amount' => 99900, 'currency' => 'INR', 'status' => 'created'];

    return match ($entry['knows']) {
        'unreachable' => Http::failedConnection(),
        'no' => Http::response(['items' => []]),
        'two orders' => Http::response(['items' => [$order, ['id' => 'order_second'] + $order]]),
        'other amount' => Http::response(['items' => [['amount' => 100] + $order]]),
        default => Http::response(['items' => [$order]]),
    };
}

/**
 * A company on a trial plan with its Owner.
 *
 * @return array{tenant: int, version: int, owner: User}
 */
function auditBillingStudio(TestCase $test): array
{
    $fixture = (fn () => $this->entitlementFixture())->call($test);
    $tenant = (int) $fixture['tenant']->id;

    return ['tenant' => $tenant, 'owner' => $fixture['user'],
        'version' => (int) DB::table('tenant_subscriptions')->where('tenant_id', $tenant)->value('plan_version_id')];
}

/**
 * An open checkout order of the company, and what Razorpay knows about it.
 *
 * @param  array<string, mixed>  $columns
 * @param  array<string, string>  $razorpay
 */
function auditBillingOrder(array $studio, string $status, array $razorpay = [], array $columns = []): object
{
    $publicId = (string) Str::ulid();
    $providerId = 'order_'.Str::random(14);
    $id = DB::table('billing_orders')->insertGetId($columns + [
        'public_id' => $publicId, 'tenant_id' => $studio['tenant'], 'plan_version_id' => $studio['version'],
        'request_key_hash' => hash('sha256', (string) Str::uuid()), 'cycle' => 'monthly', 'amount_minor' => 99900, 'currency' => 'INR',
        'provider_account' => app(RazorpayGateway::class)->account()->fingerprint(), 'provider_mode' => 'test', 'status' => $status,
        // Only an order that reached Razorpay ("ready" and later) carries its ID.
        'provider_order_id' => in_array($status, ['creating', 'reconciling'], true) ? null : $providerId,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    auditBillingRazorpay()[$publicId] = $razorpay + ['knows' => 'yes', 'payments' => 'none', 'id' => $providerId];

    return (object) ['id' => $id, 'public_id' => $publicId, 'provider_id' => $providerId];
}

function auditBillingStatus(object $order): string
{
    return (string) DB::table('billing_orders')->where('id', $order->id)->value('status');
}

// ── Rule 1 and 2: cancelling by hand always ends with a clear result ────────────────────────────────────────────────

it('cancels an open order or refuses with the reason, whatever Razorpay answers', function (string $status, array $razorpay, int $http, string $ends, ?string $says, int $calls) {
    $studio = auditBillingStudio($this);
    $order = auditBillingOrder($studio, $status, $razorpay);
    $this->withCredentials();
    $this->signIntoPanel($studio['owner']);

    $response = $this->postJson(AUDIT_BILLING_APP.'/api/v1/billing/orders/'.$order->public_id.'/cancel')->assertStatus($http);

    expect(auditBillingStatus($order))->toBe($ends);
    $says === null ? $response->assertJsonPath('data.status', 'cancelled') : expect($response->json('message'))->toContain($says);
    Http::assertSentCount($calls);
})->with([
    // name => [order status, what Razorpay knows, response, status afterwards, message, Razorpay calls]
    'waiting for its Razorpay ID, Razorpay has the order unpaid' => ['reconciling', [], 200, 'cancelled', null, 2],
    'waiting for its Razorpay ID, Razorpay has only failed payments' => ['reconciling', ['payments' => 'failed'], 200, 'cancelled', null, 2],
    'waiting for its Razorpay ID, Razorpay has a captured payment' => ['reconciling', ['payments' => 'captured'], 409, 'ready', 'already has an authorized or captured payment', 2],
    'waiting for its Razorpay ID, Razorpay has an authorized payment' => ['reconciling', ['payments' => 'authorized'], 409, 'ready', 'already has an authorized or captured payment', 2],
    'waiting for its Razorpay ID, Razorpay fails on the payment check' => ['reconciling', ['payments' => 'error'], 409, 'ready', 'Could not verify payment status', 2],
    'waiting for its Razorpay ID, Razorpay drops the payment check' => ['reconciling', ['payments' => 'unreachable'], 409, 'ready', 'Could not verify payment status', 2],
    'waiting for its Razorpay ID, Razorpay never got the order' => ['reconciling', ['knows' => 'no'], 200, 'cancelled', null, 1],
    'waiting for its Razorpay ID, Razorpay cannot be reached' => ['reconciling', ['knows' => 'unreachable'], 200, 'cancelled', null, 1],
    'waiting for its Razorpay ID, Razorpay lists two orders' => ['reconciling', ['knows' => 'two orders'], 200, 'cancelled', null, 1],
    'waiting for its Razorpay ID, Razorpay lists another amount' => ['reconciling', ['knows' => 'other amount'], 200, 'cancelled', null, 1],
    'never sent to Razorpay' => ['creating', ['knows' => 'no'], 200, 'cancelled', null, 0],
    'ready and unpaid' => ['ready', [], 200, 'cancelled', null, 1],
    'ready with only failed payments' => ['ready', ['payments' => 'failed'], 200, 'cancelled', null, 1],
    'ready with a captured payment' => ['ready', ['payments' => 'captured'], 409, 'ready', 'already has an authorized or captured payment', 1],
    'ready with an authorized payment' => ['ready', ['payments' => 'authorized'], 409, 'ready', 'already has an authorized or captured payment', 1],
    'ready, Razorpay fails on the payment check' => ['ready', ['payments' => 'error'], 409, 'ready', 'Could not verify payment status', 1],
    'ready, Razorpay cannot be reached' => ['ready', ['payments' => 'unreachable'], 409, 'ready', 'Could not verify payment status', 1],
    'already settled' => ['settled', [], 409, 'settled', 'already has a recorded payment', 1],
    'already cancelled: stays cancelled' => ['cancelled', [], 200, 'cancelled', null, 1],
]);

it('keeps the Razorpay ID it found while cancelling', function (array $razorpay, string $ends) {
    $studio = auditBillingStudio($this);
    $order = auditBillingOrder($studio, 'reconciling', $razorpay);
    $this->withCredentials();
    $this->signIntoPanel($studio['owner']);

    $this->postJson(AUDIT_BILLING_APP.'/api/v1/billing/orders/'.$order->public_id.'/cancel');

    $stored = DB::table('billing_orders')->where('id', $order->id)->first(['status', 'provider_order_id']);
    expect([$stored->status, $stored->provider_order_id])->toBe([$ends, $order->provider_id]);
})->with([
    'unpaid: cancelled with the ID on record' => [[], 'cancelled'],
    'paid: left ready with the ID, so the payment can be confirmed' => [['payments' => 'captured'], 'ready'],
    'payment check failed: left ready with the ID, so it can be tried again' => [['payments' => 'error'], 'ready'],
]);

it('answers the billing page form the same way', function (string $status, array $razorpay, int $http, string $ends, ?string $says) {
    $studio = auditBillingStudio($this);
    $order = auditBillingOrder($studio, $status, $razorpay);
    $this->signIntoPanel($studio['owner']);

    $response = $this->post(AUDIT_BILLING_APP.'/billing/orders/'.$order->public_id.'/cancel')->assertStatus($http);

    expect(auditBillingStatus($order))->toBe($ends);
    if ($says === null) {
        $response->assertRedirect(AUDIT_BILLING_APP.'/billing');
        $response = $this->get(AUDIT_BILLING_APP.'/billing')->assertOk();
    }
    $response->assertSeeText($says ?? 'Pending checkout order cancelled. You can now choose a new plan or billing cycle.');
})->with([
    // name => [order status, what Razorpay knows, response, status afterwards, text on the page]
    'waiting for its Razorpay ID, Razorpay has the order unpaid' => ['reconciling', [], 302, 'cancelled', null],
    'waiting for its Razorpay ID, Razorpay never got the order' => ['reconciling', ['knows' => 'no'], 302, 'cancelled', null],
    'waiting for its Razorpay ID, Razorpay has a captured payment' => ['reconciling', ['payments' => 'captured'], 409, 'ready', 'already has an authorized or captured payment'],
    'waiting for its Razorpay ID, Razorpay fails on the payment check' => ['reconciling', ['payments' => 'error'], 409, 'ready', 'Could not verify payment status'],
    'ready and unpaid' => ['ready', [], 302, 'cancelled', null],
    'never sent to Razorpay' => ['creating', [], 302, 'cancelled', null],
]);

it('does not ask Razorpay about an order it cannot check there', function (string $why) {
    $studio = auditBillingStudio($this);
    $order = auditBillingOrder($studio, 'reconciling', [], $why === 'another payment account' ? ['provider_account' => hash('sha256', 'another-account')] : []);
    if ($why === 'online payments switched off') {
        config(['billing.razorpay_test_checkout' => false]);
    }
    $this->withCredentials();
    $this->signIntoPanel($studio['owner']);

    $this->postJson(AUDIT_BILLING_APP.'/api/v1/billing/orders/'.$order->public_id.'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');

    Http::assertNothingSent();
})->with(['another payment account', 'online payments switched off']);

// ── Rule 3: who may cancel ──────────────────────────────────────────────────────────────────────────────────────────

it('lets only the Owner of the company cancel its order', function (string $who, int $http, string $ends) {
    $studio = auditBillingStudio($this);
    $order = auditBillingOrder($studio, 'reconciling');
    $actor = match ($who) {
        'Owner' => $studio['owner'],
        'Owner of another company' => auditBillingStudio($this)['owner'],
        default => tap(User::factory()->create(['password' => 'acceptance-test-passphrase']), fn (User $user) => DB::table('memberships')->insert([
            'public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'user_id' => $user->id, 'role' => Str::lower($who), 'status' => 'active',
        ])),
    };
    $this->withCredentials();
    $this->signIntoPanel($actor);

    $this->postJson(AUDIT_BILLING_APP.'/api/v1/billing/orders/'.$order->public_id.'/cancel')->assertStatus($http);

    expect(auditBillingStatus($order))->toBe($ends);
})->with([
    // who, response, status afterwards
    'Owner' => ['Owner', 200, 'cancelled'],
    'Manager' => ['Manager', 403, 'reconciling'],
    'Sales' => ['Sales', 403, 'reconciling'],
    'Estimator' => ['Estimator', 403, 'reconciling'],
    'Owner of another company' => ['Owner of another company', 404, 'reconciling'],
]);

// ── Rule 4: the nightly clean-up ────────────────────────────────────────────────────────────────────────────────────

it('closes every stale order it can and skips the one it cannot', function (string $trouble, int $position, string $ends) {
    $old = ['created_at' => now()->subDays(ExpireStaleBillingOrders::STALE_AFTER_DAYS + 2)];
    $closable = [
        fn () => auditBillingOrder(auditBillingStudio($this), 'creating', [], $old),
        fn () => auditBillingOrder(auditBillingStudio($this), 'reconciling', [], $old),
        fn () => auditBillingOrder(auditBillingStudio($this), 'ready', [], $old),
        fn () => auditBillingOrder(auditBillingStudio($this), 'reconciling', ['knows' => 'no'], $old),
    ];
    $stuck = function () use ($trouble, $old): object {
        $studio = auditBillingStudio($this);
        if ($trouble === 'the company is suspended') {
            DB::table('tenants')->where('id', $studio['tenant'])->update(['status' => 'suspended']);
        }
        if ($trouble === 'Razorpay names an order ID that another order already has') {
            $taken = auditBillingOrder($studio, 'cancelled');

            return auditBillingOrder($studio, 'reconciling', ['id' => $taken->provider_id], $old);
        }

        return match ($trouble) {
            'Razorpay has a captured payment' => auditBillingOrder($studio, 'reconciling', ['payments' => 'captured'], $old),
            'Razorpay cannot confirm the payments' => auditBillingOrder($studio, 'ready', ['payments' => 'unreachable'], $old),
            default => auditBillingOrder($studio, 'creating', [], $old),
        };
    };
    // Orders are handled oldest first, so the place in this list is the place in the run.
    array_splice($closable, $position, 0, [$stuck]);
    $orders = array_map(fn (Closure $make): object => $make(), $closable);
    $fresh = auditBillingOrder(auditBillingStudio($this), 'ready', [], ['created_at' => now()->subDays(2)]);

    $this->artisan('billing:expire-orders')->expectsOutputToContain('Closed 4 unpaid checkout order(s).')->assertSuccessful();

    foreach ($orders as $index => $order) {
        expect(auditBillingStatus($order))->toBe($index === $position ? $ends : 'cancelled');
    }
    expect(auditBillingStatus($fresh))->toBe('ready');
})->with(function () {
    $cases = [];
    foreach ([
        // what is wrong with the one order => its status after the run
        'Razorpay names an order ID that another order already has' => 'reconciling',
        'Razorpay has a captured payment' => 'ready',
        'Razorpay cannot confirm the payments' => 'ready',
        'the company is suspended' => 'creating',
    ] as $trouble => $ends) {
        foreach (['first' => 0, 'in the middle' => 2, 'last' => 4] as $place => $position) {
            $cases[$trouble.' · '.$place.' in the run'] = [$trouble, $position, $ends];
        }
    }

    return $cases;
});

it('names the order that failed and still reports the run as done', function () {
    $studio = auditBillingStudio($this);
    $old = ['created_at' => now()->subDays(ExpireStaleBillingOrders::STALE_AFTER_DAYS + 2)];
    $taken = auditBillingOrder($studio, 'cancelled');
    $failing = auditBillingOrder($studio, 'reconciling', ['id' => $taken->provider_id], $old);
    $next = auditBillingOrder(auditBillingStudio($this), 'creating', [], $old);

    $this->artisan('billing:expire-orders')
        ->expectsOutputToContain('Order '.$failing->public_id.' could not be closed')
        ->expectsOutputToContain('Closed 1 unpaid checkout order(s).')
        ->expectsOutputToContain('1 order(s) could not be closed')
        ->assertSuccessful();

    expect(auditBillingStatus($failing))->toBe('reconciling')->and(auditBillingStatus($next))->toBe('cancelled');
});

it('reaches the orders behind any number of orders it has to leave open', function (int $leftOpen, int $closable) {
    $old = ['created_at' => now()->subDays(ExpireStaleBillingOrders::STALE_AFTER_DAYS + 2)];
    $suspended = auditBillingStudio($this);
    DB::table('tenants')->where('id', $suspended['tenant'])->update(['status' => 'suspended']);
    $waiting = array_map(fn () => auditBillingOrder($suspended, 'creating', [], $old), range(1, $leftOpen));
    $active = auditBillingStudio($this);
    $closed = array_map(fn () => auditBillingOrder($active, 'creating', [], $old), range(1, $closable));

    $this->artisan('billing:expire-orders')->expectsOutputToContain("Closed {$closable} unpaid checkout order(s).")->assertSuccessful();

    expect(array_unique(array_map(auditBillingStatus(...), $waiting)))->toBe(['creating'])
        ->and(array_unique(array_map(auditBillingStatus(...), $closed)))->toBe(['cancelled']);
})->with([
    // orders that must stay open, orders behind them that can be closed
    'a few' => [3, 2],
    'exactly one batch' => [50, 1],
    'more than one batch' => [55, 3],
]);

it('leaves alone every order that is not stale and open', function (string $status, int $ageInDays, string $ends) {
    $order = auditBillingOrder(auditBillingStudio($this), $status, [], ['created_at' => now()->subDays($ageInDays)]);

    $this->artisan('billing:expire-orders')->assertSuccessful();

    expect(auditBillingStatus($order))->toBe($ends);
})->with([
    // status, age in days, status after the run
    'ready, two days old' => ['ready', 2, 'ready'],
    'waiting for its ID, six days old' => ['reconciling', 6, 'reconciling'],
    'never sent, six days old' => ['creating', 6, 'creating'],
    'settled, a month old' => ['settled', 30, 'settled'],
    'ready, eight days old: closed' => ['ready', 8, 'cancelled'],
    'waiting for its ID, eight days old: closed' => ['reconciling', 8, 'cancelled'],
    'never sent, eight days old: closed' => ['creating', 8, 'cancelled'],
]);
