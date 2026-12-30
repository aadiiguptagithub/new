<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\PanelNotifications;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const BELL_AJAX = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

function bellMember(int $tenantId, string $name): object
{
    $user = User::factory()->create(['name' => $name, 'password' => 'acceptance-test-passphrase']);
    $id = DB::table('memberships')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'user_id' => $user->id,
        'role' => 'sales', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return (object) ['id' => $id, 'user' => $user];
}

function bellLead(array $fixture, string $name, int $assignee): object
{
    app(TenantContext::class)->set($fixture['tenant']->id);
    $lead = app(LeadDirectory::class)->record(['name' => $name, 'phone' => '+9198911'.random_int(10000, 99999), 'source' => 'manual', 'assignee_id' => $assignee], 'manual:'.Str::uuid(), $fixture['user']->id);
    app(TenantContext::class)->clear();

    return $lead;
}

function bellTask(int $tenantId, object $lead, int $assignee, string $kind, DateTimeInterface $at): void
{
    DB::table('lead_tasks')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'lead_id' => $lead->id, 'assignee_id' => $assignee,
        'kind' => $kind, 'state' => 'open', 'starts_at' => $at, 'location' => $kind === 'site_visit' ? 'Andheri West' : null,
        'request_key' => hash('sha256', (string) Str::uuid()), 'request_fingerprint' => hash('sha256', 'bell'), 'created_at' => now(), 'updated_at' => now()]);
}

/**
 * The bell's events, by title. Lines about a lead or visit moving on ("New lead assigned to you", …) are
 * left out here: WorkflowAlertsTest checks those, member by member.
 *
 * @return array<string, array<string, mixed>>
 */
