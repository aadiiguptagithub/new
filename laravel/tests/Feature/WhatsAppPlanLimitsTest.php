<?php

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\PlanCatalogue;
use Tests\Support\WhatsAppFixture;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class, WhatsAppFixture::class, PlanCatalogue::class);

const NUMBERS_PAGE = 'http://app.atelier.test/whatsapp/connections';

beforeEach(function () {
    Queue::fake();
    $this->withCredentials();
    $this->company = $this->whatsAppCompany();
    $this->tenantId = (int) $this->company['tenant']->id;
    $this->planHas = fn (array $fields) => DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update($fields);
    ($this->planHas)(['personal_whatsapp' => true]);
    $this->bridgeConfigured();
    Http::fake(['127.0.0.1:18095/*' => Http::response(['state' => 'qr', 'qr' => null])]);
    // A number takes its place in the plan when its code is scanned.
    $this->scan = function (string $publicId): void {
        $row = DB::table('whatsapp_channels')->where('public_id', $publicId)->first();
        $this->bridgeCalls($row, 'device', ['state' => 'connected', 'phone' => '9190000001'.random_int(10, 99), 'name' => 'Studio'])->assertOk();
        expect(DB::table('whatsapp_channels')->where('id', $row->id)->value('status'))->toBe('connected');
    };
});

test('the plan decides how many phones can be linked, for each kind on its own', function () {
    $this->signIntoPanel($this->company['user']);
    ($this->planHas)(['whatsapp_qr_limit' => 1, 'whatsapp_api_limit' => 1]);
    $this->whatsAppChannel($this->company);
    $link = fn () => $this->postJson($this->wa.'/connections/link', ['name' => 'Phone']);
    $id = $link()->assertCreated()->assertJsonPath('data.lead_mode', 'default')->json('data.public_id');

    ($this->scan)($id);
    expect($link()->assertConflict()->json('message'))->toContain('Your plan allows 1 QR number.');
    $this->getJson($this->wa.'/connections')->assertOk()
        ->assertJsonPath('allowance.qr', ['included' => true, 'used' => 1, 'limit' => 1, 'full' => true])
        ->assertJsonPath('allowance.official', ['included' => true, 'used' => 1, 'limit' => 1, 'full' => true]);
    $this->get(NUMBERS_PAGE)->assertOk()->assertSee('1 of 1')->assertSee('Number limit reached')->assertSee('data-dialog-open="wa-blocked-qr"', false);

    // Room again after a disconnect, and more room with a larger plan.
    $this->postJson($this->wa.'/connections/'.$id.'/disconnect')->assertOk();
    ($this->scan)($link()->assertCreated()->json('data.public_id'));
    ($this->planHas)(['whatsapp_qr_limit' => 2]);
    ($this->scan)($link()->assertCreated()->json('data.public_id'));
    $link()->assertConflict();
});

test('without a limit in the plan the standard maximum applies', function () {
    $this->signIntoPanel($this->company['user']);
    config(['whatsapp.max_numbers' => 2]);
    foreach ([201, 201, 409] as $status) {
        $answer = $this->postJson($this->wa.'/connections/link', ['name' => 'Phone'])->assertStatus($status);
        if ($status === 201) {
            ($this->scan)($answer->json('data.public_id'));
        }
    }
    ($this->planHas)(['whatsapp_qr_limit' => 3]);
    $this->postJson($this->wa.'/connections/link', ['name' => 'Phone'])->assertCreated();
});

test('a lower limit keeps connected numbers but a disconnected one cannot come back', function () {
    $this->signIntoPanel($this->company['user']);
    ($this->planHas)(['whatsapp_api_limit' => 1]);
    $this->whatsAppChannel($this->company);
    $second = $this->whatsAppChannel($this->company, ['is_default' => false, 'phone' => '+91 90000 00002']);
    $gone = $this->whatsAppChannel($this->company, ['is_default' => false, 'phone' => '+91 90000 00003', 'status' => 'disconnected']);
    Http::fake(['graph.facebook.com/*' => fn ($request) => Http::response(match (true) {
        str_contains($request->url(), 'debug_token') => ['data' => ['is_valid' => true]],
        str_contains($request->url(), '/phone_numbers') => ['data' => [['id' => $second->phone_number_id], ['id' => $gone->phone_number_id]]],
        default => ['id' => '1', 'display_phone_number' => '+91 90000 00002', 'status' => 'CONNECTED'],
    })]);
    $body = fn (object $row) => ['app_id' => '700000000001', 'waba_id' => $row->waba_id, 'phone_number_id' => $row->phone_number_id];

    $this->putJson($this->wa.'/connections/'.$second->public_id.'/credentials', $body($second) + ['lead_mode' => 'auto'])->assertOk()->assertJsonPath('data.lead_mode', 'auto');
    expect($this->putJson($this->wa.'/connections/'.$gone->public_id.'/credentials', $body($gone))->assertConflict()->json('message'))->toContain('1 Business API number');
    expect(DB::table('whatsapp_channels')->where('id', $gone->id)->value('status'))->toBe('disconnected');
});

