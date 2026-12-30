<?php

use App\Support\FriendlyUrl;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, PlanCatalogue::class);

test('support connects both panels, rejects foreign access and handles duplicate replies and reopening', function () {
    $company = $this->entitlementFixture(false);
    $other = $this->entitlementFixture(false);
    $customer = 'http://app.atelier.test/tickets';
    $platform = 'http://admin.atelier.test/tickets';
    $this->withCredentials();
    $this->get($customer)->assertRedirect('http://app.atelier.test/login');
    $this->signIntoPanel($company['user']);
    $form = ['request_key' => (string) Str::uuid(), 'subject' => 'Subscription assistance', 'body' => '<b>Question about plan</b>'];
    $response = $this->post($customer, $form)->assertRedirect();
    $thread = DB::table('support_tickets')->where('tenant_id', $company['tenant']->id)->firstOrFail();
    $response->assertRedirect($customer.'/'.$thread->public_id);
    $this->get('http://app.atelier.test/notifications')->assertOk()->assertSee($form['subject']);
    $this->post($customer, $form)->assertRedirect($customer.'/'.$thread->public_id);
    $this->postJson($customer, array_replace($form, ['subject' => 'Changed']))->assertConflict();
    $this->signIntoPanel($other['user']);
    $this->get($customer)->assertOk()->assertDontSee($form['subject']);
    $this->get('http://app.atelier.test/notifications')->assertOk()->assertDontSee($form['subject']);
    $this->get($customer.'/'.$thread->public_id)->assertNotFound();
    $reply = ['body' => 'Plan support reply', 'request_key' => (string) Str::uuid()];
    $this->post($customer.'/'.$thread->public_id.'/reply', $reply)->assertNotFound();

    $this->planActor('finance');
    $this->get($platform)->assertForbidden();
    $this->planActor('support');
    $url = $platform.'/'.$thread->public_id;
    $this->get($platform.'?state=open')->assertOk()->assertSee($form['subject']);
    $this->get($url)->assertOk()->assertSee($form['body'])->assertDontSee($form['body'], false);
    $readable = $platform.'/'.FriendlyUrl::of('support_tickets', $thread->public_id);
    $this->post($url.'/reply', $reply)->assertRedirect($readable);
    $this->post($url.'/reply', $reply)->assertRedirect($readable);
    $this->patch($url, ['state' => 'closed', 'revision' => 1])->assertRedirect($readable);
    $this->postJson($url.'/reply', array_replace($reply, ['request_key' => (string) Str::uuid()]))->assertConflict();
    $this->patchJson($url, ['state' => 'open', 'revision' => 1])->assertConflict();
    $this->patch($url, ['state' => 'open', 'revision' => 2])->assertRedirect($readable);
    $this->signIntoPanel($company['actor']);
    $this->get('http://admin.atelier.test/companies/'.$company['tenant']->public_id.'?tab=support')->assertOk()->assertSee($form['subject']);
    $this->get('http://admin.atelier.test/companies/'.$other['tenant']->public_id.'?tab=support')->assertOk()->assertDontSee($form['subject']);
    $this->get('http://admin.atelier.test/renewals')->assertOk()
        ->assertViewHas('openTickets', DB::table('support_tickets')->where('state', 'open')->count());
    $this->signIntoPanel($company['user']);
    $this->get($customer.'/'.$thread->public_id)->assertOk()->assertSee($reply['body']);
    expect(DB::table('support_messages')->where('ticket_id', $thread->id)->count())->toBe(2);
});

