<?php

use App\Domain\Boq\BoqQuotations;
use App\Domain\Crm\ConvertLead;
use App\Domain\Crm\Models\Client;
use App\Domain\Crm\Models\LeadConversion;
use App\Domain\Crm\Models\Project;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\ConversionFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('D5-A accepted sent quote converts once and preserves linked commercial and enquiry history', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $quote = DB::table('boq_quotations')->where('public_id', $state['quote'])->first();
    $before = DB::table('lead_activity')->where('lead_id', $state['lead']->id)->count();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion';
    $detail = 'http://app.atelier.test/leads/'.$state['lead']->public_id;
    $this->followingRedirects()->get($detail)->assertOk()->assertSee('Stage 3 of 4')->assertSee('BOQ & Quotation')->assertSee('No call recorded');
    $this->get('http://app.atelier.test/leads')->assertOk()->assertViewHas('readyToConvert', 1);
    $this->followingRedirects()->get($detail.'?tab=commercial')->assertOk()->assertSee('Client & project conversion')
        ->assertSee('/quotations/'.$state['quote'].'/conversion');
    $result = $this->postJson($url, $state['input'])->assertCreated()->assertJsonPath('status', 'confirmed')->json();
    $this->followingRedirects()->get($detail)->assertOk()->assertSee('Stage 4 of 4')->assertSee('Final');
    $this->get('http://app.atelier.test/leads')->assertOk()->assertViewHas('readyToConvert', 0);
    $this->followingRedirects()->get($detail.'?tab=commercial')->assertOk()->assertSee(strtolower(substr($result['conversion'], -12)).'"', false)
        ->assertDontSee('/quotations/'.$state['quote'].'/conversion');
    $this->postJson($url, $state['input'])->assertCreated()->assertExactJson($result);
    $this->postJson($url, array_replace($state['input'], ['request_key' => (string) Str::uuid()]))->assertCreated()->assertExactJson($result);
    foreach (['clients', 'projects', 'lead_conversions'] as $table) {
        expect(DB::table($table)->where('tenant_id', $fixture['tenant']->id)->count())->toBe(1);
    }
    $project = DB::table('projects')->where('public_id', $result['project'])->first();
    expect($project->lead_id)->toBe($state['lead']->id)->and($project->quotation_id)->toBe($quote->id);
    expect(DB::table('entitlement_usage')->where('tenant_id', $fixture['tenant']->id)->where('resource', 'projects')->value('used'))->toBe(1);
    expect(DB::table('lead_activity')->where('lead_id', $state['lead']->id)->count())->toBe($before + 1);
    expect(DB::table('boq_quotations')->where('id', $quote->id)->first()->snapshot)->toBe($quote->snapshot);
    expect(DB::table('boq_workspace_versions')->where('public_id', $state['version'])->exists())->toBeTrue();
    $this->get('http://app.atelier.test/conversions/'.$result['conversion'])->assertOk()->assertSee('Open original enquiry')->assertSee('Confirmed interior project');
    $this->getJson('http://app.atelier.test/api/v1/conversions/'.$result['conversion'])->assertOk()->assertJsonPath('conversion.project', $result['project'])->assertJsonMissingPath('project.tenant_id');
    $this->get('http://app.atelier.test/quotations/'.$state['quote'])->assertOk()->assertSee('Open conversion')->assertDontSee('Convert to client &amp; project');
    $this->postJson($url, array_replace($state['input'], ['project_name' => 'Changed']))->assertConflict();
    $this->postJson($url, array_replace($state['input'], ['request_key' => (string) Str::uuid(), 'project_name' => 'Changed']))->assertConflict();
});