test('a company cannot move to a plan that allows fewer numbers than it uses', function () {
    $this->whatsAppChannel($this->company);
    $this->whatsAppChannel($this->company, ['is_default' => false, 'phone' => '+91 90000 00002']);
    $target = Plan::factory()->create();
    $target->forceFill(['status' => 'published', 'published_version_id' => $target->latest_version_id])->save();
    $limits = (array) DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->first(['seat_limit', 'project_limit', 'storage_limit_bytes']);
    $set = fn (array $fields) => DB::table('plan_versions')->where('id', $target->latest_version_id)->update($fields + $limits);
    $change = fn () => app(ManageSubscriptions::class)->change($this->company['actor'], $this->company['result']['public_id'] ?? DB::table('tenant_subscriptions')->where('tenant_id', $this->tenantId)->value('public_id'),
        ['action' => 'change_plan', 'revision' => (int) DB::table('tenant_subscriptions')->where('tenant_id', $this->tenantId)->value('revision'), 'plan' => $target->public_id, 'cycle' => 'monthly', 'request_key' => (string) Str::uuid()]);

    $set(['whatsapp_business_api' => true, 'whatsapp_api_limit' => 1]);
    expect($change)->toThrow(PlanConflict::class, 'there are 2 WhatsApp API numbers and this plan allows 1');
    $set(['whatsapp_business_api' => true, 'whatsapp_api_limit' => 2]);
    $change();
    expect((int) DB::table('tenant_subscriptions')->where('tenant_id', $this->tenantId)->value('plan_id'))->toBe((int) $target->id);
});

test('numbers without their own choice follow the workspace setting for new chats', function () {
    $this->signIntoPanel($this->company['user']);
    $follows = $this->whatsAppChannel($this->company, ['lead_mode' => 'default']);
    $asks = $this->whatsAppChannel($this->company, ['lead_mode' => 'ask', 'is_default' => false, 'phone' => '+91 90000 00002', 'app_id' => '700000000002']);
    $leads = fn () => DB::table('leads')->where('tenant_id', $this->tenantId)->count();
    $this->customerWrites($follows, phone: '919812345601');
    expect($leads())->toBe(0);

    DB::table('workspace_settings')->insert(['tenant_id' => $this->tenantId, 'revision' => 4, 'preferences' => json_encode(['brand_name' => 'Kept']), 'updated_by' => $this->company['user']->id, 'created_at' => now(), 'updated_at' => now()]);
    $this->patchJson($this->wa.'/connections/defaults', ['lead_mode' => 'default'])->assertUnprocessable();
    $this->patchJson($this->wa.'/connections/defaults', ['lead_mode' => 'auto'])->assertOk()->assertJsonPath('data.lead_mode', 'auto');
    $saved = DB::table('workspace_settings')->where('tenant_id', $this->tenantId)->first();
    expect($saved->revision)->toBe(5)->and(json_decode($saved->preferences, true)['brand_name'])->toBe('Kept');

    $this->customerWrites($asks, phone: '919812345602');
    expect($leads())->toBe(0);
    $this->customerWrites($follows, phone: '919812345603');
    expect($leads())->toBe(1);
    $this->patchJson($this->wa.'/connections/'.$asks->public_id, ['lead_mode' => 'default'])->assertOk()->assertJsonPath('data.lead_mode', 'default');
    $this->get(NUMBERS_PAGE)->assertOk()->assertSee('Workspace default (lead)');

    $this->signIntoPanel($this->whatsAppMember($this->tenantId, 'sales'));
    $this->patchJson($this->wa.'/connections/defaults', ['lead_mode' => 'ask'])->assertForbidden();
});

test('the platform team sets the limits with a plan version', function () {
    $this->planActor();
    $payload = $this->planPayload();
    $save = fn (array $fields) => $this->postJson('http://admin.atelier.test/api/v1/platform/plans', $fields + ['request_key' => (string) Str::uuid()] + $payload);
    $save(['whatsapp_qr_limit' => 101])->assertUnprocessable()->assertJsonValidationErrors('whatsapp_qr_limit');
    $save(['personal_whatsapp' => true, 'whatsapp_qr_limit' => 3, 'whatsapp_api_limit' => 1])->assertCreated();
    $plan = Plan::where('code', $payload['code'])->sole();
    $version = PlanVersion::findOrFail($plan->latest_version_id);
    expect($version->whatsapp_qr_limit)->toBe(3)->and($version->whatsapp_api_limit)->toBe(1)
        ->and(PlanVersion::whatsAppLabel($version, 'qr'))->toBe('Up to 3 numbers')->and(PlanVersion::whatsAppLabel($version, 'official'))->toBe('No');

    // A later version keeps the limits when nobody changes them.
    $this->patchJson('http://admin.atelier.test/api/v1/platform/plans/'.$plan->public_id, ['request_key' => (string) Str::uuid(), 'revision' => $plan->revision, 'name' => 'Renamed plan'])->assertOk();
    expect(PlanVersion::findOrFail($plan->refresh()->latest_version_id)->whatsapp_qr_limit)->toBe(3);
    $this->get('http://admin.atelier.test/plans')->assertOk()->assertSee('data-plan-qr-numbers', false)->assertSee('name="whatsapp_api_limit"', false);
    $this->get('http://admin.atelier.test/plans/'.$plan->public_id)->assertSuccessful()->assertSee('Up to 3 numbers');
});
