<?php

use App\Domain\Ai\AiCompanyControl;
use App\Domain\Billing\ManualSubscriptionPayments;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\PlanExtras;
use App\Domain\Entitlements\PlanUsage;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\WorkspacePlanCards;
use App\Domain\Tenancy\Actions\RegisterWorkspace;
use App\Domain\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PlanStates;

/*
 * What the SaaS Admin can do with plans: every limit is checked before a move, new prices reach old customers, an
 * archived plan comes back, a plan can be hidden, and one company can get days, limits or a price of its own.
 */
uses(DatabaseTransactions::class, PlanStates::class);

const PLAN_ADMIN = 'http://admin.atelier.test';
const PLAN_END_APP = 'http://app.atelier.test';

beforeEach(function () {
    $this->withCredentials();
    $this->withoutMiddleware(ThrottleRequests::class);
    ['actor' => $this->admin, 'tenant' => $this->company, 'user' => $this->owner, 'plan' => $this->plan] = $this->entitlementFixture();
    $this->tenantId = (int) $this->company->id;
    $this->free = $this->planOnSale('Free Starter', 0);
    $this->sellOnly($this->free, $this->plan);
    $this->signIntoPanel($this->admin);
});

/** @return array<string, mixed> */
function planAdminControls(int $revision, array $fields = []): array
{
    return $fields + ['request_key' => (string) Str::uuid(), 'revision' => $revision, 'admin_password' => 'acceptance-test-passphrase'];
}

/** @return array<string, mixed> prices and limits as the plan form sends them */
function planAdminTerms(array $fields = []): array
{
    return $fields + ['currency' => 'INR', 'monthly_price' => '100.00', 'annual_price' => '1000.00', 'seat_limit' => 3, 'project_limit' => 3, 'storage_limit_bytes' => 100];
}

// ---------------------------------------------------------------- P12 every limit counts

test('P12 a plan smaller than what is used is noticed for every limit', function (string $used, string $column, bool $zeroIsNoLimit, string $words) {
    $limits = ['seat_limit' => 5, 'project_limit' => 5, 'storage_limit_bytes' => 5 * 1048576, 'boq_limit' => 5, 'quotation_limit' => 5, 'widget_limit' => 5,
        'whatsapp_qr_limit' => 5, 'whatsapp_api_limit' => 5, 'personal_whatsapp' => true, 'whatsapp_business_api' => true];
    $unit = $used === 'storage' ? 1048576 : 1;
    $beyond = fn (int $count, array $change = []): ?string => PlanUsage::beyond([$used => $count * $unit], (object) ($change + $limits));

    expect($beyond(0))->toBeNull()
        ->and($beyond(5))->toBeNull()
        ->and($beyond(6))->toContain($words)->toContain('this plan allows 5')
        ->and($beyond(6, [$column => 0]))->{$zeroIsNoLimit ? 'toBeNull' : 'toContain'}(...($zeroIsNoLimit ? [] : [$words]));
})->with([
    'people' => ['seats', 'seat_limit', false, 'the team has 6 people'],
    'projects' => ['projects', 'project_limit', false, '6 confirmed projects'],
    'files' => ['storage', 'storage_limit_bytes', false, 'the files take 6 MB'],
    'BOQs' => ['boqs', 'boq_limit', true, '6 BOQs'],
    'quotations' => ['quotations', 'quotation_limit', true, '6 quotations'],
    'lead forms' => ['forms', 'widget_limit', true, '6 lead forms'],
    'personal WhatsApp numbers' => ['qr', 'whatsapp_qr_limit', true, '6 personal WhatsApp numbers'],
    'WhatsApp API numbers' => ['official', 'whatsapp_api_limit', true, '6 WhatsApp API numbers'],
]);

test('P12 several limits are told in one sentence, and a plan without WhatsApp ignores the numbers', function () {
    $small = (object) ['seat_limit' => 1, 'project_limit' => 0, 'storage_limit_bytes' => 10, 'whatsapp_qr_limit' => 1, 'personal_whatsapp' => false];
    expect(PlanUsage::beyond(['seats' => 2, 'projects' => 1, 'storage' => 20, 'qr' => 4], $small))
        ->toBe('the team has 2 people and this plan allows 1, there are 1 confirmed projects and this plan allows 0, the files take 1 MB and this plan allows 1 MB');
});

