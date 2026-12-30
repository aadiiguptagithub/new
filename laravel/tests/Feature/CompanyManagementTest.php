<?php

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Identity\Notifications\AccountInvitation;
use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Platform\Jobs\ScanCompanyDocument;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, EntitlementFixture::class, PlanCatalogue::class);

function companyPayload(): array
{
    return ['request_key' => (string) Str::uuid(), 'name' => 'Verification Studio '.Str::random(12), 'slug' => 'verified-'.strtolower((string) Str::ulid()),
        'contact_name' => 'Studio Owner', 'contact_email' => Str::random(16).'@example.test', 'city' => 'Delhi'];
}

test('S01 one owner invitation creates one verified identity on the correct host and cannot replay', function () {
    Notification::fake();
    $this->planActor();
    $url = 'http://admin.atelier.test/api/v1/platform/companies';
    $payload = companyPayload();
    $company = $this->withCredentials()->postJson($url, $payload)->assertCreated()->json('company');
    $this->postJson($url, $payload)->assertCreated()->assertJsonPath('company', $company);
    $this->postJson($url, $payload + ['role' => 'finance'])->assertUnprocessable();
    $this->get('http://admin.atelier.test/companies?search='.rawurlencode($payload['name']))->assertOk()->assertSee($payload['name']);
    $directory = $this->get('http://admin.atelier.test/companies/export?search='.rawurlencode($payload['name']))
        ->assertOk()->assertDownload('companies.csv')->streamedContent();
    expect($directory)->toContain($payload['name'])->not->toContain($payload['contact_email']);
    $emptyDirectory = $this->get('http://admin.atelier.test/companies/export?search=unmatched-'.$company)
        ->assertOk()->assertDownload('companies.csv')->streamedContent();
    expect($emptyDirectory)->not->toContain($payload['name']);
    $this->get('http://admin.atelier.test/companies/'.$company)->assertOk()->assertSee('Company memberships');
    Notification::assertSentOnDemandTimes(AccountInvitation::class, 1);
    $link = null;
    Notification::assertSentOnDemand(AccountInvitation::class, function ($notification, $channels, $recipient) use (&$link) {
        $link = $notification->toMail($recipient)->actionUrl;

        return $notification->panel === Panel::Workspace;
    });
    [$invitation, $token] = explode('#', $link, 2);
    expect(parse_url($invitation, PHP_URL_HOST))->toBe('app.atelier.test');
    expect(DB::table('account_invitations')->value('token_hash'))->not->toBe($token);
    $this->get(str_replace('app.atelier.test', 'admin.atelier.test', $invitation))->assertNotFound();
    $this->get($invitation)->assertOk()->assertDontSee($token);
    $password = Str::random(32);
    $body = ['invitation_token' => $token, 'password' => $password, 'password_confirmation' => $password];
    $this->postJson($invitation, $body + ['role' => 'manager'])->assertUnprocessable();
    $this->postJson($invitation, array_replace($body, ['invitation_token' => str_repeat('a', 64)]))->assertNotFound();
    $this->post($invitation, $body)->assertRedirect('http://app.atelier.test/login');
    $this->post($invitation, $body)->assertNotFound();
    $account = User::where('normalized_email', strtolower($payload['contact_email']))->firstOrFail();
    expect($account->hasVerifiedEmail())->toBeTrue();
    $this->signIntoPanel($account, $password);
    $this->getJson('http://app.atelier.test/api/v1/context')->assertOk()->assertExactJson(['tenant' => $company, 'role' => 'owner']);
});

