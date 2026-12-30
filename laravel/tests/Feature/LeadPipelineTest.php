<?php

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('C02 records a manual lead once and applies only valid, versioned tenant pipeline changes', function () {
    ['user' => $owner, 'tenant' => $tenant] = $this->entitlementFixture(true);
    $this->withCredentials();
    $this->signIntoPanel($owner);
    $api = 'http://app.atelier.test/api/v1/leads';
    $input = ['name' => 'Studio <Lead>', 'phone' => '+91 (9876) 543210', 'source' => 'unknown',
        'callback_at' => '2026-11-29T09:15', 'request_key' => (string) Str::uuid()];
    $this->postJson($api, $input + ['tenant_id' => 999])->assertUnprocessable();
    $this->postJson($api, $input + ['campaign_id' => 'invented'])->assertUnprocessable();
    $this->postJson($api, $input + ['project_id' => 1])->assertUnprocessable();
    $created = $this->postJson($api, $input)->assertCreated()->json('data.id');
    $this->postJson($api, $input)->assertCreated()->assertJsonPath('data.id', $created);
    $this->postJson($api, array_replace($input, ['name' => 'Other contact']))->assertConflict();
    $this->getJson($api.'?follow_up=scheduled')->assertOk()->assertJsonPath('data.0.public_id', $created)
        ->assertJsonPath('data.0.source', 'unknown')->assertJsonPath('data.0.phone', '+919876543210');
    $this->postJson($api.'/statuses', ['status_name' => 'Proposal requested', 'stage' => 'qualified'])->assertCreated();
    $qualified = DB::table('lead_statuses')->where('tenant_id', $tenant->id)->where('name', 'Proposal requested')->value('public_id');
    $new = DB::table('lead_statuses')->where('tenant_id', $tenant->id)->where('code', 'new')->value('public_id');
    $this->patchJson($api.'/'.$created, ['revision' => 1, 'status' => $qualified])->assertOk()->assertJsonPath('data.revision', 2);
    $this->patchJson($api.'/'.$created, ['revision' => 1, 'status' => $qualified])->assertConflict();
    $this->patchJson($api.'/'.$created, ['revision' => 2, 'status' => $new])->assertConflict();
    $this->getJson($api.'/'.$created)->assertOk()->assertJsonMissingPath('data.tenant_id')->assertJsonCount(2, 'activity');
    $this->followingRedirects()->get('http://app.atelier.test/leads/'.$created)->assertOk()->assertSee('Studio &lt;Lead&gt;', escape: false)->assertDontSee('Studio <Lead>', escape: false);
    $this->postJson($api.'/'.$created.'/convert')->assertNotFound();
});

test('C02 dependent attribution and lead records cannot expose another workspace to a member or viewer', function () {
    $first = $this->entitlementFixture(false);
    $second = $this->entitlementFixture(false);
    $this->withCredentials();
    $url = 'http://app.atelier.test/api/v1/leads';
    $this->signIntoPanel($first['user']);
    $input = ['name' => 'First studio', 'email' => 'lead@example.test', 'source' => 'facebook',
        'campaign_id' => 'spring', 'ad_set_id' => 'premium', 'form_id' => 'fb-one', 'request_key' => (string) Str::uuid()];
    $lead = $this->postJson($url, $input)->assertCreated()->json('data.id');
    $this->postJson($url, array_replace($input, ['request_key' => (string) Str::uuid(), 'email' => 'second-lead@example.test', 'campaign_id' => 'summer', 'ad_set_id' => 'different']))->assertCreated();
    $this->getJson($url.'/attribution?source=facebook&campaign_id=spring')->assertOk()->assertJsonPath('ad_set_id', ['premium'])->assertJsonPath('campaign_id', ['spring', 'summer']);
    $this->getJson($url.'/attribution?source=facebook&ad_group_id=x')->assertUnprocessable();
    $this->getJson($url.'?source=facebook&ad_set_id=premium')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.public_id', $lead);

    $this->signIntoPanel($second['user']);
    $this->getJson($url.'/'.$lead)->assertNotFound();
    $this->getJson($url.'/attribution?source=facebook')->assertOk()->assertJsonPath('campaign_id', [])->assertJsonPath('ad_set_id', []);
    $other = $this->postJson($url, $input)->assertCreated()->json('data.id');
    $foreignStatus = DB::table('lead_statuses')->where('tenant_id', $first['tenant']->id)->value('public_id');
    $this->patchJson($url.'/'.$other, ['revision' => 1, 'status' => $foreignStatus])->assertNotFound();
    DB::table('memberships')->where('tenant_id', $second['tenant']->id)->where('user_id', $second['user']->id)->update(['role' => 'viewer']);
    $this->getJson($url)->assertForbidden();
    $this->postJson($url, $input)->assertForbidden();
});

