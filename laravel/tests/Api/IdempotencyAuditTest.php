<?php

use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Support\SupportTickets;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('D6-B template writes and replays require current actor authorization after revocation', function (string $change, bool $replay) {
    $studio = $this->entitlementFixture();
    app(TenantContext::class)->set($studio['tenant']->id);
    try {
        $service = app(BoqTemplateService::class);
        $data = ['name' => 'Permission audit', 'kind' => 'template', 'type' => 'project', 'request_key' => (string) Str::uuid()];
        expect(Gate::forUser($studio['user'])->allows('create', BoqCategory::class))->toBeTrue();
        if ($replay) {
            $service->mutateFor($studio['user'], 'create', $data);
        }
        $membership = DB::table('memberships')->where('tenant_id', $studio['tenant']->id)->where('user_id', $studio['user']->id);
        match ($change) {
            'demote' => $membership->update(['role' => 'viewer']),
            'remove' => $membership->delete(),
            'inactive' => DB::table('users')->where('id', $studio['user']->id)->update(['status' => 'suspended']),
        };
        $exception = $change === 'inactive' ? ModelNotFoundException::class : AuthorizationException::class;
        expect(fn () => $service->mutateFor($studio['user'], 'create', $data))->toThrow($exception);
        expect(DB::table('boq_templates')->where('tenant_id', $studio['tenant']->id)->count())->toBe($replay ? 1 : 0);
    } finally {
        app(TenantContext::class)->clear();
    }
})->with(['demote', 'remove', 'inactive'])->with([false, true]);

test('D6-B template HTTP request rechecks permission after its request authorization has passed', function () {
    $studio = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $changed = false;
    DB::listen(function (QueryExecuted $query) use ($studio, &$changed): void {
        if (! $changed && str_contains($query->sql, '`tenants`') && str_contains($query->sql, 'for update')) {
            $changed = true;
            DB::table('memberships')->where('tenant_id', $studio['tenant']->id)->where('user_id', $studio['user']->id)->update(['role' => 'viewer']);
        }
    });
    $this->postJson('http://app.atelier.test/api/v1/boq-templates', ['name' => 'Permission race', 'kind' => 'template', 'type' => 'project', 'request_key' => (string) Str::uuid()])->assertForbidden();
    expect($changed)->toBeTrue();
    expect(DB::table('boq_templates')->where('tenant_id', $studio['tenant']->id)->count())->toBe(0);
});

test('D6-B reordered manual lead retries keep one effect while the same key stays isolated between tenants', function () {
    $first = $this->entitlementFixture();
    $other = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($first['user']);
    $url = 'http://app.atelier.test/api/v1/leads';
    $payload = ['request_key' => (string) Str::uuid(), 'name' => 'D6 replay enquiry', 'phone' => '+910000000020', 'source' => 'manual'];
    $created = $this->postJson($url, $payload)->assertCreated()->json('data.id');
    $retry = array_reverse($payload, true);
    $retry['request_key'] = strtoupper($retry['request_key']);
    $this->postJson($url, $retry)->assertCreated()->assertJsonPath('data.id', $created);
    $this->postJson($url, array_replace($payload, ['name' => 'Altered enquiry']))->assertConflict()->assertJsonPath('code', 'PLAN_CONFLICT');
    expect(DB::table('leads')->where('tenant_id', $first['tenant']->id)->count())->toBe(1);
    expect(DB::table('lead_activity')->where('tenant_id', $first['tenant']->id)->where('kind', 'lead.created')->count())->toBe(1);
    $this->signIntoPanel($other['user']);
    $second = $this->postJson($url, $payload)->assertCreated()->json('data.id');
    expect($second)->not->toBe($created);
    $this->getJson($url.'/'.$created)->assertNotFound();
});

