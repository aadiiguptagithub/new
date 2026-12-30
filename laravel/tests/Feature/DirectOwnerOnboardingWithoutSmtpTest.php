<?php

use App\Domain\Identity\Models\PlatformUser;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, PanelSession::class);

test('saas owner can onboard a company with direct owner password without smtp and owner can sign in immediately', function () {
    $adminPass = 'acceptance-test-passphrase';
    $admin = PlatformUser::factory()->create([
        'role' => 'owner',
        'status' => 'active',
        'email_verified_at' => now(),
        'password' => Hash::make($adminPass),
    ]);

    $planPublicId = (string) Str::ulid();
    $planId = DB::table('plans')->insertGetId([
        'public_id' => $planPublicId,
        'code' => 'free-direct-'.Str::lower(Str::random(5)),
        'name' => 'Free Direct',
        'status' => 'draft',
        'revision' => 1,
        'created_by' => $admin->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $versionId = DB::table('plan_versions')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'plan_id' => $planId,
        'version' => 1,
        'name' => 'Free Direct',
        'description' => 'Direct onboarding test free plan',
        'currency' => 'INR',
        'monthly_amount_minor' => 0,
        'annual_amount_minor' => 0,
        'seat_limit' => 4,
        'project_limit' => 3,
        'boq_limit' => 3,
        'quotation_limit' => 3,
        'widget_limit' => 4,
        'storage_limit_bytes' => 262144000,
        'meta_integration' => false,
        'google_integration' => false,
        'created_by' => $admin->id,
        'created_at' => now(),
    ]);
    DB::table('plans')->where('id', $planId)->update([
        'status' => 'published',
        'published_version_id' => $versionId,
        'revision' => 2,
    ]);

    $platformHost = 'http://'.config('tenancy.platform_host');
    $workspaceHost = 'http://'.config('tenancy.workspace_host');
    $this->signIntoPanel($admin, $adminPass);

    $ownerEmail = 'direct-owner-'.Str::lower(Str::random(6)).'@example.test';
    $ownerPass = 'DirectOwner#Pass2026!';
    $slug = 'direct-studio-'.Str::lower(Str::random(6));

    // 1. Short password (< 12 chars) is rejected
    $this->post($platformHost.'/companies', [
        'request_key' => (string) Str::uuid(),
        'name' => 'Direct Studio Short',
        'slug' => $slug.'-short',
        'contact_name' => 'Direct Owner',
        'contact_email' => $ownerEmail,
        'plan' => $planPublicId,
        'cycle' => 'monthly',
        'initial_status' => 'active',
        'owner_password' => 'short123',
        'admin_password' => $adminPass,
    ])->assertRedirect();
    expect(DB::table('tenants')->where('slug', $slug.'-short')->exists())->toBeFalse();

    // 2. Valid 12+ char password creates company + verified owner + active subscription with 1 seat used and ZERO invitations
    $this->post($platformHost.'/companies', [
        'request_key' => (string) Str::uuid(),
        'name' => 'Direct Studio Works',
        'slug' => $slug,
        'contact_name' => 'Direct Owner',
        'contact_email' => $ownerEmail,
        'plan' => $planPublicId,
        'cycle' => 'monthly',
        'initial_status' => 'active',
        'owner_password' => $ownerPass,
        'admin_password' => $adminPass,
    ])->assertRedirect();

    $tenant = DB::table('tenants')->where('slug', $slug)->first();
    expect($tenant)->not->toBeNull();

    $owner = User::query()->where('normalized_email', $ownerEmail)->first();
    expect($owner)->not->toBeNull()
        ->and($owner->email_verified_at)->not->toBeNull()
        ->and(Hash::check($ownerPass, $owner->password))->toBeTrue();

    expect(DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->where('role', 'owner')->where('status', 'active')->exists())->toBeTrue();
    expect(DB::table('account_invitations')->where('tenant_id', $tenant->id)->count())->toBe(0);
    expect((int) DB::table('entitlement_usage')->where('tenant_id', $tenant->id)->where('resource', 'seats')->value('used'))->toBe(1);

    // 3. Plaintext owner password is never stored in audit events or idempotency keys
    $auditDump = (string) DB::table('platform_audit_events')->where('tenant_id', $tenant->id)->orderByDesc('id')->value('changes');
    expect($auditDump)->not->toContain($ownerPass)
        ->and($auditDump)->toContain('direct_password');

    // 4. New owner can sign in immediately on workspace panel without SMTP or MFA (a new device gives the workspace token once)
    $this->signIntoPanel($owner, $ownerPass);
    $this->get($workspaceHost.'/')->assertOk();
});

test('saas owner leaving owner_password blank keeps existing smtp invitation flow', function () {
    $adminPass = 'acceptance-test-passphrase';
    $admin = PlatformUser::factory()->create([
        'role' => 'owner',
        'status' => 'active',
        'email_verified_at' => now(),
        'password' => Hash::make($adminPass),
    ]);

    $platformHost = 'http://'.config('tenancy.platform_host');
    $this->signIntoPanel($admin, $adminPass);

    $email = 'invite-owner-'.Str::lower(Str::random(6)).'@example.test';
    $slug = 'invite-studio-'.Str::lower(Str::random(6));

    $this->post($platformHost.'/companies', [
        'request_key' => (string) Str::uuid(),
        'name' => 'Invite Studio',
        'slug' => $slug,
        'contact_name' => 'Invite Owner',
        'contact_email' => $email,
        'owner_password' => '',
        'admin_password' => $adminPass,
    ])->assertRedirect();

    $tenant = DB::table('tenants')->where('slug', $slug)->first();
    expect($tenant)->not->toBeNull();
    expect(User::query()->where('normalized_email', $email)->exists())->toBeFalse();
    expect(DB::table('account_invitations')->where('tenant_id', $tenant->id)->where('role', 'owner')->count())->toBe(1);
});