test('D5-A invalid commercial or closed lead states cannot bypass conversion via direct API', function (string $case) {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $query = DB::table('boq_quotations')->where('public_id', $state['quote']);
    match ($case) {
        'draft', 'sent', 'send_queued', 'rejected', 'superseded' => $query->update(['status' => $case]),
        'not-final' => $query->update(['is_final' => false]),
        'not-sent' => $query->update(['sent_at' => null]),
        'not-accepted' => $query->update(['finalized_at' => null]),
        'stale-quote' => $state['input']['revision'] = 2,
        'stale-lead' => $state['input']['lead_revision'] = 9,
        'closed-lead' => DB::table('leads')->where('id', $state['lead']->id)->update(['status_id' => DB::table('lead_statuses')->where('tenant_id', $fixture['tenant']->id)->where('stage', 'closed')->value('id')]),
        'archived-lead' => DB::table('leads')->where('id', $state['lead']->id)->update(['archived_at' => now()]),
        'bad-hash' => $query->update(['snapshot_hash' => str_repeat('a', 64)]),
    };
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $this->postJson('http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion', $state['input'])->assertConflict();
    expect(DB::table('projects')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(0);
})->with(['draft', 'sent', 'send_queued', 'rejected', 'superseded', 'not-final', 'not-sent', 'not-accepted', 'stale-quote', 'stale-lead', 'closed-lead', 'archived-lead', 'bad-hash']);

test('a final quotation whose saved copy was changed never becomes a project', function (string $case) {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $query = DB::table('boq_quotations')->where('public_id', $state['quote']);
    $snapshot = json_decode($query->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
    $rewrite = fn (array $changed) => $query->update(['snapshot' => json_encode($changed, JSON_THROW_ON_ERROR)]);
    match ($case) {
        'hash replaced' => $query->update(['snapshot_hash' => str_repeat('b', 64)]),
        'hash emptied' => $query->update(['snapshot_hash' => str_repeat('0', 64)]),
        'total lowered' => $rewrite(array_replace_recursive($snapshot, ['totals' => ['grand_total_minor' => 100]])),
        'total raised' => $rewrite(array_replace_recursive($snapshot, ['totals' => ['grand_total_minor' => $snapshot['totals']['grand_total_minor'] + 1]])),
        'client renamed' => $rewrite(array_replace_recursive($snapshot, ['lead' => ['name' => 'Someone Else']])),
        'number changed' => $rewrite(array_replace($snapshot, ['number' => 'Q-2026-999999'])),
        'lines removed' => $rewrite(array_replace($snapshot, ['lines' => []])),
        'key added' => $rewrite($snapshot + ['note' => 'added later']),
        'untouched' => null,
    };
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $response = $this->postJson('http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion', $state['input']);
    if ($case === 'untouched') {
        $response->assertCreated();
        expect(DB::table('projects')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(1);

        return;
    }
    $response->assertConflict()->assertJsonPath('message', BoqQuotations::UNVERIFIED);
    foreach (['projects', 'clients', 'lead_conversions'] as $table) {
        expect(DB::table($table)->where('tenant_id', $fixture['tenant']->id)->count())->toBe(0);
    }
    expect(DB::table('entitlement_usage')->where('tenant_id', $fixture['tenant']->id)->where('resource', 'projects')->value('used') ?? 0)->toBe(0);
})->with(['hash replaced', 'hash emptied', 'total lowered', 'total raised', 'client renamed', 'number changed', 'lines removed', 'key added', 'untouched']);

test('a change in the working BOQ after the client agreed does not stop the project, which keeps the agreed quotation', function (string $case) {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $quote = DB::table('boq_quotations')->where('public_id', $state['quote'])->first();
    $scope = DB::table('boq_templates')->where('public_id', $state['scope']['document']);
    match ($case) {
        'revision moved on' => $scope->increment('revision'),
        'moved on several times' => $scope->increment('revision', 7),
        'budget changed' => $scope->update(['budget_minor' => 98765400, 'revision' => DB::raw('revision + 1')]),
        'extra charge added' => $scope->update(['additional_charge_minor' => 500000, 'charge_label' => 'Site extras', 'revision' => DB::raw('revision + 1')]),
        'BOQ renamed' => $scope->update(['name' => 'Renamed after the yes', 'revision' => DB::raw('revision + 1')]),
        'nothing changed' => null,
    };
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $result = $this->postJson('http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion', $state['input'])->assertCreated()->json();
    $project = DB::table('projects')->where('public_id', $result['project'])->first();
    $after = DB::table('boq_quotations')->where('id', $quote->id)->first();
    expect($project->quotation_id)->toBe($quote->id)
        ->and($after->snapshot)->toBe($quote->snapshot)
        ->and($after->snapshot_hash)->toBe($quote->snapshot_hash)
        ->and((int) $after->grand_total_minor)->toBe((int) $quote->grand_total_minor)
        ->and(DB::table('lead_conversions')->where('project_id', $project->id)->value('quotation_hash'))->toBe($quote->snapshot_hash);
})->with(['revision moved on', 'moved on several times', 'budget changed', 'extra charge added', 'BOQ renamed', 'nothing changed']);

test('D5-A roles and unknown fields are denied before mutation', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion';
    $this->postJson($url, $state['input'] + ['tenant_id' => 123, 'status' => 'accepted'])->assertUnprocessable()->assertJsonValidationErrors(['tenant_id', 'status']);
    foreach (['owner' => true, 'manager' => true, 'estimator' => false, 'sales' => false, 'viewer' => false] as $role => $allowed) {
        DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->update(['role' => $role]);
        app(TenantContext::class)->set($fixture['tenant']->id);
        expect(Gate::forUser($fixture['user'])->allows('create', LeadConversion::class))->toBe($allowed);
        app(TenantContext::class)->clear();
    }
    $this->postJson($url, $state['input'])->assertForbidden();
    $this->get('http://app.atelier.test/quotations/'.$state['quote'].'/conversion')->assertForbidden();
    expect(DB::table('clients')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(0);
});

test('D5-A explicit existing client link preserves that profile and a foreign client rolls back quota', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $other = $this->entitlementFixture();
    $clientId = DB::table('clients')->insertGetId(['tenant_id' => $other['tenant']->id, 'public_id' => (string) Str::ulid(), 'name' => 'Existing profile', 'email' => 'existing@example.test', 'created_by' => $other['user']->id, 'created_at' => now(), 'updated_at' => now()]);
    $client = DB::table('clients')->where('id', $clientId)->first();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion';
    $this->postJson($url, $state['input'] + ['client' => $client->public_id])->assertNotFound();
    expect(DB::table('entitlement_usage')->where('tenant_id', $fixture['tenant']->id)->where('resource', 'projects')->value('used'))->toBe(0);
    DB::table('clients')->where('id', $clientId)->update(['tenant_id' => $fixture['tenant']->id]);
    $this->postJson($url, $state['input'] + ['client' => $client->public_id])->assertCreated()->assertJsonPath('client', $client->public_id);
    expect(DB::table('clients')->where('id', $clientId)->value('email'))->toBe('existing@example.test');
    expect(DB::table('clients')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(1);
});

test('D5-A transaction failure after project creation rolls back client project quota and both histories', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $before = DB::table('lead_activity')->where('lead_id', $state['lead']->id)->count();
    $fail = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$fail): void {
        if ($fail && str_starts_with(strtolower($sql), 'insert into `lead_conversions`')) {
            $fail = false;
            throw new RuntimeException('Injected conversion persistence failure');
        }
    });
    app(TenantContext::class)->set($fixture['tenant']->id);
    try {
        expect(fn () => app(ConvertLead::class)->convert($fixture['user'], $state['quote'], $state['input']))->toThrow(RuntimeException::class, 'Injected conversion persistence failure');
        foreach (['clients', 'projects', 'lead_conversions'] as $table) {
            expect(DB::table($table)->where('tenant_id', $fixture['tenant']->id)->count())->toBe(0);
        }
        expect(DB::table('lead_activity')->where('lead_id', $state['lead']->id)->count())->toBe($before);
        expect(DB::table('entitlement_usage')->where('tenant_id', $fixture['tenant']->id)->where('resource', 'projects')->value('used'))->toBe(0);
        expect(app(ConvertLead::class)->convert($fixture['user'], $state['quote'], $state['input'])['status'])->toBe('confirmed');
    } finally {
        $fail = false;
        app(TenantContext::class)->clear();
    }
});

