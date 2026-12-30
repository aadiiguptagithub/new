<?php

use App\Domain\Boq\BoqCalculations;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function quotationVersion(array $fixture, array $state, int $revision = 4): string
{
    app(TenantContext::class)->set($fixture['tenant']->id);
    $version = app(BoqWorkspace::class)->mutate($fixture['user'], $state['scope']['document'], 'snapshot', ['revision' => $revision, 'request_key' => (string) Str::uuid()]);
    app(TenantContext::class)->clear();

    return $version['version'];
}

test('D4-F immutable commercial snapshot, numbering/replay, source invalidation and reapproval', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 18:29:00 UTC'));
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $version = quotationVersion($fixture, $state);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/quotations';
    $input = ['request_key' => (string) Str::uuid(), 'version' => $version];
    $created = $this->postJson($url, $input)->assertCreated()->assertJsonPath('number', 'Q-2026-000001')->json();
    $this->postJson($url, $input)->assertCreated()->assertExactJson($created);
    $path = $url.'/'.$created['quotation'];
    $first = $this->getJson($path)->assertOk()->assertJsonPath('quotation.snapshot.totals.grand_total_minor', 159300)
        ->assertJsonMissingPath('quotation.snapshot.lines.0.amounts.cost_minor')->assertJsonMissingPath('quotation.tenant_id')->json('quotation');
    $this->postJson($path.'/accept', ['request_key' => (string) Str::uuid(), 'revision' => 1])->assertConflict();
    // Internal handoff fixture only; the real queue/transport owns this transition in D4-G.
    DB::table('boq_quotations')->where('public_id', $created['quotation'])->update(['status' => 'sent', 'sent_at' => now(), 'revision' => 2]);
    $accept = ['request_key' => (string) Str::uuid(), 'revision' => 2];
    $this->postJson($path.'/accept', $accept)->assertOk()->assertJsonPath('status', 'accepted');
    $this->postJson($path.'/accept', $accept)->assertOk()->assertJsonPath('revision', 3);
    DB::table('tenants')->where('id', $fixture['tenant']->id)->update(['name' => 'Updated studio name', 'business_address' => 'Updated address']);
    $this->getJson($path)->assertOk()->assertJsonPath('quotation.snapshot.company.name', $first['snapshot']['company']['name'])->assertJsonPath('quotation.snapshot_hash', $first['snapshot_hash']);
    $scopeUrl = 'http://app.atelier.test/api/v1/boqs/'.$state['scope']['document'];
    $this->postJson($scopeUrl.'/settings', ['request_key' => (string) Str::uuid(), 'revision' => 4, 'budget' => '2000', 'additional_charge' => '10', 'charge_tax_percent' => '18', 'charge_label' => 'Finishing'])->assertOk();
    $this->getJson($path)->assertOk()->assertJsonPath('quotation.status', 'accepted')->assertJsonPath('quotation.is_final', true)->assertJsonPath('quotation.current_source', false)->assertJsonPath('quotation.snapshot.totals.grand_total_minor', 159300);
    $newVersion = quotationVersion($fixture, $state, 5);
    $revised = $this->postJson($path.'/revise', ['request_key' => (string) Str::uuid(), 'revision' => 3, 'version' => $newVersion])->assertOk()->assertJsonPath('number', 'Q-2026-000002')->json();
    // BUG-13: V1 stays active while V2 is still a draft; duplicate revise on V1 is still blocked
    $this->getJson($path)->assertOk()->assertJsonPath('quotation.status', 'accepted')->assertJsonPath('quotation.is_final', true);
    $this->getJson($url.'/'.$revised['quotation'])->assertOk()->assertJsonPath('quotation.edition', 2)->assertJsonPath('quotation.status', 'draft')->assertJsonPath('quotation.is_final', false)->assertJsonPath('quotation.snapshot.totals.grand_total_minor', 160480);
    $this->postJson($url.'/'.$revised['quotation'].'/accept', ['request_key' => (string) Str::uuid(), 'revision' => 1])->assertConflict();
    $this->postJson($path.'/revise', ['request_key' => (string) Str::uuid(), 'revision' => 3, 'version' => $newVersion])->assertConflict();
    // Once V2 is sent to the client, V1 transitions to superseded
    $this->postJson($url.'/'.$revised['quotation'].'/delivery/link', ['request_key' => (string) Str::uuid(), 'revision' => 1])->assertCreated();
    $this->getJson($path)->assertOk()->assertJsonPath('quotation.status', 'superseded')->assertJsonPath('quotation.is_final', false);
    $this->get(str_replace('/api/v1', '', $path))->assertOk()->assertSee('historical')->assertSee('Q-2026-000001');
});