test('onboarding saves a profile, assigns a published trial and stages private documents only once', function () {
    Notification::fake();
    Queue::fake([ScanCompanyDocument::class]);
    Storage::fake('company-documents');
    expect(app(CompanyDocumentScanner::class)->configured())->toBeTrue('Fresh ClamAV definitions are required for onboarding verification.');
    ['actor' => $actor, 'plan' => $plan] = $this->entitlementFixture(false);
    $this->signIntoPanel($actor);
    $this->withCredentials();
    $url = 'http://admin.atelier.test/companies';
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=', true);
    $payload = companyPayload() + ['plan' => $plan->public_id, 'cycle' => 'annual', 'initial_status' => 'trial', 'business_type' => 'architect',
        'business_address' => 'Verification street', 'registration_reference' => 'REG-TEST', 'gstin' => '27aaaaa0000a1z5', 'onboarding_notes' => 'Sample note'];
    $response = $this->post($url, $payload + ['documents' => ['business_registration' => UploadedFile::fake()->createWithContent('registration.png', $png)]], ['Accept' => 'application/json'])->assertCreated();
    $company = Tenant::where('public_id', $response->json('company'))->firstOrFail();
    $this->post($url, $payload + ['documents' => ['business_registration' => UploadedFile::fake()->createWithContent('resubmitted.png', $png)]], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('company', $company->public_id);
    $this->assertDatabaseHas('tenants', ['id' => $company->id, 'gstin' => '27AAAAA0000A1Z5', 'business_type' => 'architect']);
    $this->assertDatabaseHas('tenant_subscriptions', ['tenant_id' => $company->id, 'status' => 'trial', 'cycle' => 'annual', 'plan_version_id' => $plan->published_version_id]);
    $document = DB::table('company_documents')->where('tenant_id', $company->id)->where('onboarding_type', 'business_registration')->firstOrFail();
    expect($document->state)->toBe('quarantine');
    Queue::assertPushed(ScanCompanyDocument::class, 1);
    Notification::assertSentOnDemandTimes(AccountInvitation::class, 1);
    $this->get($url.'/'.$company->public_id.'/documents/'.$document->public_id)->assertNotFound();
    $this->get($url.'/'.$company->public_id)->assertOk()->assertSee('Awaiting scan');

    $paid = companyPayload() + ['plan' => $plan->public_id, 'cycle' => 'monthly', 'initial_status' => 'active'];
    $this->postJson($url, $paid)->assertUnprocessable()->assertJsonValidationErrors('initial_status');
    $this->assertDatabaseMissing('tenants', ['slug' => $paid['slug']]);

    DB::table('plan_versions')->where('id', $plan->published_version_id)->update(['monthly_amount_minor' => 0]);
    $free = companyPayload() + ['plan' => $plan->public_id, 'cycle' => 'monthly', 'initial_status' => 'active'];
    $freeCompany = $this->postJson($url, $free)->assertCreated()->json('company');
    $freeTenant = Tenant::where('public_id', $freeCompany)->firstOrFail();
    $this->assertDatabaseHas('tenant_subscriptions', ['tenant_id' => $freeTenant->id, 'status' => 'active', 'plan_version_id' => $plan->published_version_id]);
    $this->assertDatabaseMissing('subscription_period_grants', ['tenant_id' => $freeTenant->id]);
    $this->get($url.'/'.$freeTenant->public_id.'?tab=billing')->assertOk()->assertSee('SaaS invoices')->assertSee('company='.$freeTenant->public_id);
    $this->get('http://admin.atelier.test/subscriptions?company='.$freeTenant->public_id)->assertOk()->assertSee($freeTenant->name)->assertDontSee($company->name);
    $this->get('http://admin.atelier.test/invoices?company='.$freeTenant->public_id)->assertOk()->assertSee('No settled subscription payments yet.');
    $this->get('http://admin.atelier.test/payments/manual?company='.$freeTenant->public_id)->assertOk()->assertSee('No paid subscription is available for payment recording.');
});

test('S01 old invitations expire, company changes are revision guarded, and suspension revokes workspace access', function () {
    Notification::fake();
    $this->planActor();
    $url = 'http://admin.atelier.test/api/v1/platform/companies';
    $payload = companyPayload();
    $id = $this->withCredentials()->postJson($url, $payload)->assertCreated()->json('company');
    $record = DB::table('account_invitations')->where('email', strtolower($payload['contact_email']))->firstOrFail();
    DB::table('account_invitations')->where('id', $record->id)->update(['expires_at' => now()->subSecond()]);
    $this->get('http://app.atelier.test/invitations/'.$record->public_id)->assertNotFound();
    $this->patchJson($url.'/'.$id, array_replace($payload, ['request_key' => (string) Str::uuid(), 'revision' => 99]))->assertUnprocessable(); // stable slug cannot be edited
    unset($payload['slug']);
    $change = array_replace($payload, ['request_key' => (string) Str::uuid(), 'revision' => 1, 'city' => 'Pune']);
    $this->patchJson($url.'/'.$id, $change)->assertOk()->assertJsonPath('revision', 2);
    $this->patchJson($url.'/'.$id, array_replace($change, ['request_key' => (string) Str::uuid()]))->assertConflict();
    $company = Tenant::where('public_id', $id)->firstOrFail();
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    DB::table('memberships')->insert(['tenant_id' => $company->id, 'user_id' => $user->id, 'public_id' => (string) Str::ulid(), 'role' => 'viewer', 'status' => 'active']);
    $this->signIntoPanel($user);
    $this->getJson('http://app.atelier.test/api/v1/context')->assertOk();
    $this->get('http://app.atelier.test/account/workspaces')->assertOk();
    $this->postJson($url.'/'.$id.'/status', ['request_key' => (string) Str::uuid(), 'revision' => 2, 'status' => 'suspended'])->assertOk();
    $this->getJson('http://app.atelier.test/api/v1/context')->assertUnauthorized();
    $this->postJson($url.'/'.$id.'/status', ['request_key' => (string) Str::uuid(), 'revision' => 3, 'status' => 'active'])->assertOk();
    $this->getJson($url.'?status=active&search='.rawurlencode($payload['name']).'&per_page=1')->assertOk()->assertJsonPath('per_page', 1)->assertJsonPath('data.0.public_id', $id);
    $this->getJson($url.'?per_page=101')->assertUnprocessable();
    expect(DB::table('platform_audit_events')->where('tenant_id', $company->id)->count())->toBe(5);
});

test('S01 support cannot browse companies and operations cannot escalate company membership', function () {
    $url = 'http://admin.atelier.test/api/v1/platform/companies';
    $this->planActor('support');
    $this->withCredentials()->getJson($url)->assertForbidden();
    $this->planActor('operations');
    $this->getJson($url)->assertOk();
    $company = (string) Str::ulid();
    $this->patchJson($url.'/'.$company.'/members/'.Str::ulid(), ['request_key' => (string) Str::uuid(), 'revision' => 1, 'role' => 'manager', 'status' => 'active'])->assertForbidden();
});

test('S01 a scoped role change revokes existing sessions and cannot modify another company member', function () {
    $this->planActor();
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $company = Tenant::create(['name' => 'Scoped company', 'slug' => 'scoped-'.Str::ulid()]);
    $foreign = Tenant::create(['name' => 'Other company', 'slug' => 'foreign-'.Str::ulid()]);
    $member = (string) Str::ulid();
    foreach ([[$company, $member], [$foreign, (string) Str::ulid()]] as [$tenant, $id]) {
        DB::table('memberships')->insert(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'public_id' => $id, 'role' => 'sales', 'status' => 'active']);
    }
    $this->signIntoPanel($user);
    $context = 'http://app.atelier.test/api/v1/context';
    $admin = 'http://admin.atelier.test/api/v1/platform/companies/';
    $this->withCredentials()->getJson($context)->assertOk()->assertJsonPath('role', 'sales');
    $payload = ['request_key' => (string) Str::uuid(), 'revision' => 1, 'role' => 'viewer', 'status' => 'active'];
    $this->patchJson($admin.$foreign->public_id.'/members/'.$member, $payload)->assertNotFound();
    $this->patchJson($admin.$company->public_id.'/members/'.$member, $payload)->assertOk();
    $this->getJson($context)->assertUnauthorized();
    $this->assertDatabaseHas('memberships', ['public_id' => $member, 'role' => 'viewer']);
    $this->assertDatabaseHas('memberships', ['tenant_id' => $foreign->id, 'role' => 'sales']);
    expect(DB::table('platform_audit_events')->where('tenant_id', $company->id)->where('action', 'company.member-updated')->count())->toBe(1);
});

