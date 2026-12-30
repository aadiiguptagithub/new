<?php

use App\Domain\Billing\ManualSubscriptionPayments;
use App\Domain\Billing\SaasInvoicePdf;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Entitlements\PlanExtras;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\PlanStates;

/*
 * What a company meets when its plan or trial ends: its invoices, the way back to Free, the line on every page,
 * a refusal the staff can read, and the leads a month of a plan without "Unlimited leads".
 */
uses(DatabaseTransactions::class, PlanStates::class);

const PLAN_END = 'http://app.atelier.test';

beforeEach(function () {
    $this->withCredentials();
    $this->withoutMiddleware(ThrottleRequests::class);
    ['actor' => $this->admin, 'tenant' => $tenant, 'user' => $this->owner, 'plan' => $this->plan] = $this->entitlementFixture();
    $this->tenantId = (int) $tenant->id;
    $this->company = $tenant;
    $this->free = $this->planOnSale('Free Starter', 0);
    $this->sellOnly($this->free, $this->plan);
});

/** One payment taken and approved, so one invoice exists. */
function planEndInvoice(object $admin, object $tenant): object
{
    $id = (string) Str::ulid();
    $payments = app(ManualSubscriptionPayments::class);
    $payments->record($admin, $id, $tenant->public_id, 'cash', (string) Str::uuid(), null, null, null);
    DB::table('platform_users')->where('id', '<>', $admin->id)->update(['status' => 'suspended']);
    $payments->review($admin, $id, true);

    return DB::table('saas_invoices')->where('tenant_id', $tenant->id)->sole();
}

function planEndLead(int $tenantId, ?int $actor, string $name, ?string $phone = null): object
{
    app(TenantContext::class)->set($tenantId);
    try {
        return app(LeadDirectory::class)->record(['name' => $name, 'source' => $actor === null ? 'facebook' : 'manual', 'phone' => $phone ?? '+9198'.random_int(10000000, 99999999)],
            'plan-end:'.Str::uuid(), $actor, deduplicate: true);
    } finally {
        app(TenantContext::class)->clear();
    }
}

// ---------------------------------------------------------------- P6 invoices