test('P12 the admin is stopped by a too small plan and can move the company anyway', function () {
    foreach (['sales', 'viewer', 'manager'] as $role) {
        $this->teamMember($this->tenantId, $role);
    }
    $small = $this->planOnSale('Tiny', 5000, ['seat_limit' => 2]);
    $row = $this->subscriptionOf($this->tenantId);
    $url = PLAN_ADMIN.'/subscriptions/'.$row->public_id.'/status';
    $change = fn (array $more = []) => $this->postJson($url, planAdminControls((int) $this->subscriptionOf($this->tenantId)->revision, $more + ['action' => 'change_plan', 'plan' => $small->public_id, 'cycle' => 'monthly']));

    expect($change()->assertConflict()->json('message'))->toContain('the team has 4 people and this plan allows 2')->toContain('Nothing is deleted');
    expect((int) $this->subscriptionOf($this->tenantId)->plan_id)->toBe((int) $this->plan->id);
    $change(['accept_over_limit' => 1])->assertOk();
    expect((int) $this->subscriptionOf($this->tenantId)->plan_id)->toBe((int) $small->id)
        ->and(DB::table('memberships')->where('tenant_id', $this->tenantId)->where('status', 'active')->count())->toBe(4)
        ->and((string) DB::table('platform_audit_events')->where('tenant_id', $this->tenantId)->where('action', 'subscription.change_plan')->value('changes'))->toContain('the team has 4 people');
});

// ---------------------------------------------------------------- P10 refunds by the only finance admin

test('P10 the only finance admin can finish a refund, two admins still need each other', function (bool $second) {
    PlatformUser::query()->whereKeyNot($this->admin->id)->update(['status' => 'suspended']);
    $id = (string) Str::ulid();
    app(ManualSubscriptionPayments::class)->record($this->admin, $id, $this->company->public_id, 'cash', (string) Str::uuid(), null, null, null);
    app(ManualSubscriptionPayments::class)->review($this->admin, $id, true);
    $second && PlatformUser::factory()->create(['role' => 'finance']);
    $url = PLAN_ADMIN.'/invoices/'.DB::table('saas_invoices')->where('tenant_id', $this->tenantId)->value('number');
    $record = function (string $reference) use ($url): string {
        $this->post($url.'/refunds', ['refund_reference' => $reference, 'amount' => '20.00', 'request_key' => (string) Str::uuid(), 'admin_password' => 'acceptance-test-passphrase'])->assertRedirect($url);

        return $url.'/refunds/'.DB::table('saas_refunds')->where('tenant_id', $this->tenantId)->latest('id')->value('public_id').'/review';
    };
    $mails = fn (): int => DB::table('saas_email_outbox')->where('tenant_id', $this->tenantId)->where('template', 'refund-approved')->count();

    // A mistyped entry can always be taken back by the person who made it.
    $this->post($record('typed-wrong'), ['decision' => 'reject'])->assertRedirect($url);
    expect($mails())->toBe(0);

    $review = $record('real-refund');
    $page = $this->get($url)->assertOk();
    if ($second) {
        $page->assertSee('Awaiting another finance reviewer');
        expect($this->postJson($review, ['decision' => 'approve'])->assertConflict()->json('message'))->toContain('different finance user');
        expect($mails())->toBe(0);

        return;
    }
    $page->assertSee('You are the only finance reviewer');
    $this->post($review, ['decision' => 'approve'])->assertRedirect($url);
    expect(DB::table('saas_refunds')->where('tenant_id', $this->tenantId)->pluck('state')->all())->toBe(['rejected', 'approved'])
        ->and((string) DB::table('platform_audit_events')->where('tenant_id', $this->tenantId)->where('action', 'billing.refund.approved')->value('changes'))->toContain('self_reviewed')
        ->and($mails())->toBe(1);
})->with(['alone' => false, 'with a second finance admin' => true]);