test('S01 reissuing an owner invitation invalidates the old link and replays without a third delivery', function () {
    Notification::fake();
    $this->planActor();
    $url = 'http://admin.atelier.test/api/v1/platform/companies';
    $payload = companyPayload();
    $company = $this->withCredentials()->postJson($url, $payload)->assertCreated()->json('company');
    $old = DB::table('account_invitations')->where('email', strtolower($payload['contact_email']))->firstOrFail();
    $replacement = ['request_key' => (string) Str::uuid(), 'revision' => 1];
    $this->postJson($url.'/'.$company.'/invitation', $replacement)->assertOk()->assertJsonPath('revision', 2);
    $this->postJson($url.'/'.$company.'/invitation', $replacement)->assertOk()->assertJsonPath('revision', 2);
    $this->get('http://app.atelier.test/invitations/'.$old->public_id)->assertNotFound();
    expect(DB::table('account_invitations')->where('email', strtolower($payload['contact_email']))->whereNull('revoked_at')->count())->toBe(1);
    Notification::assertSentOnDemandTimes(AccountInvitation::class, 2);
});

test('S01 changing the company contact supersedes the prior owner invitation only for that company', function () {
    Notification::fake();
    $this->planActor();
    $url = 'http://admin.atelier.test/api/v1/platform/companies';
    $payload = companyPayload();
    $company = $this->withCredentials()->postJson($url, $payload)->assertCreated()->json('company');
    $other = array_replace(companyPayload(), ['contact_email' => $payload['contact_email']]);
    $otherCompany = $this->postJson($url, $other)->assertCreated()->json('company');
    $contactInvitations = DB::table('account_invitations')->where('email', strtolower($payload['contact_email']))
        ->pluck('public_id', 'tenant_id');
    $companies = Tenant::whereIn('public_id', [$company, $otherCompany])->pluck('id', 'public_id');
    $oldInvite = $contactInvitations[$companies[$company]];

    unset($payload['slug']);
    $payload = array_replace($payload, ['request_key' => (string) Str::uuid(), 'revision' => 1, 'city' => 'Pune']);
    $this->patchJson($url.'/'.$company, $payload)->assertOk()->assertJsonPath('revision', 2);
    $this->get('http://app.atelier.test/invitations/'.$oldInvite)->assertOk();
    $newEmail = fake()->unique()->safeEmail();
    $this->patchJson($url.'/'.$company, array_replace($payload, [
        'request_key' => (string) Str::uuid(), 'revision' => 2, 'contact_email' => $newEmail,
    ]))->assertOk()->assertJsonPath('revision', 3);
    expect(DB::table('account_invitations')->where('public_id', $oldInvite)->value('revoked_at'))->not->toBeNull();
    $this->get('http://app.atelier.test/invitations/'.$oldInvite)->assertNotFound();
    $this->get('http://app.atelier.test/invitations/'.$contactInvitations[$companies[$otherCompany]])->assertOk();

    $legacyToken = bin2hex(random_bytes(32));
    DB::table('account_invitations')->where('public_id', $oldInvite)->update(['revoked_at' => null, 'token_hash' => hash('sha256', $legacyToken)]);
    $legacyLink = 'http://app.atelier.test/invitations/'.$oldInvite;
    $password = Str::random(32);
    $this->get($legacyLink)->assertNotFound();
    $this->post($legacyLink, ['invitation_token' => $legacyToken, 'password' => $password, 'password_confirmation' => $password])->assertNotFound();

    $this->postJson($url.'/'.$company.'/invitation', ['request_key' => (string) Str::uuid(), 'revision' => 3])->assertOk();
    $link = null;
    Notification::assertSentOnDemand(AccountInvitation::class, function ($notification, $channels, $recipient) use ($newEmail, &$link) {
        if ($recipient->routeNotificationFor('mail') !== strtolower($newEmail)) {
            return false;
        }
        $link = $notification->toMail($recipient)->actionUrl;

        return true;
    });
    [$invitation, $token] = explode('#', $link, 2);
    $this->post($invitation, ['invitation_token' => $token, 'password' => $password, 'password_confirmation' => $password])
        ->assertRedirect('http://app.atelier.test/login');
    $member = User::where('normalized_email', strtolower($newEmail))->firstOrFail();
    $this->assertDatabaseHas('memberships', ['tenant_id' => $companies[$company], 'user_id' => $member->id, 'role' => 'owner']);
    expect(DB::table('memberships')->where('tenant_id', $companies[$company])->where('role', 'owner')->count())->toBe(1);
});