test('P6 a company sees and downloads its own invoices, and nobody else gets them', function () {
    $this->mock(SaasInvoicePdf::class)->shouldReceive('renderBytes')->andReturn('%PDF-1.7 invoice');
    $this->signIntoPanel($this->owner);
    $this->get(PLAN_END.'/billing')->assertOk()->assertDontSee('One invoice for every payment');

    $invoice = planEndInvoice($this->admin, $this->company);
    $pdf = PLAN_END.'/billing/invoices/'.$invoice->number.'/pdf';
    $this->get(PLAN_END.'/billing')->assertOk()->assertSee('One invoice for every payment')->assertSee($pdf, false)->assertSee('₹100');
    expect($this->get($pdf)->assertOk()->assertHeader('Content-Type', 'application/pdf')->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($this->get($pdf.'?download=1')->assertOk()->headers->get('Content-Disposition'))->toStartWith('attachment');
    $this->get(PLAN_END.'/billing/invoices/ABQ-MN-'.Str::upper((string) Str::ulid()).'/pdf')->assertNotFound();

    DB::table('saas_invoices')->where('id', $invoice->id)->update(['cancelled_at' => now(), 'cancelled_by' => $this->admin->id, 'cancel_reason' => 'Wrong plan']);
    $this->get(PLAN_END.'/billing')->assertOk()->assertSee('Cancelled');

    foreach (['manager', 'estimator', 'boq_lead', 'sales', 'viewer', 'site_visitor'] as $role) {
        $this->signIntoPanel($this->teamMember($this->tenantId, $role)->user);
        expect($this->get($pdf)->getStatusCode())->toBe(403, $role);
    }
    ['user' => $stranger] = $this->entitlementFixture();
    $this->signIntoPanel($stranger);
    $this->get($pdf)->assertNotFound();
    $this->get(PLAN_END.'/billing')->assertOk()->assertDontSee($invoice->number);
});

// ---------------------------------------------------------------- P7 back to Free

test('P7 a company can go back to Free once nothing paid is running', function (string $state, ?string $refusal) {
    $before = $this->planState($this->tenantId, $state);
    $kept = planEndLead($this->tenantId, null, 'Kept Lead');
    $this->signIntoPanel($this->owner);
    $page = $this->get(PLAN_END.'/billing')->assertOk();

    if ($refusal !== null) {
        $page->assertDontSee('id="switch-to-free"', false);
        expect($this->postJson(PLAN_END.'/billing/switch-to-free')->assertConflict()->json('message'))->toContain($refusal);
        expect((array) $this->subscriptionOf($this->tenantId))->toBe((array) $before);

        return;
    }
    $page->assertSee('id="switch-to-free"', false)->assertSee('Switch to Free Starter');
    $this->post(PLAN_END.'/billing/switch-to-free')->assertRedirect(PLAN_END.'/billing');
    $after = $this->subscriptionOf($this->tenantId);
    expect([$after->status, (int) $after->plan_id, $after->cycle])->toBe(['active', (int) $this->free->id, 'monthly'])
        ->and(now()->diffInDays($after->ends_at))->toBeGreaterThan(26.0)->toBeLessThan(32.0)
        ->and(DB::table('leads')->where('id', $kept->id)->exists())->toBeTrue()
        ->and(DB::table('saas_email_outbox')->where('tenant_id', $this->tenantId)->where('template', 'plan-changed')->count())->toBe(1);

    // Working again, and a second click has nothing left to do.
    $this->postJson(PLAN_END.'/api/v1/leads', ['name' => 'After the switch', 'phone' => '+919800000001', 'source' => 'manual', 'request_key' => (string) Str::uuid()])->assertCreated();
    expect($this->postJson(PLAN_END.'/billing/switch-to-free')->assertConflict()->json('message'))->toContain('already on a free plan');
})->with([
    'trial running' => ['trial', null],
    'trial over today' => ['trial over', null],
    'trial over long ago' => ['trial over long ago', null],
    'paid period running' => ['paid', 'Your plan runs until'],
    'extra days' => ['extra days', null],
    'paid period over' => ['paid, over', null],
    'over long ago' => ['over long ago', null],
    'on hold' => ['on hold', 'on hold'],
]);

test('P7 a payment on its way, or no free plan on sale, stops the switch', function (string $case, string $refusal) {
    $row = $this->planState($this->tenantId, 'over long ago');
    match ($case) {
        'bank transfer' => app(ManualSubscriptionPayments::class)->record($this->admin, (string) Str::ulid(), $this->company->public_id, 'cash', (string) Str::uuid(), null, null, null),
        'online order' => DB::table('billing_orders')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $this->tenantId, 'plan_version_id' => $row->plan_version_id,
            'request_key_hash' => hash('sha256', 'one'), 'cycle' => 'monthly', 'amount_minor' => 10000, 'currency' => 'INR', 'provider_account' => hash('sha256', 'account'), 'provider_mode' => 'test',
            'provider_order_id' => 'order_openFixture', 'status' => 'ready', 'created_at' => now(), 'updated_at' => now(), 'upgrade_from_subscription_id' => $row->id, 'upgrade_from_version_id' => $row->plan_version_id, 'upgrade_from_revision' => $row->revision]),
        'automatic payment' => DB::table('billing_mandates')->insert(['tenant_id' => $this->tenantId, 'subscription_id' => $row->id, 'plan_version_id' => $row->plan_version_id,
            'provider_account' => hash('sha256', 'account'), 'provider_subscription_id' => 'sub_fixture', 'provider_plan_id' => 'plan_fixture', 'state' => 'active', 'cycle' => 'monthly', 'currency' => 'INR', 'amount_minor' => 10000]),
        'free plan archived' => $this->sellOnly($this->plan),
        'free plan hidden' => PlanExtras::hide((int) $this->free->id, true),
    };
    $this->signIntoPanel($this->owner);
    $this->get(PLAN_END.'/billing')->assertOk()->assertDontSee('id="switch-to-free"', false);
    expect($this->postJson(PLAN_END.'/billing/switch-to-free')->assertConflict()->json('message'))->toContain($refusal);
    expect($this->subscriptionOf($this->tenantId)->status)->toBe('expired');
})->with([
    'a payment waits for its check' => ['bank transfer', 'being verified'],
    'an online order is open' => ['online order', 'online payment is still open'],
    'automatic payment is on' => ['automatic payment', 'Automatic payment is still on'],
    'the free plan was archived' => ['free plan archived', 'no free plan'],
    'the free plan is hidden' => ['free plan hidden', 'no free plan'],
]);