// ---------------------------------------------------------------- P14 new prices for old customers

/** A company on the first version of the plan, in the given state. */
function planAdminCustomer(object $test, string $state, int $people = 1): int
{
    $tenant = Tenant::create(['name' => 'Customer '.$state, 'slug' => 'customer-'.Str::lower((string) Str::ulid())]);
    DB::table('tenant_subscriptions')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'plan_id' => $test->plan->id, 'plan_version_id' => $test->plan->published_version_id,
        'status' => 'active', 'cycle' => 'monthly', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(20), 'grace_ends_at' => now()->addDays(27), 'created_by' => $test->admin->id]);
    (fn () => $this->planState((int) $tenant->id, $state))->call($test);
    foreach (range(1, $people) as $number) {
        (fn () => $this->teamMember((int) $tenant->id, 'owner'))->call($test);
    }

    return (int) $tenant->id;
}

test('P14 companies on an old price move to the new one, each by its own situation', function () {
    $moved = array_map(fn (string $state): int => planAdminCustomer($this, $state), ['paid', 'extra days', 'over long ago', 'trial', 'on hold']);
    $big = planAdminCustomer($this, 'paid', 3);
    $paying = planAdminCustomer($this, 'paid');
    app(ManualSubscriptionPayments::class)->record($this->admin, (string) Str::ulid(), (string) DB::table('tenants')->where('id', $paying)->value('public_id'), 'cash', (string) Str::uuid(), null, null, null);
    $elsewhere = $this->planOnSale('Another plan', 7000);
    $other = planAdminCustomer($this, 'paid');
    DB::table('tenant_subscriptions')->where('tenant_id', $other)->update(['plan_id' => $elsewhere->id, 'plan_version_id' => $elsewhere->published_version_id]);
    $statuses = DB::table('tenant_subscriptions')->whereIn('tenant_id', $moved)->pluck('status', 'tenant_id')->all();

    $oldVersion = (int) $this->plan->published_version_id;
    $this->postJson(PLAN_ADMIN.'/plans/'.$this->plan->public_id.'/versions', planAdminControls((int) $this->plan->refresh()->revision, planAdminTerms(['monthly_price' => '150.00', 'annual_price' => '1500.00', 'seat_limit' => 2])))->assertSuccessful();
    $this->postJson(PLAN_ADMIN.'/plans/'.$this->plan->public_id.'/publish', planAdminControls((int) $this->plan->refresh()->revision, ['version' => $this->plan->latestVersion->public_id]))->assertSuccessful();
    $new = (int) $this->plan->refresh()->published_version_id;
    expect($new)->not->toBe($oldVersion);
    // Publishing alone moves nobody.
    expect(DB::table('tenant_subscriptions')->where('plan_version_id', $new)->count())->toBe(0);
    $this->get(PLAN_ADMIN.'/plans/'.$this->plan->public_id)->assertOk()->assertSee('Move customers to v2');

    $move = fn (array $more = []) => $this->post(PLAN_ADMIN.'/plans/'.$this->plan->public_id.'/move-customers', planAdminControls((int) $this->plan->refresh()->revision, $more))->assertRedirect();
    $version = fn (int $tenant): int => (int) $this->subscriptionOf($tenant)->plan_version_id;
    // The five, and the company of the setup, which is on its trial.
    expect($move()->getSession()->get('status'))->toBe('6 companies are on version 2 now. 1 use more than its limits and stayed. 1 have a payment on its way and stayed.');
    foreach ([...$moved, $this->tenantId] as $tenant) {
        expect($version($tenant))->toBe($new)
            ->and(DB::table('saas_email_outbox')->where('tenant_id', $tenant)->where('template', 'plan-price-changed')->count())->toBe(1);
    }
    expect(DB::table('tenant_subscriptions')->whereIn('tenant_id', $moved)->pluck('status', 'tenant_id')->all())->toBe($statuses)
        ->and($version($big))->toBe($oldVersion)->and($version($paying))->toBe($oldVersion)
        ->and($version($other))->toBe((int) $elsewhere->published_version_id);

    $move(['accept_over_limit' => 1]);
    expect($version($big))->toBe($new)->and($version($paying))->toBe($oldVersion)
        ->and(DB::table('memberships')->where('tenant_id', $big)->where('status', 'active')->count())->toBe(3);
    // Nothing is sent twice.
    expect(DB::table('saas_email_outbox')->where('template', 'plan-price-changed')->whereIn('tenant_id', $moved)->count())->toBe(count($moved));
});

