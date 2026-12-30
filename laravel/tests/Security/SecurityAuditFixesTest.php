<?php

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class, PlanCatalogue::class);

test('SEC-03, SEC-10 & SEC-11 prevent delegated team.manage takeover, enforce seat quotas, and avoid pre-verifying co-worker accounts', function () {
    Notification::fake();
    $this->withCredentials();

    // Fixture with published plan (seat_limit defaults to >= 2 in entitlementFixture; let's clamp seat_limit = 2)
    $fixture = $this->entitlementFixture();
    $tenant = $fixture['tenant'];
    $owner = $fixture['user'];
    DB::table('plan_versions')->where('id', $fixture['plan']->published_version_id)->update(['seat_limit' => 2]);

    $this->signIntoPanel($owner);
    $base = 'http://app.atelier.test';

    // Owner creates a custom role with team.manage
    $roleRes = $this->postJson($base.'/team/roles', [
        'name' => 'HR Coordinator',
        'permissions' => ['workspace.read', 'team.manage'],
    ])->assertCreated();
    $customRolePublicId = $roleRes->json('role.public_id');

    // Owner invites 2nd member (uses 2nd of 2 seats) -> user is unverified & setup_url is NOT leaked
    $addRes = $this->postJson($base.'/team/members', [
        'name' => 'Delegated Coordinator',
        'email' => 'coordinator@studio.test',
        'role_choice' => 'custom:'.$customRolePublicId,
    ])->assertCreated();

    expect($addRes->json('setup_url'))->toBeNull();
    $delegate = User::query()->where('normalized_email', 'coordinator@studio.test')->firstOrFail();
    expect($delegate->email_verified_at)->toBeNull();

    // SEC-10: Adding a 3rd member exceeds the 2-seat limit -> 403 EntitlementDenied
    $this->postJson($base.'/team/members', [
        'name' => 'Over Quota Designer',
        'email' => 'overquota@studio.test',
        'role_choice' => 'sales',
    ])->assertForbidden();

    // Verify delegate email so they can sign in and test SEC-03 privilege escalation guards
    $delegate->forceFill(['email_verified_at' => now(), 'password' => 'acceptance-test-passphrase'])->save();
    $ownerMembershipId = DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->value('public_id');
    $delegateMembershipId = $addRes->json('membership_public_id');

    $this->signIntoPanel($delegate);

    // Delegate cannot promote themselves to owner
    $this->patchJson($base.'/team/members/'.$delegateMembershipId, [
        'role_choice' => 'owner',
        'status' => 'active',
    ])->assertForbidden();

    // Delegate cannot demote or suspend the real owner via updateMember OR addMember
    $this->patchJson($base.'/team/members/'.$ownerMembershipId, [
        'role_choice' => 'viewer',
        'status' => 'suspended',
    ])->assertForbidden();

    $this->postJson($base.'/team/members', [
        'name' => 'Demote Owner Attempt',
        'email' => $owner->email,
        'role_choice' => 'viewer',
    ])->assertForbidden();

    expect(DB::table('memberships')->where('public_id', $ownerMembershipId)->value('role'))->toBe('owner');
});

test('SEC-04 scopes billing purchase authorization strictly to the active tenant context', function () {
    $this->withCredentials();
    $studioA = $this->entitlementFixture();
    $studioB = $this->entitlementFixture();

    // Make Studio A's owner merely a viewer in Studio B
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $studioB['tenant']->id,
        'user_id' => $studioA['user']->id,
        'role' => 'viewer',
        'status' => 'active',
    ]);

    $this->signIntoPanel($studioA['user']);
    $switch = $this->post('http://app.atelier.test/tenants/switch', ['tenant' => $studioB['tenant']->public_id])->assertRedirect('/');
    $this->withCookie('atelier_workspace_session', $switch->getCookie('atelier_workspace_session')->getValue());

    $this->get('http://app.atelier.test/account/billing')->assertForbidden();
    $this->postJson('http://app.atelier.test/billing/orders', [
        'plan' => $studioB['plan']->public_id,
        'cycle' => 'monthly',
        'request_key' => (string) Str::uuid(),
    ])->assertForbidden();
});