test('D4-F rejects foreign versions, roles, forged snapshots, stale decisions and unauthorized reads', function () {
    $a = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($a);
    $version = quotationVersion($a, $state);
    $b = $this->entitlementFixture();
    $other = BoqWorkspaceFixture::make($b);
    $foreign = quotationVersion($b, $other);
    $this->withCredentials();
    $this->signIntoPanel($a['user']);
    $url = 'http://app.atelier.test/api/v1/quotations';
    $this->postJson($url, ['request_key' => (string) Str::uuid(), 'version' => $foreign])->assertNotFound();
    $this->postJson($url, ['request_key' => (string) Str::uuid(), 'version' => $version, 'snapshot' => ['total_minor' => 1]])->assertUnprocessable();
    $quote = $this->postJson($url, ['request_key' => (string) Str::uuid(), 'version' => $version])->assertCreated()->json('quotation');
    $this->signIntoPanel($b['user']);
    $this->getJson($url.'/'.$quote)->assertNotFound();
    $this->postJson($url.'/'.$quote.'/reject', ['request_key' => (string) Str::uuid(), 'revision' => 1, 'reason' => 'Other tenant'])->assertNotFound();
    DB::table('memberships')->where('tenant_id', $a['tenant']->id)->update(['role' => 'viewer']);
    $this->signIntoPanel($a['user']);
    $this->getJson($url.'/'.$quote)->assertOk();
    $this->postJson($url.'/'.$quote.'/accept', ['request_key' => (string) Str::uuid(), 'revision' => 1])->assertForbidden();
    DB::table('memberships')->where('tenant_id', $a['tenant']->id)->update(['role' => 'estimator']);
    // A BOQ Maker opens only the quotations of leads given to them, and still cannot mark one final.
    $this->postJson($url.'/'.$quote.'/accept', ['request_key' => (string) Str::uuid(), 'revision' => 1])->assertForbidden();
    $this->getJson($url.'/'.$quote)->assertNotFound();
    $this->get(str_replace('/api/v1', '', $url.'/'.$quote))->assertNotFound();
    Desk::hand($a['tenant']->id, $state['lead']->id, $a['user']->id);
    $this->postJson($url.'/'.$quote.'/accept', ['request_key' => (string) Str::uuid(), 'revision' => 1])->assertForbidden();
    $this->get(str_replace('/api/v1', '', $url.'/'.$quote))->assertOk()->assertDontSee('Mark final / accepted');
});

test('the saved quotation cost report stays fixed after the working BOQ cost changes', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $version = quotationVersion($fixture, $state);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test';
    $quote = $this->postJson($base.'/api/v1/quotations', ['request_key' => (string) Str::uuid(), 'version' => $version])
        ->assertCreated()->json('quotation');
    $cost = $state['calculation']['result']['cost_minor'];

    app(TenantContext::class)->set($fixture['tenant']->id);
    try {
        $new = app(BoqCalculations::class)->save($fixture['user'], $state['scope']['document'], $state['line']['line'], [
            'request_key' => (string) Str::uuid(), 'revision' => 4, 'method' => 'manual', 'rows' => [['Q' => '25']],
            'waste_percent' => '10', 'markup_percent' => '25', 'discount_percent' => '10', 'tax_percent' => '18',
        ]);
        expect($new['result']['cost_minor'])->toBeGreaterThan($cost);
    } finally {
        app(TenantContext::class)->clear();
    }

    $this->get($base.'/reports/cost-margins?quotation='.$quote)
        ->assertOk()
        ->assertViewHas('budgetHealth', fn (array $values) => $values['cost_minor'] === $cost)
        ->assertViewHas('roomInvestment', fn (array $rows) => $rows[0]['room'] === 'Living room' && $rows[0]['cost_minor'] === $cost)
        ->assertViewHas('tradeDistribution', fn (array $rows) => $rows[0]['trade'] === 'Interior work' && $rows[0]['cost_minor'] === $cost);
});

test('quotation validity includes the selected day in India and blocks next day approval', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 18:29:00 UTC'));
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    DB::table('boq_templates')->where('public_id', $state['scope']['document'])->update(['quote_valid_until' => '2026-12-02']);
    $version = quotationVersion($fixture, $state);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/quotations';
    $quote = $this->postJson($url, ['request_key' => (string) Str::uuid(), 'version' => $version])->assertCreated()->json('quotation');
    $path = $url.'/'.$quote;
    $this->postJson('http://app.atelier.test/quotations/'.$quote.'/mark-sent', [
        'request_key' => (string) Str::uuid(), 'revision' => 1, 'channel' => 'manual',
    ])->assertOk()->assertJsonPath('status', 'sent');

    $this->travelTo(CarbonImmutable::parse('2026-12-02 18:30:00 UTC'));
    $this->postJson($path.'/accept', ['request_key' => (string) Str::uuid(), 'revision' => 2])->assertConflict();
    $this->postJson($path.'/reject', ['request_key' => (string) Str::uuid(), 'revision' => 2, 'reason' => 'Declined'])
        ->assertOk()->assertJsonPath('status', 'rejected');
});