test('P14 the email about a new price goes out only when the price changed', function () {
    $this->postJson(PLAN_ADMIN.'/plans/'.$this->plan->public_id.'/versions', planAdminControls((int) $this->plan->refresh()->revision, planAdminTerms(['seat_limit' => 9])))->assertSuccessful();
    $this->postJson(PLAN_ADMIN.'/plans/'.$this->plan->public_id.'/publish', planAdminControls((int) $this->plan->refresh()->revision, ['version' => $this->plan->latestVersion->public_id]))->assertSuccessful();
    $this->postJson(PLAN_ADMIN.'/plans/'.$this->plan->public_id.'/move-customers', planAdminControls((int) $this->plan->refresh()->revision))->assertOk()->assertJsonPath('waiting', 0);
    expect((int) $this->subscriptionOf($this->tenantId)->plan_version_id)->toBe((int) $this->plan->refresh()->published_version_id)
        ->and(DB::table('saas_email_outbox')->where('tenant_id', $this->tenantId)->where('template', 'plan-price-changed')->exists())->toBeFalse();
    $this->postJson(PLAN_ADMIN.'/plans/'.$this->plan->public_id.'/move-customers', planAdminControls(1))->assertConflict();
});

// ---------------------------------------------------------------- P15 archived plans and sign-up without a free plan

test('P15 an archived plan opens again as a draft and is sold again after publishing', function () {
    $plan = PLAN_ADMIN.'/plans/'.$this->plan->public_id;
    $act = fn (string $action) => $this->postJson($plan.'/'.$action, planAdminControls((int) $this->plan->refresh()->revision, $action === 'publish' ? ['version' => $this->plan->latestVersion->public_id] : []));
    $act('reopen')->assertConflict();
    $act('archive')->assertSuccessful();
    $this->get($plan)->assertOk()->assertSee('Open again');
    $act('reopen')->assertSuccessful();
    expect($this->plan->refresh()->status->value)->toBe('draft')->and(Plan::query()->onSale()->whereKey($this->plan->id)->exists())->toBeFalse();
    $act('reopen')->assertConflict();
    $act('publish')->assertSuccessful();
    expect(Plan::query()->onSale()->whereKey($this->plan->id)->exists())->toBeTrue()
        // The company that was on it noticed nothing.
        ->and((int) $this->subscriptionOf($this->tenantId)->plan_id)->toBe((int) $this->plan->id);
});

test('P15 a new company always gets a plan with limits', function (string $onSale, string $status, string $expected) {
    match ($onSale) {
        'free and paid' => null,
        'only paid' => $this->sellOnly($this->plan, $this->planOnSale('Dear plan', 90000)),
        'free hidden' => PlanExtras::hide((int) $this->free->id, true),
        'nothing' => $this->sellOnly(),
    };
    $result = app(RegisterWorkspace::class)->handle(['name' => 'New Owner', 'company_name' => 'New Studio '.Str::random(6), 'email' => Str::lower(Str::random(10)).'@example.test', 'password' => 'a-long-enough-passphrase']);
    $row = $this->subscriptionOf((int) $result['tenant']->id);
    expect([$row->status, DB::table('plan_versions')->where('id', $row->plan_version_id)->value('name')])->toBe([$status, $expected]);
})->with([
    'free plan on sale' => ['free and paid', 'active', 'Free Starter'],
    'only paid plans: a trial of the cheapest' => ['only paid', 'trial', 'Acceptance plan'],
    'the free plan is hidden: the same' => ['free hidden', 'trial', 'Acceptance plan'],
    'nothing on sale: the last free plan' => ['nothing', 'active', 'Free Starter'],
]);

