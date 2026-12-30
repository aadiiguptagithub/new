<?php

use App\Domain\Billing\ApplyBillingPeriod;
use App\Domain\Billing\ProRenewal;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Entitlements\Actions\ManagePlanCatalogue;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\TenantContext;
use App\Http\Requests\Platform\StorePlanVersionRequest;
use App\Http\Requests\Workspace\StoreBillingOrderRequest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function phase4Subscription(int $tenantId): object
{
    return DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->firstOrFail();
}

test('a duplicated room is priced exactly like the room it was copied from', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $scope = DB::table('boq_templates')->where('public_id', $state['scope']['document'])->first();
    $this->signIntoPanel($fixture['user']);

    $this->post('http://app.atelier.test/boq-templates/'.$scope->public_id.'/clone-group?builder=1', [
        'group' => $state['room']['group'], 'request_key' => (string) Str::uuid(), 'revision' => $scope->revision,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $lines = DB::table('boq_template_lines as line')
        ->join('boq_line_calculations as calc', 'calc.id', '=', 'line.current_calculation_id')
        ->where('line.template_id', $scope->id)->orderBy('line.id')->get(['line.details', 'calc.inputs', 'calc.result']);
    expect($lines)->toHaveCount(2);
    $original = json_decode($lines[0]->inputs, true);
    $copy = json_decode($lines[1]->inputs, true);
    // The workspace defaults are all zero, so matching figures can only come from the source line.
    expect(array_intersect_key($copy, array_flip(['waste_percent', 'markup_percent', 'discount_percent', 'tax_percent'])))
        ->toBe(array_intersect_key($original, array_flip(['waste_percent', 'markup_percent', 'discount_percent', 'tax_percent'])))
        ->and($copy['markup_percent'])->toBe('25')
        ->and(json_decode($lines[1]->result, true))->toEqual(json_decode($lines[0]->result, true))
        ->and(json_decode($lines[1]->details ?? '{}', true))->not->toHaveKey('pricing_inputs');
});

test('items that cannot be priced are not left half added, and a default like 05 percent still works', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $tenantId = (int) $fixture['tenant']->id;
    $scope = fn () => DB::table('boq_templates')->where('public_id', $state['scope']['document'])->first();
    $lineCount = fn () => DB::table('boq_template_lines')->where('template_id', $scope()->id)->count();
    $version = (string) DB::table('boq_catalogue_item_versions')->where('tenant_id', $tenantId)->orderByDesc('id')->value('public_id');
    $defaults = fn (string $markup) => DB::table('workspace_settings')->updateOrInsert(['tenant_id' => $tenantId], [
        'revision' => 1, 'preferences' => json_encode(['markup_percent' => $markup, 'discount_percent' => '0', 'tax_percent' => '0']),
        'updated_by' => $fixture['user']->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $add = fn () => $this->post('http://app.atelier.test/boq-templates/'.$state['scope']['document'].'/line?catalogue=1', [
        'group' => $state['room']['group'], 'catalogue_version' => $version, 'quantity' => '4',
        'request_key' => (string) Str::uuid(), 'revision' => $scope()->revision,
    ]);
    $this->signIntoPanel($fixture['user']);

    // A stored default the costing rules refuse: the item must not stay behind unpriced.
    $defaults('abc');
    $add()->assertRedirect();
    expect($lineCount())->toBe(1);

    // "05" was accepted by the settings form but crashed pricing; it now means 5.
    $defaults('05');
    app(TenantContext::class)->set($tenantId);
    expect(app(WorkspaceSettings::class)->read(fresh: true)['values']['markup_percent'])->toBe('5');
    app(TenantContext::class)->clear();
    $add()->assertRedirect()->assertSessionHasNoErrors();
    $inputs = DB::table('boq_template_lines as line')->join('boq_line_calculations as calc', 'calc.id', '=', 'line.current_calculation_id')
        ->where('line.template_id', $scope()->id)->orderByDesc('line.id')->value('calc.inputs');
    expect($lineCount())->toBe(2)->and(json_decode((string) $inputs, true)['markup_percent'])->toBe('5');
});

test('the quotations page reuses the quotation of a saved version and continues the edition chain', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $tenantId = (int) $fixture['tenant']->id;
    $snapshot = function () use ($fixture, $state, $tenantId): string {
        app(TenantContext::class)->set($tenantId);
        $revision = (int) DB::table('boq_templates')->where('public_id', $state['scope']['document'])->value('revision');
        $version = app(BoqWorkspace::class)->mutate($fixture['user'], $state['scope']['document'], 'snapshot', ['revision' => $revision, 'request_key' => (string) Str::uuid()]);
        app(TenantContext::class)->clear();

        return $version['version'];
    };
    $first = $snapshot();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/quotations';
    $latest = fn () => (string) DB::table('boq_quotations')->where('tenant_id', $tenantId)->orderByDesc('id')->value('public_id');

    $this->post($url, ['request_key' => (string) Str::uuid(), 'version' => $first])->assertRedirect()->assertSessionHasNoErrors();
    $created = $latest();
    // Asking again for the same saved version opens the same quotation instead of starting a second "V1".
    $this->post($url, ['request_key' => (string) Str::uuid(), 'version' => $first])->assertRedirect();
    expect($latest())->toBe($created)->and(DB::table('boq_quotations')->where('tenant_id', $tenantId)->count())->toBe(1);

    // The BOQ moves on: the old saved version can no longer start a quotation, the new one continues the chain.
    $scopeUrl = 'http://app.atelier.test/api/v1/boqs/'.$state['scope']['document'];
    $revision = (int) DB::table('boq_templates')->where('public_id', $state['scope']['document'])->value('revision');
    $this->postJson($scopeUrl.'/settings', ['request_key' => (string) Str::uuid(), 'revision' => $revision, 'budget' => '2000', 'additional_charge' => '10', 'charge_tax_percent' => '18', 'charge_label' => 'Finishing'])->assertOk();
    // The client saw the first one and refused it, so the next is V2.
    DB::table('boq_quotations')->where('public_id', $created)->update(['status' => 'rejected', 'sent_at' => now()]);
    $this->post($url, ['request_key' => (string) Str::uuid(), 'version' => $first])->assertConflict();
    $this->post($url, ['request_key' => (string) Str::uuid(), 'version' => $snapshot()])->assertRedirect()->assertSessionHasNoErrors();
    $second = $latest();
    $row = DB::table('boq_quotations')->where('public_id', $second)->first();
    expect((int) $row->edition)->toBe(2)
        ->and((int) $row->previous_id)->toBe((int) DB::table('boq_quotations')->where('public_id', $created)->value('id'));
});

test('the platform can set quarterly and half-yearly prices and they are not overwritten by a re-price', function () {
    $fixture = $this->entitlementFixture(false);
    $plan = $fixture['plan'];
    $catalogue = app(ManagePlanCatalogue::class);
    $latest = fn () => $plan->fresh()->versions()->orderByDesc('id')->firstOrFail();
    $price = fn (array $prices) => $catalogue->version($fixture['actor'], $plan->fresh(), $prices + [
        'request_key' => (string) Str::uuid(), 'revision' => $plan->fresh()->revision, 'currency' => 'INR', 'annual_price' => '10000',
    ]);

    $price(['monthly_price' => '1000', 'quarterly_price' => '2700', 'half_yearly_price' => '5200']);
    expect($latest()->quarterly_amount_minor)->toBe(270000)->and($latest()->half_yearly_amount_minor)->toBe(520000);

    // Re-pricing only the yearly plan keeps the custom term prices.
    $price(['monthly_price' => '1000', 'annual_price' => '9000']);
    expect($latest()->quarterly_amount_minor)->toBe(270000)->and($latest()->half_yearly_amount_minor)->toBe(520000);

    // A new monthly price with no term prices given follows the monthly price.
    $price(['monthly_price' => '1200']);
    expect($latest()->quarterly_amount_minor)->toBe(360000)->and($latest()->half_yearly_amount_minor)->toBe(720000);

    expect((new StorePlanVersionRequest)->rules())->toHaveKeys(['quarterly_price', 'half_yearly_price', 'site_visit', 'personal_whatsapp', 'automation_level']);
});

test('every paid plan gets a renewal reminder, whatever it is called', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['name' => 'Starter']);
    DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->update([
        'status' => 'active', 'starts_at' => now()->subDays(28), 'ends_at' => now()->addDays(2), 'grace_ends_at' => now()->addDays(5),
    ]);
    app(TenantContext::class)->set($tenantId);
    $window = app(ProRenewal::class)->window();
    expect($window)->not->toBeNull()->and($window->name)->toBe('Starter');

    // A free plan has nothing to renew.
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)
        ->update(['monthly_amount_minor' => 0, 'quarterly_amount_minor' => 0, 'half_yearly_amount_minor' => 0, 'annual_amount_minor' => 0]);
    expect(app(ProRenewal::class)->window())->toBeNull();
    app(TenantContext::class)->clear();
});