test('D6-B nested map key order replays one calculation but list row order changes conflict without new snapshots', function () {
    $studio = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($studio);
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $url = 'http://app.atelier.test/api/v1/boq-templates/'.$state['scope']['document'].'/lines/'.$state['line']['line'].'/calculation';
    $input = ['request_key' => (string) Str::uuid(), 'revision' => 4, 'method' => 'area_lw', 'dimension_unit' => 'ft',
        'rows' => [['L' => '2', 'W' => '3', 'Q' => '1'], ['L' => '4', 'W' => '2', 'Q' => '1']], 'multiplier' => '1',
        'waste_percent' => '0', 'billable_waste' => false, 'markup_percent' => '0', 'discount_percent' => '0', 'tax_percent' => '0'];
    $created = $this->postJson($url, $input)->assertCreated()->json();
    $reordered = array_reverse($input, true);
    $reordered['rows'] = array_map(fn (array $row) => array_reverse($row, true), $input['rows']);
    $this->postJson($url, $reordered)->assertCreated()->assertJsonPath('calculation', $created['calculation']);
    $this->postJson($url, array_replace($input, ['rows' => array_reverse($input['rows'])]))->assertConflict();
    expect(DB::table('boq_line_calculations')->where('tenant_id', $studio['tenant']->id)->count())->toBe(2);
    expect(DB::table('boq_templates')->where('public_id', $state['scope']['document'])->value('revision'))->toBe(5);
});

test('D6-B ordering retries retain the saved sibling order and altered order cannot reuse the request key', function () {
    $studio = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($studio);
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $url = 'http://app.atelier.test/api/v1/boq-templates/'.$state['scope']['document'];
    $room = $this->postJson($url.'/group', ['name' => 'Second room', 'type' => 'room', 'revision' => 4, 'request_key' => (string) Str::uuid()])->assertOk()->json('group');
    $input = ['request_key' => (string) Str::uuid(), 'revision' => 5, 'kind' => 'groups', 'order' => [$room, $state['room']['group']]];
    $saved = $this->postJson($url.'/order', $input)->assertOk()->json();
    $this->postJson($url.'/order', array_reverse($input, true))->assertOk()->assertJsonPath('revision', $saved['revision']);
    $this->postJson($url.'/order', array_replace($input, ['order' => array_reverse($input['order'])]))->assertConflict();
    $this->getJson($url)->assertOk()->assertJsonPath('groups.0.public_id', $room)->assertJsonPath('groups.1.public_id', $state['room']['group']);
});

test('D6-B interruption before durable ticket event completion rolls back messages outbox and claim then retry succeeds once', function () {
    $studio = $this->entitlementFixture();
    $tenant = $studio['tenant']->id;
    $key = (string) Str::uuid();
    $inject = true;
    DB::listen(function (QueryExecuted $query) use (&$inject, $tenant): void {
        if ($inject && str_starts_with(strtolower($query->sql), 'insert into `support_ticket_events`') && in_array($tenant, $query->bindings, true)) {
            $inject = false;
            throw new RuntimeException('D6 isolated transaction interruption');
        }
    });
    $context = app(TenantContext::class);
    $context->set($tenant);
    try {
        $tickets = app(SupportTickets::class);
        expect(fn () => $tickets->create($studio['user']->id, $key, 'D6 interruption fixture', 'Synthetic message'))->toThrow(RuntimeException::class, 'D6 isolated transaction interruption');
        foreach (['support_tickets', 'support_messages', 'support_ticket_events', 'support_notification_outbox'] as $table) {
            expect(DB::table($table)->where('tenant_id', $tenant)->count())->toBe(0);
        }
        $first = $tickets->create($studio['user']->id, $key, 'D6 interruption fixture', 'Synthetic message');
        expect($tickets->create($studio['user']->id, $key, 'D6 interruption fixture', 'Synthetic message'))->toBe($first);
        expect(fn () => $tickets->create($studio['user']->id, $key, 'Changed message', 'Synthetic message'))->toThrow(PlanConflict::class);
        foreach (['support_tickets', 'support_messages', 'support_ticket_events'] as $table) {
            expect(DB::table($table)->where('tenant_id', $tenant)->count())->toBe(1);
        }
        $events = DB::table('support_notification_outbox')->where('tenant_id', $tenant)->get();
        expect($events)->not->toBeEmpty();
        expect($events->pluck('event_id')->unique())->toHaveCount(1);
    } finally {
        $context->clear();
    }
});