// ---------------------------------------------------------------- S2 hidden plans

test('S2 a hidden plan cannot be picked anywhere, but can be given to a company', function () {
    $secret = $this->planOnSale('Secret Plan', 4200);
    $visibility = fn (bool $hidden) => $this->postJson(PLAN_ADMIN.'/plans/'.$secret->public_id.'/visibility', planAdminControls((int) $secret->refresh()->revision, ['hidden' => $hidden]))->assertSuccessful();
    $places = fn (): array => [
        'plan cards' => in_array('Secret Plan', array_column(app(WorkspacePlanCards::class)->all(), 'name'), true),
        'sign-up' => str_contains((string) $this->get(PLAN_END_APP.'/register')->getContent(), 'Secret Plan'),
        'on sale' => Plan::query()->onSale()->whereKey($secret->id)->exists(),
    ];
    expect($places())->toBe(['plan cards' => true, 'sign-up' => true, 'on sale' => true]);
    $visibility(true);
    expect($places())->toBe(['plan cards' => false, 'sign-up' => false, 'on sale' => false]);
    $this->get(PLAN_ADMIN.'/plans')->assertOk()->assertSee('Secret Plan')->assertSee('Hidden');

    // A copied address does not sell it either.
    $picked = app(RegisterWorkspace::class)->handle(['name' => 'New Owner', 'company_name' => 'Copied Link', 'email' => Str::lower(Str::random(10)).'@example.test', 'password' => 'a-long-enough-passphrase', 'plan_version' => $secret->publishedVersion->public_id]);
    expect((int) $this->subscriptionOf((int) $picked['tenant']->id)->plan_id)->toBe((int) $this->free->id);
    $this->signIntoPanel($this->owner);
    $this->get(PLAN_END_APP.'/billing')->assertOk()->assertDontSee('Secret Plan');

    // Given by the admin: from then on this company sees its own plan.
    $this->signIntoPanel($this->admin);
    $row = $this->subscriptionOf($this->tenantId);
    $this->postJson(PLAN_ADMIN.'/subscriptions/'.$row->public_id.'/status', planAdminControls((int) $row->revision, ['action' => 'change_plan', 'plan' => $secret->public_id, 'cycle' => 'monthly']))->assertOk();
    $this->signIntoPanel($this->owner);
    $this->get(PLAN_END_APP.'/billing')->assertOk()->assertSee('Secret Plan');
    ['user' => $stranger] = $this->entitlementFixture();
    $this->signIntoPanel($stranger);
    $this->get(PLAN_END_APP.'/billing')->assertOk()->assertDontSee('Secret Plan');

    $this->signIntoPanel($this->admin);
    $visibility(false);
    expect($places()['plan cards'])->toBeTrue();
});

// ---------------------------------------------------------------- S2 own limits, own price, extra days