test('S01 suspending and reactivating a subscribed member releases and reclaims exactly one seat', function () {
    ['actor' => $actor, 'tenant' => $tenant, 'payload' => $trial] = $this->entitlementFixture(false);
    $user = User::factory()->create();
    $member = (string) Str::ulid();
    DB::table('memberships')->insert(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'public_id' => $member, 'role' => 'sales', 'status' => 'active']);
    app(ManageSubscriptions::class)->startTrial($actor, $trial);
    $this->signIntoPanel($actor);
    $url = 'http://admin.atelier.test/api/v1/platform/companies/'.$tenant->public_id.'/members/'.$member;
    $usage = fn () => DB::table('entitlement_usage')->where('tenant_id', $tenant->id)->where('resource', 'seats')->value('used');
    expect($usage())->toBe(2);
    $suspend = ['request_key' => (string) Str::uuid(), 'revision' => 1, 'role' => 'sales', 'status' => 'suspended'];
    $this->withCredentials()->patchJson($url, $suspend)->assertOk()->assertJsonPath('revision', 2);
    $this->patchJson($url, $suspend)->assertOk()->assertJsonPath('revision', 2);
    expect($usage())->toBe(1);
    $this->patchJson($url, array_replace($suspend, ['request_key' => (string) Str::uuid(), 'revision' => 2, 'status' => 'active']))->assertOk()->assertJsonPath('revision', 3);
    expect($usage())->toBe(2);
    $this->assertDatabaseHas('memberships', ['public_id' => $member, 'status' => 'active', 'quota_reference' => 'membership:'.$member.':2']);
});