test('a lapsed subscription stops lead work, while a free plan waiting for renewal keeps working', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $lead = fn () => ['name' => 'Subscription check', 'phone' => '+9198'.random_int(10000000, 99999999), 'source' => 'manual', 'request_key' => (string) Str::uuid()];
    $url = 'http://app.atelier.test/api/v1/leads';

    $this->postJson($url, $lead())->assertCreated();

    DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->update(['status' => 'expired', 'starts_at' => now()->subDays(40), 'ends_at' => now()->subDays(10), 'grace_ends_at' => now()->subDays(3)]);
    expect(IntegrationPlan::lapsed($tenantId))->toBeTrue();
    $this->postJson($url, $lead())->assertForbidden()->assertJsonPath('code', 'ENTITLEMENT_DENIED');
    expect(DB::table('leads')->where('tenant_id', $tenantId)->count())->toBe(1);

    // A paid period that ran out counts even before the nightly job marks it expired.
    DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->update(['status' => 'active']);
    expect(IntegrationPlan::lapsed($tenantId))->toBeTrue();

    // A free plan whose period is only waiting for its automatic renewal keeps working.
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)
        ->update(['monthly_amount_minor' => 0, 'quarterly_amount_minor' => 0, 'half_yearly_amount_minor' => 0, 'annual_amount_minor' => 0]);
    expect(IntegrationPlan::lapsed($tenantId))->toBeFalse();
    $this->postJson($url, $lead())->assertCreated();
});