function bellEvents(string $html): array
{
    preg_match('/data-notify-items="([^"]*)"/', $html, $found);
    $events = json_decode(html_entity_decode($found[1] ?? '[]', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);

    return array_column(array_filter($events, fn (array $event): bool => ! str_starts_with($event['key'], 'flow:')), null, 'title');
}

test('a due follow-up and a visit about to start reach the bell of the person they belong to, and nobody else', function () {
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $asha = bellMember($tenantId, 'Asha Sales');
    $bela = bellMember($tenantId, 'Bela Sales');
    $lead = bellLead($fixture, 'Meera Bell', $asha->id);
    bellTask($tenantId, $lead, $asha->id, 'follow_up', now()->subMinutes(2));
    bellTask($tenantId, $lead, $asha->id, 'site_visit', now()->addMinutes(20));
    bellTask($tenantId, bellLead($fixture, 'Later Lead', $asha->id), $asha->id, 'follow_up', now()->addMinutes(10));
    bellTask($tenantId, bellLead($fixture, 'Old Lead', $asha->id), $asha->id, 'follow_up', now()->subHours(5));
    $this->withCredentials();
    $feed = 'http://app.atelier.test/notifications/feed';

    $this->signIntoPanel($asha->user);
    $events = bellEvents($this->withHeaders(BELL_AJAX)->get($feed)->assertOk()->json('html'));
    expect(array_keys($events))->toEqualCanonicalizing(['Call Meera Bell', 'Site visit: Meera Bell', 'Call Old Lead'])
        ->and($events['Call Meera Bell']['alert'])->toBeTrue()
        ->and($events['Site visit: Meera Bell']['meta'])->toBe('Andheri West')
        ->and($events['Call Old Lead']['alert'])->toBeFalse();

    $this->signIntoPanel($bela->user);
    expect(bellEvents($this->withHeaders(BELL_AJAX)->get($feed)->assertOk()->json('html')))->toBe([]);
});

test('questionnaire answers and an opened quotation reach the salesperson and the owner, not another member or studio', function () {
    $fixture = $this->entitlementFixture();
    $other = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $asha = bellMember($tenantId, 'Asha Sales');
    $bela = bellMember($tenantId, 'Bela Sales');
    $state = BoqWorkspaceFixture::make($fixture);
    DB::table('leads')->where('id', $state['lead']->id)->update(['assignee_id' => $asha->id, 'name' => 'Meera Bell']);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    $link = $this->postJson('http://app.atelier.test/leads/'.$state['lead']->public_id.'/call-outcome', ['connection' => 'Connected', 'disposition' => 'Interested', 'notes' => 'Discussed interiors',
        'prepare_questionnaire' => true, 'custom_form_title' => 'Client scope', 'definition' => 'Style | text | required', 'follow_up_preset' => 'none', 'request_key' => (string) Str::uuid()])->assertOk()->json('url');
    $this->withHeaders(['Origin' => 'http://forms.atelier.test'])->postJson('http://forms.atelier.test/q/'.basename(parse_url($link, PHP_URL_PATH)).'/answers',
        ['token' => parse_url($link, PHP_URL_FRAGMENT), 'answers' => ['field_1' => 'Modern']])->assertOk();

    $saved = $this->postJson("http://app.atelier.test/api/v1/boqs/{$state['scope']['document']}/snapshot", ['revision' => 4, 'reason' => 'Quote', 'request_key' => (string) Str::uuid()])->assertOk()->json('version');
    $quote = $this->postJson('http://app.atelier.test/api/v1/quotations', ['version' => $saved, 'request_key' => (string) Str::uuid()])->assertCreated()->json('quotation');
    $share = $this->postJson("http://app.atelier.test/api/v1/quotations/{$quote}/delivery/link", ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertCreated()->json('url');
    $document = 'http://forms.atelier.test/quotation/'.basename(parse_url($share, PHP_URL_PATH)).'/document';
    $key = ['Authorization' => 'Bearer '.parse_url($share, PHP_URL_FRAGMENT)];
    $number = DB::table('boq_quotations')->where('public_id', $quote)->value('number');

    $feed = 'http://app.atelier.test/notifications/feed';
    $this->post($document, [], $key + ['X-Quotation-Preview' => '1'])->assertOk();
    $this->signIntoPanel($asha->user);
    // The Owner sent the quotation: the salesperson hears that it went to their client. The studio's preview is no opening.
    $sent = 'Quotation sent to your client: Meera Bell';
    expect(array_keys(bellEvents($this->withHeaders(BELL_AJAX)->get($feed)->json('html'))))->toEqualCanonicalizing(['Meera Bell filled the questionnaire', $sent]);

    $this->post($document, [], $key)->assertOk();
    $this->post($document, [], $key)->assertOk();
    $titles = ['Meera Bell filled the questionnaire', 'Meera Bell opened quotation '.$number];
    foreach ([$asha->user, $fixture['user']] as $reader) {
        $this->signIntoPanel($reader);
        $events = bellEvents($this->withHeaders(BELL_AJAX)->get($feed)->assertOk()->json('html'));
        expect(array_keys($events))->toEqualCanonicalizing($reader->is($asha->user) ? [...$titles, $sent] : $titles)
            ->and($events[$titles[1]]['meta'])->toBe('Opened 2 times')->and($events[$titles[1]]['alert'])->toBeTrue();
        $this->get('http://app.atelier.test/notifications')->assertOk()->assertSee('Client questionnaires received')->assertSee('Read answers')->assertSee($titles[0]);
    }
    foreach ([$bela->user, $other['user']] as $stranger) {
        $this->signIntoPanel($stranger);
        expect(bellEvents($this->withHeaders(BELL_AJAX)->get($feed)->assertOk()->json('html')))->toBe([]);
    }
});

test('leads that stopped coming in are told before the follow-ups of the day', function () {
    $fixture = $this->integrationFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $owner = (int) DB::table('memberships')->where('tenant_id', $tenantId)->where('role', 'owner')->value('id');
    bellTask($tenantId, bellLead($fixture, 'Meera Bell', $owner), $owner, 'follow_up', now()->subMinutes(2));
    DB::table('integration_connections')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'provider' => 'meta_ads', 'name' => 'Meta Lead Ads', 'status' => 'needs_attention', 'created_at' => now(), 'updated_at' => now()]);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $html = $this->withHeaders(BELL_AJAX)->get('http://app.atelier.test/notifications/feed')->assertOk()->json('html');
    expect(strpos($html, 'Meta Lead Ads needs a new sign-in'))->toBeInt()->toBeLessThan((int) strrpos($html, 'Call Meera Bell'))
        ->and(substr($html, 0, strpos($html, 'Meta Lead Ads needs a new sign-in')))->not->toContain('notify-item-tag">Follow-up due');
});