test('P7 only the owner can switch, and the over-limit part is told before', function () {
    $this->planState($this->tenantId, 'over long ago');
    foreach (['manager', 'estimator', 'boq_lead', 'sales', 'viewer', 'site_visitor', 'site_visitor_lead'] as $role) {
        $this->signIntoPanel($this->teamMember($this->tenantId, $role)->user);
        expect($this->postJson(PLAN_END.'/billing/switch-to-free')->getStatusCode())->toBe(403, $role);
    }
    expect($this->subscriptionOf($this->tenantId)->status)->toBe('expired');

    $this->signIntoPanel($this->owner);
    $this->get(PLAN_END.'/billing')->assertOk()->assertSee('Right now the team has 8 people and this plan allows 3');
    $this->post(PLAN_END.'/billing/switch-to-free')->assertRedirect();
    expect(DB::table('memberships')->where('tenant_id', $this->tenantId)->where('status', 'active')->count())->toBe(8);
});

test('P7 after going back to Free the company can buy a paid plan online again', function (string $state) {
    Http::preventStrayRequests();
    config(['billing.razorpay_test_checkout' => true]);
    DB::table('platform_settings')->updateOrInsert(['section' => 'gateway'], ['revision' => 1, 'sealed_value' => Crypt::encryptString(json_encode([
        'gateway_mode' => 'test', 'key_id' => 'rzp_test_localFixture', 'gateway_secret' => 'payment-fixture-only', 'gateway_account_id' => 'acc_localFixture', 'webhook_secret' => 'webhook-fixture-only',
    ], JSON_THROW_ON_ERROR)), 'updated_at' => now()]);
    Http::fake([
        'https://api.razorpay.com/v1/orders' => fn (Request $request) => Http::response(['entity' => 'order', 'id' => 'order_testFixture', 'receipt' => $request['receipt'], 'amount' => 10000, 'currency' => 'INR', 'status' => 'created']),
        'https://api.razorpay.com/v1/payments/pay_localfixture' => Http::response(['entity' => 'payment', 'id' => 'pay_localfixture', 'order_id' => 'order_testFixture', 'amount' => 10000, 'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'amount_refunded' => 0]),
    ]);
    if ($state === 'paid before') {
        planEndInvoice($this->admin, $this->company);
        $this->travel(3)->months();
    } else {
        $this->planState($this->tenantId, $state);
    }
    $this->signIntoPanel($this->owner);
    $this->post(PLAN_END.'/billing/switch-to-free')->assertRedirect();
    expect($this->subscriptionOf($this->tenantId)->plan_id)->toEqual($this->free->id);

    $url = PLAN_END.'/api/v1/billing/orders';
    $order = $this->postJson($url, ['plan_version' => $this->plan->publishedVersion->public_id, 'cycle' => 'monthly', 'request_key' => (string) Str::uuid()])->assertOk()->json('data.id');
    $this->postJson($url.'/'.$order.'/verify', ['razorpay_order_id' => 'order_testFixture', 'razorpay_payment_id' => 'pay_localfixture',
        'razorpay_signature' => hash_hmac('sha256', 'order_testFixture|pay_localfixture', 'payment-fixture-only')])->assertOk()->assertJsonPath('data.status', 'settled');
    $after = $this->subscriptionOf($this->tenantId);
    expect([$after->status, (int) $after->plan_id])->toBe(['active', (int) $this->plan->id])
        ->and(now()->diffInDays($after->ends_at))->toBeGreaterThan(26.0)->toBeLessThan(32.0);
})->with(['never paid' => 'trial over long ago', 'paid before, ended since' => 'paid before']);

// ---------------------------------------------------------------- P8 the line on every page

test('P8 the end of the plan is said on every page to the people it concerns', function (string $state, ?string $owner, ?string $staff) {
    $this->planState($this->tenantId, $state);
    $people = ['owner' => [$this->owner, $owner]];
    foreach (['manager', 'sales', 'viewer', 'site_visitor'] as $role) {
        $people[$role] = [$this->teamMember($this->tenantId, $role)->user, $staff];
    }
    foreach ($people as $role => [$user, $line]) {
        $this->signIntoPanel($user);
        $page = $this->get(PLAN_END.'/settings/company-profile');
        $page = $page->getStatusCode() === 200 ? $page : $this->followingRedirects()->get(PLAN_END.'/');
        expect($page->getStatusCode())->toBe(200, $role);
        $html = html_entity_decode((string) $page->getContent());
        expect(str_contains($html, 'data-plan-notice'))->toBe($line !== null, $role.' sees the line');
        if ($line !== null) {
            expect($html)->toContain($line)->toContain($role === 'owner' ? 'Plan & Billing' : 'studio owner');
        }
    }
})->with([
    'trial running' => ['trial', null, null],
    'trial about to end' => ['trial, 2 days left', 'Your trial of Acceptance plan ends on', null],
    'trial over' => ['trial over', 'The Acceptance plan plan of this studio has ended', 'has ended'],
    'paid' => ['paid', null, null],
    'extra days' => ['extra days', 'Your Acceptance plan plan ended on', null],
    'paid, over' => ['paid, over', 'has ended', 'has ended'],
    'over long ago' => ['over long ago', 'has ended', 'has ended'],
    'on hold' => ['on hold', 'on hold', 'on hold'],
]);

test('P8 a free plan never shows the line', function () {
    $this->planState($this->tenantId, 'paid, over');
    DB::table('tenant_subscriptions')->where('tenant_id', $this->tenantId)->update(['plan_id' => $this->free->id, 'plan_version_id' => $this->free->published_version_id]);
    $this->signIntoPanel($this->owner);
    $this->get(PLAN_END.'/settings/company-profile')->assertOk()->assertDontSee('data-plan-notice', false);
});

test('P8 staff read why their work was not saved, the owner is taken to the plans', function (string $role) {
    $this->planState($this->tenantId, 'over long ago');
    $user = $role === 'owner' ? $this->owner : $this->teamMember($this->tenantId, $role)->user;
    $this->signIntoPanel($user);
    $answer = $this->from(PLAN_END.'/leads')->post(PLAN_END.'/leads', ['name' => 'Refused', 'phone' => '+919800000002', 'source' => 'manual', 'request_key' => (string) Str::uuid()]);
    $role === 'owner' ? $answer->assertRedirectContains('/billing') : $answer->assertRedirect(PLAN_END.'/leads');
    $this->get($answer->headers->get('Location'))->assertOk()->assertSee($role === 'owner' ? 'Your subscription has ended. Renew it in Plan & Billing to keep working on leads.'
        : 'The plan of this studio has ended, so this was not saved. Please ask the studio owner to renew it.');
    expect(DB::table('leads')->where('tenant_id', $this->tenantId)->count())->toBe(0);
})->with(['owner', 'manager', 'sales']);

// ---------------------------------------------------------------- P11 leads a month

test('P11 a plan with a number of leads stops only the leads people add', function (bool $unlimited, int $limit, int $already, bool $allowed) {
    DB::table('plan_versions')->where('id', $this->plan->published_version_id)->update(['unlimited_leads' => $unlimited]);
    PlanExtras::setLeadsPerMonth((int) $this->plan->published_version_id, $limit);
    // Last month's leads do not count.
    DB::table('leads')->where('id', planEndLead($this->tenantId, null, 'Old Lead')->id)->update(['created_at' => now()->subDays(40)]);
    foreach (range(1, max(1, $already)) as $number) {
        $already > 0 && planEndLead($this->tenantId, null, 'Came In '.$number);
    }
    $this->signIntoPanel($this->owner);
    $answer = $this->postJson(PLAN_END.'/api/v1/leads', ['name' => 'By hand', 'phone' => '+919800000003', 'source' => 'manual', 'request_key' => (string) Str::uuid()]);
    if ($allowed) {
        $answer->assertCreated();
    } else {
        expect($answer->assertForbidden()->json('message'))->toContain('Your plan allows '.$limit.' leads a month')->toContain('still saved');
    }
    $page = $this->get(PLAN_END.'/billing')->assertOk();
    $limit > 0 && ! $unlimited ? $page->assertSee('Leads this month') : $page->assertDontSee('Leads this month');

    // Meta, the website and WhatsApp have no person behind them: always saved.
    planEndLead($this->tenantId, null, 'From Meta');
    expect(DB::table('leads')->where('tenant_id', $this->tenantId)->where('name', 'From Meta')->count())->toBe(1);
})->with([
    'below the number' => [false, 3, 2, true],
    'at the number' => [false, 3, 3, false],
    'above it, because of Meta' => [false, 3, 5, false],
    'no number set' => [false, 0, 5, true],
    'unlimited leads on' => [true, 3, 5, true],
]);

test('P11 a returning phone number is no new lead, so the number does not stop it', function () {
    DB::table('plan_versions')->where('id', $this->plan->published_version_id)->update(['unlimited_leads' => false]);
    PlanExtras::setLeadsPerMonth((int) $this->plan->published_version_id, 1);
    planEndLead($this->tenantId, null, 'Known Person', '+919811122233');
    planEndLead($this->tenantId, (int) $this->owner->id, 'Known Person', '+919811122233');
    expect(DB::table('leads')->where('tenant_id', $this->tenantId)->count())->toBe(1);
});