test('checkout and invoices accept quarterly and half-yearly billing', function () {
    $fixture = $this->entitlementFixture();
    $rule = (new StoreBillingOrderRequest)->rules()['cycle'];
    foreach (BillingCycle::VALUES as $cycle) {
        expect(Validator::make(['cycle' => $cycle], ['cycle' => $rule])->passes())->toBeTrue();
    }
    expect(Validator::make(['cycle' => 'weekly'], ['cycle' => $rule])->passes())->toBeFalse();

    foreach (['quarterly', 'half_yearly'] as $index => $cycle) {
        DB::table('saas_invoices')->insert([
            'number' => 'ABQ-TEST-'.Str::upper(Str::random(10)), 'tenant_id' => $fixture['tenant']->id, 'plan_version_id' => $fixture['plan']->latest_version_id,
            'company_name' => 'Cycle check', 'plan_name' => 'Starter', 'source' => 'manual', 'source_id' => 900000000 + $index, 'channel' => 'cash',
            'cycle' => $cycle, 'amount_minor' => 279900, 'currency' => 'INR', 'issued_at' => now(),
        ]);
    }
    expect(DB::table('saas_invoices')->where('tenant_id', $fixture['tenant']->id)->whereIn('cycle', ['quarterly', 'half_yearly'])->count())->toBe(2);
});

test('paying during the grace days continues from the end of the paid period', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $ended = CarbonImmutable::now('UTC')->startOfSecond()->subDays(2);
    DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->update([
        'status' => 'active', 'starts_at' => $ended->subMonth(), 'ends_at' => $ended, 'grace_ends_at' => $ended->addDays(7),
    ]);
    $subscription = phase4Subscription($tenantId);
    $version = DB::table('plan_versions')->where('id', $subscription->plan_version_id)->first();

    app(TenantContext::class)->set($tenantId);
    app(ApplyBillingPeriod::class)->handle($subscription, 'test:grace:'.Str::uuid(), BillingCycle::amountFromVersion($version, 'monthly'), 'INR');
    app(TenantContext::class)->clear();

    $renewed = phase4Subscription($tenantId);
    // One month from the day the old period ended, not from the day of payment.
    expect(CarbonImmutable::parse($renewed->starts_at, 'UTC')->equalTo($ended))->toBeTrue()
        ->and(CarbonImmutable::parse($renewed->ends_at, 'UTC')->equalTo(BillingCycle::addPeriod($ended, 'monthly')))->toBeTrue()
        ->and($renewed->status)->toBe('active');
});