test('a support message rings on the other side only, and stops when it is read', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $this->post('http://app.atelier.test/support/tickets', ['subject' => 'Invoice copy', 'body' => 'Please send my invoice.', 'request_key' => (string) Str::uuid()])->assertRedirect();
    $ticket = DB::table('support_tickets')->where('tenant_id', $fixture['tenant']->id)->first();
    $title = $fixture['tenant']->name.' wrote in support';
    expect(bellEvents($this->withHeaders(BELL_AJAX)->get('http://app.atelier.test/notifications/feed')->json('html')))->toBe([]);

    $this->signIntoPanel($fixture['actor']);
    $feed = 'http://admin.atelier.test/notifications/feed';
    $events = bellEvents($this->withHeaders(BELL_AJAX)->get($feed)->assertOk()->json('html'));
    expect($events[$title]['meta'])->toBe('Please send my invoice.')->and($events[$title]['alert'])->toBeTrue();
    $this->postJson('http://admin.atelier.test/tickets/'.$ticket->public_id.'/read', ['message' => DB::table('support_messages')->where('ticket_id', $ticket->id)->value('id')])->assertSuccessful();
    expect(bellEvents($this->withHeaders(BELL_AJAX)->get($feed)->json('html')))->not->toHaveKey($title);
    $this->postJson('http://admin.atelier.test/tickets/'.$ticket->public_id.'/reply', ['body' => 'Sent on email.', 'request_key' => (string) Str::uuid()])->assertSuccessful();

    $this->signIntoPanel($fixture['user']);
    expect(array_keys(bellEvents($this->withHeaders(BELL_AJAX)->get('http://app.atelier.test/notifications/feed')->json('html'))))->toBe(['Support replied: Invoice copy']);
});

test('asking the bell keeps a waiting message, does not extend an idle sign-in, and needs a sign-in', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $feed = 'http://app.atelier.test/notifications/feed';
    $this->withHeaders(BELL_AJAX)->get($feed)->assertUnauthorized();

    $this->signIntoPanel($fixture['user']);
    $this->flushHeaders();
    $this->post('http://app.atelier.test/support/tickets', ['subject' => 'Invoice copy', 'body' => 'Please send my invoice.', 'request_key' => (string) Str::uuid()])->assertRedirect();
    $this->get($feed, BELL_AJAX)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    // Neither does the chat's own refresh, a page fetched ahead of a click, or a picture.
    $ticket = DB::table('support_tickets')->where('tenant_id', $fixture['tenant']->id)->value('public_id');
    $this->get('http://app.atelier.test/support/tickets/'.$ticket.'/updates', ['Accept' => 'application/json'])->assertOk();
    $this->get('http://app.atelier.test/notifications', ['X-Panel-Fragment' => '1', 'X-Panel-Prefetch' => '1', 'Accept' => 'text/html'])->assertOk()->assertDontSee('data-toast="status"', false);
    $this->get('http://app.atelier.test/notifications')->assertOk()->assertSee('data-toast="status"', false);
    $this->get('http://app.atelier.test/notifications')->assertOk()->assertDontSee('data-toast="status"', false);

    $idle = Panel::Workspace->idleTimeoutMinutes();
    $this->travel($idle - 1)->minutes();
    $this->get($feed, BELL_AJAX)->assertOk();
    $this->travel(2)->minutes();
    $this->get($feed, BELL_AJAX)->assertUnauthorized();
});

test('the list counts as new only when an item comes or goes, not when its wording changes', function () {
    $first = [['key' => 'quote:1:20261223', 'title' => 'Meera opened quotation Q-1', 'meta' => 'Opened once']];
    $again = [['key' => 'quote:1:20261223', 'title' => 'Meera opened quotation Q-1', 'meta' => 'Opened 4 times']];

    expect(PanelNotifications::signature([]))->toBe('')
        ->and(PanelNotifications::signature($first))->toBe(PanelNotifications::signature($again))
        ->and(PanelNotifications::signature($first))->not->toBe(PanelNotifications::signature([...$first, ['title' => '1 active support conversation']]));

    $total = ['title' => '2 follow-ups & site visits due'];
    $seen = PanelNotifications::signature([...$first, $total]);
    expect(PanelNotifications::isRead([...$again, $total], $seen))->toBeTrue()
        ->and(PanelNotifications::isRead([$total], $seen))->toBeTrue()
        ->and(PanelNotifications::isRead([['key' => 'chat:9', 'title' => 'New'], $total], $seen))->toBeFalse()
        ->and(PanelNotifications::isRead([['title' => '3 follow-ups & site visits due']], $seen))->toBeFalse()
        ->and(PanelNotifications::isRead([$total], null))->toBeFalse();
});
