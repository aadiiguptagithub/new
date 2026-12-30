<?php

use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\Models\BoqLineCalculation;
use App\Domain\Tenancy\TenantContext;
use App\Support\FriendlyUrl;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function calculationScope(array $fixture): array
{
    app(TenantContext::class)->set($fixture['tenant']->id);
    $catalogue = app(BoqCatalogueService::class);
    $category = $catalogue->createCategory(['name' => 'Calc category']);
    $unit = $catalogue->createUnit(['code' => 'sqft', 'name' => 'Square feet', 'measurement_type' => 'area']);
    $fields = ['name' => 'Calc item', 'code' => 'CALC', 'category' => $category->public_id, 'unit' => $unit->public_id, 'material_rate' => '100', 'labour_rate' => '20', 'default_waste_pct' => '10'];
    $item = $catalogue->createItem($fixture['user'], $fields);
    $service = app(BoqTemplateService::class);
    $document = $service->mutate('create', ['name' => 'Calc scope', 'kind' => 'template', 'type' => 'room', 'request_key' => (string) Str::uuid()]);
    $group = $service->mutate('group', ['name' => 'Room', 'type' => 'room', 'request_key' => (string) Str::uuid(), 'revision' => 1], $document['document']);
    $line = $service->mutate('line', ['group' => $group['group'], 'catalogue_version' => $item->currentVersion->public_id, 'quantity' => '10', 'revision' => 2, 'request_key' => (string) Str::uuid()], $document['document']);
    app(TenantContext::class)->clear();

    return compact('document', 'group', 'line', 'item', 'fields');
}

function calculationInput(array $changes = []): array
{
    return array_replace(['request_key' => (string) Str::uuid(), 'revision' => 3, 'method' => 'manual', 'dimension_unit' => 'ft', 'rows' => [['Q' => '10']],
        'multiplier' => '1', 'waste_percent' => '10', 'billable_waste' => '0', 'markup_percent' => '25', 'discount_percent' => '10', 'tax_percent' => '18'], $changes);
}