test('S04 renders company history timeline and gates member login IDs behind SaaS Admin password confirmation', function () {
    ['actor' => $actor, 'tenant' => $tenant, 'user' => $owner] = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($actor);

    $accessUrl = 'http://admin.atelier.test/companies/'.$tenant->public_id.'?tab=access';
    $revealUrl = 'http://admin.atelier.test/companies/'.$tenant->public_id.'/reveal-access';

    $this->get($accessUrl)
        ->assertOk()
        ->assertSee('Reveal login ID &amp; PIN (Admin password)', false)
        ->assertDontSee($owner->email);

    // Forging &reveal=1 in the URL without passing reveal-access does not expose login IDs
    $this->get($accessUrl.'&reveal=1')
        ->assertOk()
        ->assertDontSee($owner->email);

    // Passing reveal-access (POST protected by panel.recent) logs audit event and unlocks login IDs; GET is rejected
    $this->get($revealUrl)->assertStatus(405);
    $this->post($revealUrl)->assertRedirect('http://admin.atelier.test/companies/'.$tenant->public_id.'?tab=access&reveal=1');
    $this->get($accessUrl.'&reveal=1')
        ->assertOk()
        ->assertSee('company-timeline')
        ->assertSee('Login IDs viewed by SaaS Admin')
        ->assertSee($owner->email)
        ->assertSee('Login ID (Email)');

    $this->assertDatabaseHas('platform_audit_events', [
        'tenant_id' => $tenant->id,
        'action' => 'company.access.revealed',
    ]);
});