test('C02 enforces search escaping, closed-to-qualified transition denial, and status management permissions', function () {
    ['user' => $owner, 'tenant' => $tenant] = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($owner);
    $api = 'http://app.atelier.test/api/v1/leads';

    $alpha = $this->postJson($api, [
        'name' => 'Alpha 100% Interior',
        'email' => 'alpha@example.test',
        'source' => 'referral',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $this->postJson($api, [
        'name' => 'Beta Studio',
        'email' => 'beta@example.test',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated();

    $this->getJson($api.'?search=Alpha%20100%25')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.public_id', $alpha);

    $lost = DB::table('lead_statuses')->where('tenant_id', $tenant->id)->where('code', 'lost')->value('public_id');
    $qualified = DB::table('lead_statuses')->where('tenant_id', $tenant->id)->where('code', 'qualified')->value('public_id');
    $this->patchJson($api.'/'.$alpha, ['revision' => 1, 'status' => $lost])->assertOk();
    $this->patchJson($api.'/'.$alpha, ['revision' => 2, 'status' => $qualified])->assertConflict();

    DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->update(['role' => 'member']);
    $this->postJson($api.'/statuses', ['status_name' => 'Unauthorized Stage', 'stage' => 'active'])->assertForbidden();
});

test('owner can bulk archive, restore, and delete leads without BOQ while respecting permissions', function () {
    ['user' => $owner, 'tenant' => $tenant] = $this->entitlementFixture(true);
    $sales = User::factory()->create(['password' => Hash::make('acceptance-test-passphrase')]);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'user_id' => $sales->id,
        'role' => 'sales',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $this->withCredentials();
    $this->signIntoPanel($owner);

    $leadOne = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Bulk One',
        'email' => 'bulk1@example.test',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $leadTwo = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Bulk Two',
        'email' => 'bulk2@example.test',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $leadWithBoq = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Bulk Protected BOQ',
        'email' => 'bulkboq@example.test',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    BoqWorkspaceFixture::boqOn($leadWithBoq);
    $this->post("http://app.atelier.test/leads/{$leadWithBoq}/boq", [
        'name' => 'Protected BOQ',
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect();

    $this->post('http://app.atelier.test/leads/bulk-archive', [
        'lead_ids' => [$leadOne, $leadTwo],
        'return_to' => 'leads',
    ])->assertRedirect('http://app.atelier.test/leads');

    expect(DB::table('leads')->where('tenant_id', $tenant->id)->whereNotNull('archived_at')->count())->toBe(2);

    $this->post('http://app.atelier.test/leads/bulk-restore', [
        'lead_ids' => [$leadOne],
        'return_to' => 'archive',
    ])->assertRedirect('http://app.atelier.test/archive');

    expect(DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $leadOne)->value('archived_at'))->toBeNull();

    $this->post('http://app.atelier.test/leads/bulk-delete', [
        'lead_ids' => [$leadOne, $leadTwo, $leadWithBoq],
        'return_to' => 'leads',
    ])->assertRedirect('http://app.atelier.test/leads')
        ->assertSessionHasNoErrors();

    expect(DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', $leadWithBoq)->exists())->toBeTrue();
    expect(DB::table('leads')->where('tenant_id', $tenant->id)->whereIn('public_id', [$leadOne, $leadTwo])->count())->toBe(0);

    $this->signIntoPanel($sales);
    $this->post('http://app.atelier.test/leads/bulk-delete', [
        'lead_ids' => [$leadWithBoq],
    ])->assertForbidden();
});
