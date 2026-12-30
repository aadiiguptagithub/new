<?php

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Notifications\AccountInvitation;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, PlanCatalogue::class);

test('B06 published announcements reach only the selected audience and respect withdrawal', function () {
    $this->planActor();
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $a = Tenant::create(['name' => 'Announcement A', 'slug' => 'announce-'.Str::ulid()]);
    $b = Tenant::create(['name' => 'Announcement B', 'slug' => 'announce-'.Str::ulid()]);
    foreach ([$a, $b] as $tenant) {
        DB::table('memberships')->insert(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'public_id' => (string) Str::ulid(), 'role' => 'viewer', 'status' => 'active']);
    }
    $this->signIntoPanel($user);
    $url = 'http://admin.atelier.test/announcements';
    $customer = 'http://app.atelier.test/announcements';
    $data = ['request_key' => (string) Str::uuid(), 'title' => 'Private workspace notice', 'message' => '<b>Maintenance notice</b>', 'tenant' => $a->public_id,
        'starts_on' => today()->toDateString(), 'ends_on' => today()->addDay()->toDateString()];
    $this->post($url, $data)->assertRedirect($url);
    $announcement = DB::table('platform_announcements')->where('title', $data['title'])->firstOrFail();
    $this->get($customer)->assertOk()->assertDontSee($data['title']);
    $this->post($url.'/'.$announcement->public_id, ['request_key' => (string) Str::uuid(), 'action' => 'publish'])->assertRedirect($url);
    $this->get($customer)->assertOk()->assertSee($data['title'])->assertSee($data['message'])->assertDontSee($data['message'], false);
    $this->travel(25)->hours();
    expect(DB::table('platform_announcements')->where('ends_at', '<=', now())->where('id', $announcement->id)->exists())->toBeTrue();
    $this->travelBack();
    $switch = $this->post('http://app.atelier.test/tenants/switch', ['tenant' => $b->public_id])->assertRedirect('/');
    $cookie = Panel::Workspace->cookie();
    $this->withCookie($cookie, $switch->getCookie($cookie)->getValue());
    $this->get($customer.'?tenant='.$a->public_id)->assertOk()->assertDontSee($data['title']);
    $this->post($url.'/'.$announcement->public_id, ['request_key' => (string) Str::uuid(), 'action' => 'withdraw'])->assertRedirect($url);
    $this->get($url)->assertOk()->assertSee('Withdrawn');
});

test('B06 only platform owners invite staff and export redacted audit records', function () {
    Notification::fake();
    $actor = $this->planActor();
    $url = 'http://admin.atelier.test/staff';
    $data = ['request_key' => (string) Str::uuid(), 'name' => 'Finance invite', 'email' => Str::random(16).'@example.test', 'role' => 'finance'];
    $this->withCredentials()->postJson($url, array_replace($data, ['role' => 'owner']))->assertUnprocessable()->assertJsonValidationErrors('role');
    $this->post($url, $data)->assertRedirect($url);
    $link = null;
    Notification::assertSentOnDemand(AccountInvitation::class, function ($notification, $channels, $recipient) use (&$link) {
        $link = $notification->toMail($recipient)->actionUrl;

        return $notification->panel->value === 'platform';
    });
    [$invitation, $token] = explode('#', $link, 2);
    $password = Str::random(36);
    $this->post(str_replace('admin.atelier.test', 'app.atelier.test', $invitation), ['invitation_token' => $token, 'password' => $password, 'password_confirmation' => $password])->assertNotFound();
    $this->post($invitation, ['invitation_token' => $token, 'password' => $password, 'password_confirmation' => $password])->assertRedirect('http://admin.atelier.test/login');
    $staff = PlatformUser::where('normalized_email', strtolower($data['email']))->firstOrFail();
    expect($staff->role)->toBe('finance');
    $this->get($url)->assertOk()->assertSee('Finance invite');
    $this->patch($url.'/'.$actor->public_id, ['request_key' => (string) Str::uuid(), 'role' => 'support', 'status' => 'suspended', 'version' => $actor->security_version])->assertForbidden();
    $audit = 'http://admin.atelier.test/audit';
    $this->get($audit)->assertOk()->assertSee('invitation.issued')->assertDontSee($data['email'])->assertDontSee($token);
    $this->get($audit.'/export')->assertOk()->assertDownload('platform-audit.csv');
    $this->signIntoPanel($staff, $password);
    $this->get($url)->assertForbidden();
    $this->get($audit.'/export')->assertForbidden();
    $this->post($url, $data)->assertForbidden();
});