test('D4-F one final quote per lead, rejection history and snapshot integrity', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $version = quotationVersion($fixture, $state);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/quotations';
    $quotes = [];
    for ($index = 0; $index < 3; $index++) {
        $quotes[] = $this->postJson($url, ['request_key' => (string) Str::uuid(), 'version' => $version])->assertCreated()->json('quotation');
    }
    DB::table('boq_quotations')->where('tenant_id', $fixture['tenant']->id)->update(['status' => 'sent', 'sent_at' => now(), 'revision' => 2]);
    $this->postJson($url.'/'.$quotes[0].'/accept', ['request_key' => (string) Str::uuid(), 'revision' => 2])->assertOk();
    $this->postJson($url.'/'.$quotes[1].'/accept', ['request_key' => (string) Str::uuid(), 'revision' => 2])->assertConflict();
    $this->postJson($url.'/'.$quotes[1].'/reject', ['request_key' => (string) Str::uuid(), 'revision' => 1, 'reason' => 'Price revised'])->assertConflict();
    $this->postJson($url.'/'.$quotes[1].'/reject', ['request_key' => (string) Str::uuid(), 'revision' => 2, 'reason' => '<script>price</script>'])->assertOk()->assertJsonPath('status', 'rejected');
    $this->get(str_replace('/api/v1', '', $url.'/'.$quotes[1]))->assertOk()->assertSee('&lt;script&gt;price&lt;/script&gt;', false)->assertDontSee('<script>price</script>', false);
    expect(fn () => DB::table('boq_quotations')->where('public_id', $quotes[1])->update(['is_final' => true]))->toThrow(QueryException::class);
    DB::table('boq_quotations')->where('public_id', $quotes[2])->update(['snapshot' => '{}']);
    $this->getJson($url.'/'.$quotes[2])->assertConflict();
});

test('a BOQ save that changes nothing keeps a sent quotation current, and a real edit never blocks the client\'s yes', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $version = quotationVersion($fixture, $state);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/quotations';
    $quote = $this->postJson($url, ['request_key' => (string) Str::uuid(), 'version' => $version])->assertCreated()->json('quotation');
    DB::table('boq_quotations')->where('public_id', $quote)->update(['status' => 'sent', 'sent_at' => now(), 'revision' => 2]);

    $scope = DB::table('boq_templates')->where('public_id', $state['scope']['document'])->first();
    $scopeUrl = 'http://app.atelier.test/api/v1/boqs/'.$state['scope']['document'];
    $same = ['revision' => 4, 'budget' => number_format($scope->budget_minor / 100, 2, '.', ''),
        'additional_charge' => number_format($scope->additional_charge_minor / 100, 2, '.', ''),
        'charge_tax_percent' => number_format($scope->charge_tax_bps / 100, 2, '.', ''), 'charge_label' => $scope->charge_label];

    // Opening the BOQ and pressing save without changing anything must not orphan the quotation.
    $this->postJson($scopeUrl.'/settings', $same + ['request_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('revision', 4);
    $this->getJson($url.'/'.$quote)->assertOk()->assertJsonPath('quotation.current_source', true);

    // A real edit does: the client was quoted for something the BOQ no longer says.
    $this->postJson($scopeUrl.'/settings', array_replace($same, ['budget' => '987654.00', 'request_key' => (string) Str::uuid()]))->assertOk()->assertJsonPath('revision', 5);
    $this->getJson($url.'/'.$quote)->assertOk()->assertJsonPath('quotation.current_source', false);
    // The client said yes to the paper that was sent, so that paper can still be marked final, unchanged.
    $sent = DB::table('boq_quotations')->where('public_id', $quote)->first(['snapshot', 'snapshot_hash']);
    $this->postJson($url.'/'.$quote.'/accept', ['request_key' => (string) Str::uuid(), 'revision' => 2])->assertOk()->assertJsonPath('status', 'accepted');
    $final = DB::table('boq_quotations')->where('public_id', $quote)->first(['snapshot', 'snapshot_hash', 'is_final']);
    expect($final->snapshot)->toBe($sent->snapshot)->and($final->snapshot_hash)->toBe($sent->snapshot_hash)->and((bool) $final->is_final)->toBeTrue();
});