test('S2 one company gets its own limits and price, the plan of everyone else stays', function () {
    ['tenant' => $neighbour] = $this->entitlementFixture();
    DB::table('tenant_subscriptions')->where('tenant_id', $neighbour->id)->update(['plan_id' => $this->plan->id, 'plan_version_id' => $this->plan->published_version_id]);
    $url = PLAN_ADMIN.'/companies/'.$this->company->public_id.'/plan';
    $save = fn (array $terms) => $this->postJson($url, planAdminControls((int) $this->subscriptionOf($this->tenantId)->revision, planAdminTerms($terms)));
    $this->get(PLAN_ADMIN.'/companies/'.$this->company->public_id.'?tab=subscription')->assertOk()->assertSee('Own limits or price');

    $save(['monthly_price' => '75.00', 'annual_price' => '750.00', 'seat_limit' => 12])->assertOk();
    $row = $this->subscriptionOf($this->tenantId);
    $own = DB::table('plans')->where('id', $row->plan_id)->first();
    $version = DB::table('plan_versions')->where('id', $row->plan_version_id)->first();
    expect($own->code)->toBe('own-'.Str::lower($this->company->public_id))
        ->and([(int) $version->monthly_amount_minor, (int) $version->seat_limit, (bool) $version->site_visit])->toBe([7500, 12, true])
        ->and($row->status)->toBe('trial')
        ->and((int) $this->subscriptionOf((int) $neighbour->id)->plan_id)->toBe((int) $this->plan->id)
        ->and((int) DB::table('plan_versions')->where('id', $this->plan->published_version_id)->value('seat_limit'))->toBe(3)
        ->and(Plan::query()->onSale()->whereKey($own->id)->exists())->toBeFalse();
    $this->get(PLAN_ADMIN.'/plans')->assertOk()->assertDontSee('Acceptance plan (own)');

    // A second change is a new version of the same own plan.
    $save(['seat_limit' => 15])->assertOk();
    expect((int) $this->subscriptionOf($this->tenantId)->plan_id)->toBe((int) $own->id)
        ->and(DB::table('plans')->where('code', $own->code)->count())->toBe(1)
        ->and((int) DB::table('plan_versions')->where('id', $this->subscriptionOf($this->tenantId)->plan_version_id)->value('seat_limit'))->toBe(15);

    // The next payment is at the own price.
    PlatformUser::query()->whereKeyNot($this->admin->id)->update(['status' => 'suspended']);
    $save(['monthly_price' => '60.00', 'annual_price' => '600.00', 'seat_limit' => 15])->assertOk();
    $id = (string) Str::ulid();
    app(ManualSubscriptionPayments::class)->record($this->admin, $id, $this->company->public_id, 'cash', (string) Str::uuid(), null, null, null);
    app(ManualSubscriptionPayments::class)->review($this->admin, $id, true);
    expect((int) DB::table('saas_invoices')->where('tenant_id', $this->tenantId)->value('amount_minor'))->toBe(6000);
});

test('S2 own limits below what is used need a tick, and a stale page is refused', function () {
    $this->teamMember($this->tenantId, 'sales');
    $url = PLAN_ADMIN.'/companies/'.$this->company->public_id.'/plan';
    $revision = (int) $this->subscriptionOf($this->tenantId)->revision;
    expect($this->postJson($url, planAdminControls($revision, planAdminTerms(['seat_limit' => 1])))->assertConflict()->json('message'))->toContain('the team has 2 people and this plan allows 1');
    expect(DB::table('plans')->where('code', 'like', 'own-%')->exists())->toBeFalse();
    $this->postJson($url, planAdminControls($revision, planAdminTerms(['seat_limit' => 1, 'accept_over_limit' => 1])))->assertOk();
    $this->postJson($url, planAdminControls($revision, planAdminTerms()))->assertConflict();
});

test('S2 extra days without a payment, by the state the plan is in', function (string $state, int $days, string $status, int $endsIn) {
    $row = $this->planState($this->tenantId, $state);
    $this->postJson(PLAN_ADMIN.'/subscriptions/'.$row->public_id.'/status', planAdminControls((int) $row->revision, ['action' => 'extend', 'days' => $days]))->assertOk();
    $after = $this->subscriptionOf($this->tenantId);
    $grace = (int) CarbonImmutable::parse($row->ends_at)->diffInDays($row->grace_ends_at);
    expect($after->status)->toBe($status)
        ->and((int) round(now()->diffInHours($after->ends_at) / 24))->toBe($endsIn)
        ->and((int) CarbonImmutable::parse($after->ends_at)->diffInDays($after->grace_ends_at))->toBe($grace)
        ->and(DB::table('saas_invoices')->where('tenant_id', $this->tenantId)->exists())->toBeFalse();
})->with([
    'a running trial gets longer' => ['trial', 7, 'trial', 17],
    'an ended trial runs again from today' => ['trial over long ago', 7, 'trial', 7],
    'a paid period gets longer' => ['paid', 30, 'active', 50],
    'in the extra days: from today' => ['extra days', 10, 'active', 10],
    'an ended plan runs again from today' => ['over long ago', 15, 'active', 15],
]);