test('help center and whatsapp-style support chat work across workspace and saas admin with strict security', function () {
    $studio = $this->entitlementFixture(false);
    $foreignStudio = $this->entitlementFixture(false);
    $this->withCredentials();

    $this->signIntoPanel($studio['user']);

    // Help Center renders workflow cards and direct Support Chat CTAs
    $this->get('http://app.atelier.test/support/help')
        ->assertOk()
        ->assertSee('Knowledge Base')
        ->assertSee('Guides for your work')
        ->assertSee('Open Support Chat');

    // Create a new support chat on friendly `/support/tickets` with XSS attempt in subject & body
    $createPayload = [
        'request_key' => (string) Str::uuid(),
        'subject' => 'GST & Quotation <img src=x onerror=alert(1)>',
        'body' => '<script>alert("xss-studio")</script> Need Studio Pro plan help',
    ];
    $created = $this->post('http://app.atelier.test/support/tickets', $createPayload)->assertRedirect();
    $ticket = DB::table('support_tickets')->where('tenant_id', $studio['tenant']->id)->firstOrFail();
    $friendlyId = (string) $ticket->url_reference;
    $chatUrl = 'http://app.atelier.test/support/tickets/'.$friendlyId;
    $created->assertRedirect($chatUrl);

    // 2-pane WhatsApp chat renders escaped subject/body (never raw executable tags)
    $this->get('http://app.atelier.test/support/tickets?q=GST')
        ->assertOk()
        ->assertSee('Support Chats')
        ->assertSee(e($createPayload['subject']), false)
        ->assertDontSee('<img src=x onerror=alert(1)>', false);

    $this->get($chatUrl)
        ->assertOk()
        ->assertSee('sc-shell', false)
        ->assertSee($createPayload['body'])
        ->assertDontSee('<script>alert("xss-studio")</script>', false);

    // Instant JSON reply from Studio composer works and returns structured chat bubble payload
    $firstReplyKey = (string) Str::uuid();
    $jsonReply = $this->postJson($chatUrl.'/reply', [
        'request_key' => $firstReplyKey,
        'body' => 'Sending follow-up screenshot note <b>escaped</b>',
    ])->assertOk()
        ->assertJsonPath('sent', true)
        ->assertJsonPath('message.from_support', false)
        ->json('message');

    expect($jsonReply['id'])->toBeGreaterThan(0)
        ->and($jsonReply['body'])->toBe('Sending follow-up screenshot note <b>escaped</b>');

    // Replaying same request_key with tampered body is rejected with 409 Conflict
    $this->postJson($chatUrl.'/reply', [
        'request_key' => $firstReplyKey,
        'body' => 'Tampered payload',
    ])->assertConflict();

    // Foreign studio cannot read, poll, mark read, or reply on Studio A's friendly chat URL
    $this->signIntoPanel($foreignStudio['user']);
    $this->get($chatUrl)->assertNotFound();
    $this->getJson($chatUrl.'/updates?after=0')->assertNotFound();
    $this->postJson($chatUrl.'/read', ['message' => $jsonReply['id']])->assertNotFound();
    $this->postJson($chatUrl.'/reply', [
        'request_key' => (string) Str::uuid(),
        'body' => 'Cross-tenant injection attempt',
    ])->assertNotFound();

    // SaaS Super Admin / Support desk sees studio company badge, searches by studio name, assigns & replies via JSON
    $supportStaff = $this->planActor('support');
    $adminListUrl = 'http://admin.atelier.test/tickets';
    $adminChatUrl = 'http://admin.atelier.test/tickets/'.FriendlyUrl::id($ticket->public_id, $studio['tenant']->name, $ticket->subject);

    $this->get($adminListUrl.'?q='.urlencode($studio['tenant']->name))
        ->assertOk()
        ->assertSee('Customer Support Desk')
        ->assertSee($studio['tenant']->name);

    $this->get($adminChatUrl)
        ->assertOk()
        ->assertSee($studio['tenant']->name)
        ->assertSee('Assigned support staff')
        ->assertDontSee('<script>alert("xss-studio")</script>', false);

    $adminMsg = $this->postJson($adminChatUrl.'/reply', [
        'request_key' => (string) Str::uuid(),
        'body' => 'Hello from SaaS Support! Upgraded quota verified.',
    ])->assertOk()
        ->assertJsonPath('sent', true)
        ->assertJsonPath('message.from_support', true)
        ->json('message');

    // Studio live poll receives Support's message with sender metadata & unread count, then acknowledges read receipt
    $this->signIntoPanel($studio['user']);
    $this->getJson($chatUrl.'/updates?after='.$jsonReply['id'])
        ->assertOk()
        ->assertJsonPath('unread', 1)
        ->assertJsonCount(1, 'messages')
        ->assertJsonPath('messages.0.from_support', true)
        ->assertJsonPath('messages.0.body', 'Hello from SaaS Support! Upgraded quota verified.');

    $this->postJson($chatUrl.'/read', ['message' => $adminMsg['id']])
        ->assertOk()
        ->assertJsonPath('read', true);

    $this->getJson($chatUrl.'/updates?after='.$adminMsg['id'])
        ->assertOk()
        ->assertJsonPath('unread', 0)
        ->assertJsonCount(0, 'messages');

    // Help Center now reflects active open support chat
    $this->get('http://app.atelier.test/support/help')
        ->assertOk()
        ->assertSee('1 open chat')
        ->assertDontSee('Recent support conversations');

    expect($supportStaff->id)->toBeGreaterThan(0);
});
