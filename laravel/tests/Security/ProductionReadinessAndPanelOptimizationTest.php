<?php

use App\Domain\Ai\AiPanelContextBuilder;
use App\Domain\Billing\SaasRefunds;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class, EntitlementFixture::class);

test('cross-tenant team invite of existing user stays invited until signed acceptance preventing pre-account takeover', function () {
    $this->withCredentials();
    $victimStudio = $this->entitlementFixture();
    $squatter = User::factory()->create([
        'email' => 'squatted.coworker@example.test',
        'email_verified_at' => now(),
        'password' => 'acceptance-test-passphrase',
    ]);
    $squatterStudio = Tenant::create(['name' => 'Squatter Own Studio', 'slug' => 'squatter-own-'.Str::lower(Str::random(6))]);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $squatterStudio->id,
        'user_id' => $squatter->id,
        'role' => 'owner',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Victim studio owner invites the email that already exists in another studio
    $this->signIntoPanel($victimStudio['user']);
    $inviteRes = $this->postJson('http://app.atelier.test/team/members', [
        'name' => 'Invited Existing User',
        'email' => 'squatted.coworker@example.test',
        'role_choice' => 'sales',
    ])->assertCreated()->json();

    expect($inviteRes['created_user'])->toBeFalse();
    expect($inviteRes['pending_invitation'])->toBeTrue();
    expect(DB::table('memberships')->where('public_id', $inviteRes['membership_public_id'])->value('status'))->toBe('invited');

    // Before accepting signed email link, squatter CANNOT switch into victim studio
    $this->signIntoPanel($squatter);
    $this->post('http://app.atelier.test/tenants/switch', [
        'tenant' => $victimStudio['tenant']->public_id,
    ])->assertNotFound();

    // Once real inbox owner opens signed invitation URL, GET shows confirmation and POST activates membership
    $acceptUrl = URL::temporarySignedRoute('workspace.team.invitations.accept', now()->addHour(), [
        'membership' => $inviteRes['membership_public_id'],
    ]);
    $this->get($acceptUrl)->assertOk();
    expect(DB::table('memberships')->where('public_id', $inviteRes['membership_public_id'])->value('status'))->toBe('invited');
    $this->post($acceptUrl)->assertRedirect('http://app.atelier.test');
    expect(DB::table('memberships')->where('public_id', $inviteRes['membership_public_id'])->value('status'))->toBe('active');
});

test('platform AI context builder queries live SaaS tables cleanly and cancelled invoices block refunds', function () {
    $owner = PlatformUser::factory()->create(['role' => 'owner', 'status' => 'active']);
    $req = Request::create('http://admin.atelier.test/api/v1/ai/ask', 'POST');
    $req->setUserResolver(static fn () => $owner);

    $ctx = app(AiPanelContextBuilder::class)->build($req, Panel::Platform, '/');
    expect($ctx['scope_label'])->toBe('SaaS Super Admin Control Plane');
    expect($ctx['context'])->toHaveKeys(['companies', 'finance', 'support_desk']);

    $fixture = $this->entitlementFixture();
    $invoiceId = DB::table('saas_invoices')->insertGetId([
        'number' => 'INV-VOID-'.Str::upper(Str::random(8)),
        'tenant_id' => $fixture['tenant']->id,
        'plan_version_id' => $fixture['plan']->published_version_id,
        'company_name' => $fixture['tenant']->name,
        'plan_name' => 'Studio Pro',
        'cycle' => 'monthly',
        'source' => 'manual',
        'source_id' => random_int(100000, 999999),
        'channel' => 'upi',
        'currency' => 'INR',
        'amount_minor' => 499900,
        'issued_at' => now(),
        'cancelled_at' => now(),
        'cancel_reason' => 'Duplicate entry',
    ]);
    $invoice = DB::table('saas_invoices')->where('id', $invoiceId)->firstOrFail();

    expect(fn () => app(SaasRefunds::class)->record($owner, $invoice, 'UPI-REF-1001', 10000, (string) Str::uuid()))
        ->toThrow(PlanConflict::class);
});