test('D5-A subscription project caps and unavailable subscriptions fail closed', function (string $case) {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    if ($case === 'limit') {
        DB::table('entitlement_usage')->where('tenant_id', $fixture['tenant']->id)->where('resource', 'projects')->update(['used' => 3]);
    } else {
        DB::table('tenant_subscriptions')->where('tenant_id', $fixture['tenant']->id)->update(['status' => 'suspended', 'suspended_from' => 'trial']);
    }
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $this->postJson('http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion', $state['input'])->assertForbidden();
    expect(DB::table('projects')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(0);
})->with(['limit', 'subscription']);

test('D5-A foreign quotation and receipt access are denied and tenant models require context', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    app(TenantContext::class)->set($fixture['tenant']->id);
    $result = app(ConvertLead::class)->convert($fixture['user'], $state['quote'], $state['input']);
    app(TenantContext::class)->clear();
    foreach ([Client::class, Project::class, LeadConversion::class] as $model) {
        expect(fn () => $model::query()->count())->toThrow(LogicException::class);
    }
    $other = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($other['user']);
    $this->postJson('http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion', $state['input'])->assertNotFound();
    $this->getJson('http://app.atelier.test/api/v1/conversions/'.$result['conversion'])->assertNotFound();
    $this->get('http://app.atelier.test/conversions/'.$result['conversion'])->assertNotFound();
    $project = DB::table('projects')->where('public_id', $result['project'])->first();
    expect(fn () => DB::table('projects')->where('id', $project->id)->update(['tenant_id' => $other['tenant']->id]))->toThrow(QueryException::class);
});

test('D5-A manager conversion and database business uniqueness preserve the pinned original after later source changes', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->update(['role' => 'manager']);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $result = $this->postJson('http://app.atelier.test/api/v1/quotations/'.$state['quote'].'/conversion', $state['input'])->assertCreated()->json();
    $project = (array) DB::table('projects')->where('public_id', $result['project'])->first();
    unset($project['id'], $project['short_id']);
    $project['public_id'] = (string) Str::ulid();
    expect(fn () => DB::table('projects')->insert($project))->toThrow(QueryException::class);
    $original = DB::table('lead_conversions')->where('public_id', $result['conversion'])->first();
    DB::table('boq_templates')->where('public_id', $state['scope']['document'])->increment('revision');
    DB::table('boq_quotations')->where('public_id', $state['quote'])->update(['status' => 'superseded', 'is_final' => false]);
    $this->getJson('http://app.atelier.test/api/v1/conversions/'.$result['conversion'])->assertOk()->assertJsonPath('conversion.project', $result['project']);
    expect(DB::table('lead_conversions')->where('public_id', $result['conversion'])->first()->quotation_hash)->toBe($original->quotation_hash);
});