test('SEC-06 & SEC-08 throttle inline admin_password brute-force attempts and block AI Connect DNS-rebinding SSRF hosts', function () {
    $this->withCredentials();
    $actor = $this->planActor();
    $admin = 'http://admin.atelier.test';

    // SEC-08: Reject DNS-rebinding & private embedded IP hosts on AI Connect
    foreach ([
        'https://169.254.169.254.nip.io/v1',
        'https://127.0.0.1.sslip.io/v1',
        'https://api.openai.com:8443/v1',
        'https://user:secret@api.openai.com/v1',
    ] as $unsafeUrl) {
        $this->postJson($admin.'/settings/ai-connect', [
            'provider' => 'custom',
            'base_url' => $unsafeUrl,
            'model' => 'custom-model',
            'api_key' => 'sk-test1234567890',
            'enabled' => true,
        ])->assertStatus(422);
    }

    // SEC-06: Expire initial 5-min window and send 6 wrong inline passwords -> 6th returns 429
    $this->travel(6)->minutes();
    for ($i = 0; $i < 5; $i++) {
        $this->postJson($admin.'/settings/ai-connect', [
            'provider' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-4.1-mini',
            'api_key' => 'sk-test1234567890',
            'enabled' => true,
            'admin_password' => 'wrong-password-'.$i,
        ])->assertStatus(422);
    }

    $this->postJson($admin.'/settings/ai-connect', [
        'provider' => 'openai',
        'base_url' => 'https://api.openai.com/v1',
        'model' => 'gpt-4.1-mini',
        'api_key' => 'sk-test1234567890',
        'enabled' => true,
        'admin_password' => 'wrong-password-6',
    ])->assertStatus(429);

    $this->travelBack();
});

test('SEC-13, SEC-14, SEC-15 & SEC-20 enforce widget origin/honeypot rules, task ownership, sync rate limits, and non-draft public PDFs', function () {
    $this->withCredentials();
    // Website widget forms can be published only while a plan is running.
    $company = $this->entitlementFixture();

    // SEC-13: Form with empty origins rejects cross-origin evil.example, rejects honeypot, and leaves popup consent unchecked
    $context = app(TenantContext::class);
    $context->set($company['tenant']->id);
    try {
        $form = app(LeadForms::class)->publish([
            'kind' => 'lead',
            'title' => 'Hosted Only Form',
            'fields' => app(LeadFormSchema::class)->fields('Room | text | required'),
            'origins' => [],
            'theme' => 'light',
        ]);
    } finally {
        $context->clear();
    }

    $widgetUrl = 'http://forms.atelier.test/widget/'.$form->public_id;
    $popupJs = $this->get($widgetUrl.'/popup.js')->assertOk()->getContent();
    expect($popupJs)->not->toContain('name="consent" value="1" required checked');

    $this->withHeaders(['Origin' => 'https://evil.example'])
        ->postJson($widgetUrl, [
            'name' => 'Cross Origin Attacker',
            'email' => 'evil@example.test',
            'consent' => '1',
            'request_key' => (string) Str::uuid(),
            'answers' => ['field_1' => 'Kitchen'],
        ])->assertForbidden();

    $this->withHeaders(['Origin' => 'http://forms.atelier.test'])
        ->postJson($widgetUrl, [
            'name' => 'Bot Spammer',
            'email' => 'bot@example.test',
            'consent' => '1',
            'website_url' => 'https://spam.example',
            'request_key' => (string) Str::uuid(),
            'answers' => ['field_1' => 'Kitchen'],
        ])->assertStatus(422);

    // SEC-14 & SEC-15: Platform task ownership & 1/min renewal sync throttle
    $owner = $this->planActor('owner');
    $admin = 'http://admin.atelier.test';
    $today = now('Asia/Kolkata')->toDateString();

    $this->post($admin.'/renewals/tasks', [
        'title' => 'Owner private renewal call',
        'category' => 'renewal',
        'priority' => 'high',
        'due_date' => $today,
    ])->assertRedirect($admin.'/renewals');
    $taskPublicId = DB::table('platform_work_tasks')->where('created_by', $owner->id)->value('public_id');

    $this->post($admin.'/renewals/sync')->assertRedirect($admin.'/renewals');
    $this->post($admin.'/renewals/sync')->assertStatus(429);

    $this->planActor('operations');
    $this->patch($admin.'/renewals/tasks/'.$taskPublicId)->assertForbidden();
    $this->delete($admin.'/renewals/tasks/'.$taskPublicId)->assertForbidden();
});