test('S2 extra days are refused for a plan on hold, a closed company and a wrong number', function () {
    $row = $this->planState($this->tenantId, 'on hold');
    $extend = fn (mixed $days) => $this->postJson(PLAN_ADMIN.'/subscriptions/'.$row->public_id.'/status', planAdminControls((int) $this->subscriptionOf($this->tenantId)->revision, ['action' => 'extend', 'days' => $days]));
    $extend(5)->assertConflict();
    $this->planState($this->tenantId, 'over long ago');
    foreach ([0, 91, -3, null, 'many'] as $wrong) {
        $extend($wrong)->assertUnprocessable()->assertJsonValidationErrors(['days']);
    }
    DB::table('tenants')->where('id', $this->tenantId)->update(['status' => 'suspended']);
    $extend(5)->assertConflict();
    expect($this->subscriptionOf($this->tenantId)->status)->toBe('expired');
});

test('S2 only the SaaS owner can do these things', function (string $role) {
    $row = $this->subscriptionOf($this->tenantId);
    $revision = (int) $this->plan->refresh()->revision;
    $this->signIntoPanel(PlatformUser::factory()->create(['role' => $role, 'password' => 'acceptance-test-passphrase']));
    $plan = PLAN_ADMIN.'/plans/'.$this->plan->public_id;
    foreach ([
        'hide' => fn () => $this->postJson($plan.'/visibility', planAdminControls($revision, ['hidden' => true])),
        'reopen' => fn () => $this->postJson($plan.'/reopen', planAdminControls($revision)),
        'move customers' => fn () => $this->postJson($plan.'/move-customers', planAdminControls($revision)),
        'own plan' => fn () => $this->postJson(PLAN_ADMIN.'/companies/'.$this->company->public_id.'/plan', planAdminControls((int) $row->revision, planAdminTerms())),
        'extra days' => fn () => $this->postJson(PLAN_ADMIN.'/subscriptions/'.$row->public_id.'/status', planAdminControls((int) $row->revision, ['action' => 'extend', 'days' => 5])),
    ] as $what => $try) {
        expect($try()->getStatusCode())->toBe(403, $role.': '.$what);
    }
    expect((array) $this->subscriptionOf($this->tenantId))->toBe((array) $row)->and(PlanExtras::isHidden((int) $this->plan->id))->toBeFalse();
})->with(['support', 'finance', 'operations']);

test('S2 the SaaS owner switches the AI of one company off and on, and sees what it used', function () {
    ['tenant' => $neighbour] = $this->entitlementFixture();
    $ai = app(AiCompanyControl::class);
    $ai->count($this->tenantId, 3, 1200);
    $page = PLAN_ADMIN.'/companies/'.$this->company->public_id;
    $switch = fn (int $on) => $this->post($page.'/ai', ['enabled' => $on, 'admin_password' => 'acceptance-test-passphrase']);
    $this->get($page.'?tab=subscription')->assertOk()->assertSee('Switch AI off')->assertSee('3 requests · 1,200 tokens');

    $switch(0)->assertRedirect();
    expect($ai->enabled($this->tenantId))->toBeFalse()->and($ai->enabled((int) $neighbour->id))->toBeTrue();
    $this->get($page.'?tab=subscription')->assertOk()->assertSee('Switched off')->assertSee('Switch AI on');
    // Pressed twice: one line in the history.
    $switch(0)->assertRedirect();
    $switch(1)->assertRedirect();
    expect($ai->enabled($this->tenantId))->toBeTrue()
        ->and(DB::table('platform_audit_events')->where('tenant_id', $this->tenantId)->whereIn('action', ['company.ai_off', 'company.ai_on'])->orderBy('id')->pluck('action')->all())->toBe(['company.ai_off', 'company.ai_on']);
    $this->postJson($page.'/ai', ['enabled' => 'maybe'])->assertUnprocessable();

    foreach (['support', 'finance', 'operations'] as $role) {
        $this->signIntoPanel(PlatformUser::factory()->create(['role' => $role, 'password' => 'acceptance-test-passphrase']));
        expect($this->postJson($page.'/ai', ['enabled' => 0])->getStatusCode())->toBe(403, $role);
    }
    expect($ai->enabled($this->tenantId))->toBeTrue();
});
