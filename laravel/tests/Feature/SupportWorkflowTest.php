<?php

use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, PlanCatalogue::class);

test('D5-F assignment priority unread cursor and customer closure preserve the thread and reject reopening', function () {
    $studio = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $customer = 'http://app.atelier.test/tickets';
    $this->post($customer, ['subject' => 'Shared workflow', 'body' => 'Customer question', 'request_key' => (string) Str::uuid()])->assertRedirect();
    $ticket = DB::table('support_tickets')->where('tenant_id', $studio['tenant']->id)->first();
    $support = $this->planActor('support');
    $base = 'http://admin.atelier.test/tickets/'.$ticket->public_id;
    $assignee = PlatformUser::factory()->create(['role' => 'support']);
    $this->patch($base.'/metadata', ['priority' => 'urgent', 'assignee' => $assignee->public_id, 'revision' => 1])->assertRedirect();
    $this->patchJson($base.'/metadata', ['priority' => 'low', 'revision' => 1])->assertConflict();
    $this->getJson($base.'/updates')->assertOk()->assertJsonPath('unread', 1)->assertJsonCount(1, 'messages');
    $this->get($base)->assertOk()->assertSee('Mark conversation read');
    expect(DB::table('support_reads')->where('ticket_id', $ticket->id)->count())->toBe(0);
    $first = DB::table('support_messages')->where('ticket_id', $ticket->id)->value('id');
    $this->postJson($base.'/read', ['message' => $first])->assertOk();
    $this->getJson($base.'/updates')->assertOk()->assertJsonPath('unread', 0);
    $reply = ['body' => 'Support <safe> reply', 'request_key' => (string) Str::uuid()];
    $this->post($base.'/reply', $reply)->assertRedirect();
    $this->post($base.'/reply', $reply)->assertRedirect();
    expect(DB::table('support_messages')->where('ticket_id', $ticket->id)->count())->toBe(2);
    $this->signIntoPanel($studio['user']);
    $url = $customer.'/'.$ticket->public_id;
    $this->getJson($url.'/updates?after='.$first)->assertOk()->assertJsonPath('unread', 1)->assertJsonCount(1, 'messages');
    $this->patch($url, ['state' => 'closed', 'revision' => 2])->assertRedirect();
    $this->postJson($url.'/reply', ['body' => 'closed reply', 'request_key' => (string) Str::uuid()])->assertConflict();
    $this->patchJson($url, ['state' => 'open', 'revision' => 3])->assertConflict();
    expect(DB::table('support_tickets')->where('id', $ticket->id)->value('state'))->toBe('closed');
    $this->postJson($url.'/read', ['message' => 99999999])->assertNotFound();
    expect(DB::table('support_ticket_events')->where('ticket_id', $ticket->id)->where('kind', 'state.changed')->count())->toBe(1);
    expect(DB::table('support_notification_outbox')->where('ticket_id', $ticket->id)->count())->toBeGreaterThan(0);
});

test('D5-F foreign polling reads and non-support assignment are denied without leaking other messages', function () {
    $studio = $this->entitlementFixture(false);
    $other = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $this->post('http://app.atelier.test/tickets', ['subject' => 'Private thread', 'body' => 'Private message', 'request_key' => (string) Str::uuid()])->assertRedirect();
    $ticket = DB::table('support_tickets')->where('tenant_id', $studio['tenant']->id)->first();
    $this->signIntoPanel($other['user']);
    $this->getJson('http://app.atelier.test/tickets/'.$ticket->public_id.'/updates')->assertNotFound();
    $this->postJson('http://app.atelier.test/tickets/'.$ticket->public_id.'/read', ['message' => 1])->assertNotFound();
    $this->planActor('support');
    $finance = PlatformUser::factory()->create(['role' => 'finance']);
    $this->patchJson('http://admin.atelier.test/tickets/'.$ticket->public_id.'/metadata', ['revision' => 1, 'priority' => 'high', 'assignee' => $finance->public_id])->assertNotFound();
    $this->getJson('http://admin.atelier.test/tickets/'.$ticket->public_id.'/updates?after=-1')->assertUnprocessable();
    $this->planActor('finance');
    $this->getJson('http://admin.atelier.test/tickets/'.$ticket->public_id.'/updates')->assertForbidden();
});