test('D4-D web validation returns to the calculation form after an API history read', function () {
    $fixture = $this->entitlementFixture();
    $scope = calculationScope($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $path = '/boq-templates/'.$scope['document']['document'].'/lines/'.$scope['line']['line'].'/calculation';
    $url = 'http://app.atelier.test'.$path;
    $friendlyRedirect = 'http://app.atelier.test/boq-templates/'
        .FriendlyUrl::of('boq_templates', $scope['document']['document'])
        .'/items/'
        .FriendlyUrl::id($scope['line']['line'], 'Calc item')
        .'/calculation';
    $this->getJson('http://app.atelier.test/api/v1'.$path)->assertOk();
    $this->post($url, calculationInput(['method' => 'formula', 'formula' => 'Q/(N-N)']))
        ->assertRedirect($friendlyRedirect);
    $this->postJson('http://app.atelier.test/api/v1'.$path, calculationInput(['method' => 'formula', 'formula' => 'Q/(N-N)']))
        ->assertUnprocessable()->assertJsonValidationErrors('formula');
    $rawRedirect = 'http://app.atelier.test/boq-templates/'.$scope['document']['document'].'/items/'.$scope['line']['line'].'/calculation';
    $this->post($url, calculationInput(['method' => 'invalid']))->assertRedirect($rawRedirect);
    expect(DB::table('boq_line_calculations')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(0);
});

test('D4-D history stays paginated with constant queries for one versus fifty-one versions', function () {
    $fixture = $this->entitlementFixture();
    $scope = calculationScope($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/boq-templates/'.$scope['document']['document'].'/lines/'.$scope['line']['line'].'/calculation';
    $this->postJson($url, calculationInput())->assertCreated();
    $snapshot = (array) DB::table('boq_line_calculations')->where('tenant_id', $fixture['tenant']->id)->firstOrFail();
    unset($snapshot['id']);
    $counts = [];
    try {
        foreach ([1, 51] as $size) {
            if ($size === 51) {
                for ($version = 2; $version <= 51; $version++) {
                    DB::table('boq_line_calculations')->insert(array_replace($snapshot, ['public_id' => (string) Str::ulid(), 'version' => $version,
                        'request_hash' => hash('sha256', 'pagination-'.$version), 'payload_hash' => hash('sha256', 'payload-'.$version)]));
                }
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk()->assertJsonPath('history.total', $size)->assertJsonCount(min(20, $size), 'history.data');
            $counts[] = count(array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], 'boq_line_calculations')));
            DB::disableQueryLog();
        }
        expect($counts)->toBe([3, 3]);
        $this->getJson($url.'?page=3')->assertOk()->assertJsonCount(11, 'history.data')->assertJsonPath('current.version', 1);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

test('D4-D HTTP save, exact totals, replay, stale edits and immutable history use pinned rates', function () {
    $fixture = $this->entitlementFixture();
    $scope = calculationScope($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/boq-templates/'.$scope['document']['document'].'/lines/'.$scope['line']['line'].'/calculation';
    $payload = calculationInput();
    $first = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('result.total_minor', 159300)->assertJsonPath('version', 1)->json();
    $this->postJson($url, $payload)->assertCreated()->assertJsonPath('calculation', $first['calculation']);
    $this->postJson($url, array_replace($payload, ['tax_percent' => '0']))->assertConflict();
    $this->postJson($url, calculationInput())->assertConflict();
    $second = $this->postJson($url, calculationInput(['revision' => 4, 'billable_waste' => '1']))->assertCreated()->assertJsonPath('version', 2)->assertJsonPath('result.total_minor', 175230)->json();
    $this->getJson($url)->assertOk()->assertJsonCount(2, 'history.data')->assertJsonPath('current.version', 2)->assertJsonMissingPath('current.tenant_id');
    app(TenantContext::class)->set($fixture['tenant']->id);
    $model = BoqLineCalculation::query()->where('public_id', $first['calculation'])->firstOrFail();
    expect(fn () => $model->forceFill(['result' => '{}'])->save())->toThrow(LogicException::class);
    expect(fn () => $model->delete())->toThrow(LogicException::class);
    app(BoqCatalogueService::class)->updateItem($fixture['user'], $scope['item'], array_replace($scope['fields'], ['material_rate' => '999']), 1);
    DB::table('boq_units')->where('tenant_id', $fixture['tenant']->id)->update(['code' => 'sqm', 'name' => 'Square metres']);
    app(TenantContext::class)->clear();
    $this->getJson($url)->assertOk()->assertJsonPath('history.data.1.result.total_minor', 159300)->assertJsonPath('current.result.rates.material_rate_minor', 10000)->assertJsonPath('current.result.unit_snapshot.code', 'sqft');
    $view = $this->get(str_replace('/api/v1', '', $url))->assertOk()->assertSee('Immutable calculation history')->assertSee('Calculation v2')->assertSee('11.0000 sqft');
    if (getenv('ATELIER_D4D_RENDER') === '1') {
        file_put_contents(base_path('../artifacts/private/d4d-calculation.html'), $view->getContent());
    }
    $editUrl = 'http://app.atelier.test/api/v1/boq-templates/'.$scope['document']['document'];
    $this->postJson($editUrl.'/remove-line', ['revision' => $second['revision'], 'request_key' => (string) Str::uuid(), 'line' => $scope['line']['line']])->assertConflict();
    $this->postJson($editUrl.'/edit-line', ['revision' => $second['revision'], 'request_key' => (string) Str::uuid(), 'line' => $scope['line']['line'], 'quantity' => '20'])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('current', null)->assertJsonCount(2, 'history.data');
});

test('D4-D rejects invalid calculations, forged rates and foreign scope IDs with no partial version', function () {
    $a = $this->entitlementFixture();
    $scope = calculationScope($a);
    $url = 'http://app.atelier.test/api/v1/boq-templates/'.$scope['document']['document'].'/lines/'.$scope['line']['line'].'/calculation';
    $this->withCredentials();
    $this->getJson($url)->assertUnauthorized();
    $this->signIntoPanel($a['user']);
    foreach ([['rows' => [['Q' => '-1']]], ['rows' => [['Q' => 1.2]]], ['method' => 'formula', 'formula' => 'eval(L)'], ['tax_percent' => '101'], ['rows' => [['Q' => '1', 'injected' => '1']]], ['total_minor' => 1], ['tenant_id' => $a['tenant']->id], ['material_rate_minor' => 0]] as $changes) {
        $this->postJson($url, calculationInput($changes))->assertUnprocessable();
    }
    $this->assertDatabaseMissing('boq_line_calculations', ['tenant_id' => $a['tenant']->id]);
    $b = $this->entitlementFixture();
    $this->signIntoPanel($b['user']);
    $this->getJson($url)->assertNotFound();
    $this->postJson($url, calculationInput())->assertNotFound();
    DB::table('memberships')->where('tenant_id', $a['tenant']->id)->where('user_id', $a['user']->id)->update(['role' => 'viewer']);
    $this->signIntoPanel($a['user']);
    $this->postJson($url, calculationInput())->assertForbidden();
    $this->getJson($url)->assertOk();
});

test('D4-D current calculation pointer cannot reference another line or tenant', function () {
    $fixture = $this->entitlementFixture();
    $scope = calculationScope($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/boq-templates/'.$scope['document']['document'].'/lines/'.$scope['line']['line'].'/calculation';
    $saved = $this->postJson($url, calculationInput())->assertCreated()->json();
    $snapshot = DB::table('boq_line_calculations')->where('public_id', $saved['calculation'])->firstOrFail();
    app(TenantContext::class)->set($fixture['tenant']->id);
    $other = app(BoqTemplateService::class)->mutate('line', ['group' => $scope['group']['group'], 'catalogue_version' => $scope['item']->currentVersion->public_id, 'quantity' => '1', 'revision' => 4, 'request_key' => (string) Str::uuid()], $scope['document']['document']);
    app(TenantContext::class)->clear();
    expect(fn () => DB::table('boq_template_lines')->where('public_id', $other['line'])->update(['current_calculation_id' => $snapshot->id]))->toThrow(QueryException::class);
});
