<?php

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class);

function knowledgeBaseMember(int $tenantId, string $role): User
{
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenantId,
        'user_id' => $user->id,
        'role' => $role,
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user;
}

test('sidebar shows Settings with auto distribution, integrations and the knowledge base inside it', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $this->signIntoPanel($fixture['user']);

    $this->get('http://app.atelier.test/support/help')
        ->assertOk()
        ->assertSeeInOrder([
            'Lead Capture & Channels', 'Popup Form Designs',
            'Settings', 'Team & Roles', 'Auto Distribution', 'Integrations', 'Plan & Billing', 'Knowledge Base',
            'Quick Links', 'Announcements',
        ])
        ->assertDontSee('Account & Billing')
        ->assertDontSee('Account Security')
        ->assertDontSee('Studio Settings')
        ->assertDontSee('Help Center');
});

test('knowledge base lists every area for the owner and no recent support conversations', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $this->signIntoPanel($fixture['user']);

    $this->get('http://app.atelier.test/support/help')
        ->assertOk()
        ->assertSee('Guides for your work')
        ->assertSee('Pick a lead, add rooms or apply a template')
        ->assertSee('Invite co-workers, choose what each role may do')
        ->assertSee('Set rules that give new leads to your team automatically')
        ->assertSee('See your current plan and its limits')
        ->assertSee('Open Support Chat')
        ->assertDontSee('Recent support conversations')
        ->assertDontSee('Why can I not see all the leads in the studio?');
});

test('knowledge base shows a sales user only the screens that role can open', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $sales = knowledgeBaseMember((int) $fixture['tenant']->id, 'sales');
    $this->signIntoPanel($sales);

    $this->get('http://app.atelier.test/support/help')
        ->assertOk()
        ->assertSee('Guides for your work')
        ->assertSee('The leads assigned to you')
        ->assertSee('Track the leads you have completed')
        ->assertSee('Why can I not see all the leads in the studio?')
        // A sales member asks the BOQ team for the BOQ, so the help says how; the BOQ guides are not for them.
        ->assertSee('How does my client get a BOQ and quotation?')
        ->assertDontSee('Pick a lead, add rooms or apply a template')
        ->assertDontSee('How do quotation revisions')
        ->assertDontSee('Who builds the BOQ of a lead?')
        ->assertDontSee('Why can I not send a quotation to the client yet?')
        ->assertDontSee('Invite co-workers, choose what each role may do')
        ->assertDontSee('Set rules that give new leads to your team automatically')
        ->assertDontSee('See your current plan and its limits')
        ->assertDontSee('Open Support Chat');
});

test('knowledge base follows the plan for site visits and the client web link', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $this->signIntoPanel($fixture['user']);
    $version = DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id);

    $version->update(['site_visit' => true, 'boq_pdf_only' => false]);
    $this->get('http://app.atelier.test/support/help')
        ->assertOk()
        ->assertSee('Schedule or reschedule a visit for a lead')
        ->assertSee('How do I know whether a client opened the quotation web link?')
        ->assertDontSee('Your plan sends quotations as a PDF');

    $version->update(['site_visit' => false, 'boq_pdf_only' => true]);
    $this->get('http://app.atelier.test/support/help')
        ->assertOk()
        ->assertDontSee('Schedule or reschedule a visit for a lead')
        ->assertDontSee('How do I know whether a client opened the quotation web link?')
        ->assertSee('Your plan sends quotations as a PDF');
});

test('the help page explains the road from a BOQ request to the quotation to each role in its own words', function (string $role, array $shown) {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $this->signIntoPanel($role === 'owner' ? $fixture['user'] : knowledgeBaseMember((int) $fixture['tenant']->id, $role));
    $page = $this->get('http://app.atelier.test/support/help')->assertOk();

    foreach ([
        'who builds' => 'Who builds the BOQ of a lead?',
        'why not sent' => 'Why can I not send a quotation to the client yet?',
        'revisions' => 'The version already sent stays with the client until V2 is approved and sent',
        'BOQ Builder guide' => 'The BOQ Lead gives each BOQ request to a BOQ Maker.',
        'Quotations guide' => 'send the quotation for review',
        'for Sales' => 'How does my client get a BOQ and quotation?',
    ] as $topic => $text) {
        in_array($topic, $shown, true) ? $page->assertSee($text) : $page->assertDontSee($text);
    }
    // The old wording promised that a new version replaces the sent one at once, and that Sales builds BOQs.
    $page->assertDontSee('replaces the older one')->assertDontSee('convert the BOQ into a quotation');
})->with([
    'the Owner' => ['owner', ['who builds', 'why not sent', 'revisions', 'BOQ Builder guide', 'Quotations guide']],
    'a Manager' => ['manager', ['who builds', 'why not sent', 'revisions', 'BOQ Builder guide', 'Quotations guide']],
    'the BOQ Lead' => ['boq_lead', ['who builds', 'why not sent', 'revisions', 'BOQ Builder guide', 'Quotations guide']],
    'a BOQ Maker' => ['estimator', ['who builds', 'why not sent', 'revisions', 'BOQ Builder guide', 'Quotations guide']],
    'a Sales member' => ['sales', ['for Sales']],
    'a Viewer' => ['viewer', []],
    'a Site Visitor' => ['site_visitor', []],
    'a Site Visitor Lead' => ['site_visitor_lead', []],
]);
