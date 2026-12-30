<?php

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use Illuminate\Support\Facades\DB;

test('website home and pricing pages render', function () {
    $this->get(route('website.home'))->assertOk();
    $this->get(route('website.pricing'))->assertOk();
});

test('website shows the saved title and footer, and the BOQ page the published plans', function () {
    $owner = PlatformUser::query()->where('role', 'owner')->first() ?? PlatformUser::factory()->create(['role' => 'owner']);

    $settings = app(PlatformSettings::class);
    $settings->update('website', $settings->display('website')['revision'], [
        'site_title' => 'Custom Studio BOQ Title',
        'footer_note' => 'Custom Studio Footer Note',
    ], $owner->id, app(RecordPlatformAudit::class));

    $freePlan = Plan::query()->where('code', 'website-free-test')->first();
    if ($freePlan === null) {
        $freePlan = new Plan;
        $freePlan->code = 'website-free-test';
        $freePlan->name = 'Free Starter';
        $freePlan->status = 'draft';
        $freePlan->created_by = $owner->id;
        $freePlan->save();

        $freeVersion = new PlanVersion;
        $freeVersion->plan_id = $freePlan->id;
        $freeVersion->version = 1;
        $freeVersion->name = 'Free Starter';
        $freeVersion->description = 'Free plan for solo designers';
        $freeVersion->currency = 'INR';
        $freeVersion->monthly_amount_minor = 0;
        $freeVersion->annual_amount_minor = 0;
        $freeVersion->seat_limit = 2;
        $freeVersion->project_limit = 5;
        $freeVersion->storage_limit_bytes = 104857600;
        $freeVersion->meta_integration = false;
        $freeVersion->created_by = $owner->id;
        $freeVersion->save();

        $freePlan->latest_version_id = $freeVersion->id;
        $freePlan->published_version_id = $freeVersion->id;
        $freePlan->status = 'published';
        $freePlan->save();
    }

    $this->get(route('website.home'))
        ->assertOk()
        ->assertSee('<title>Custom Studio BOQ Title', false)
        ->assertSee('Custom Studio Footer Note');

    $this->get(route('website.software.show', 'interior-design-crm'))
        ->assertOk()
        ->assertSee('Free Starter')
        ->assertSee('>Free<', false)
        ->assertSee('Start Free');
});

test('client can register on workspace onboarding and complete company profile', function () {
    $email = 'studio-'.uniqid('', true).'@example.com';

    $this->get(route('workspace.register'))->assertOk();

    $register = $this->post(route('workspace.register.store'), [
        'name' => 'Aarav Mehta',
        'company_name' => 'Mehta Interiors '.uniqid(),
        'email' => $email,
        'phone' => '+91 98765 43210',
        'city' => 'Pune',
        'password' => 'StrongPass#2026!',
        'password_confirmation' => 'StrongPass#2026!',
    ]);

    $register->assertRedirect(route('workspace.profile.show', ['welcome' => 1]));
    $cookie = $register->getCookie('atelier_workspace_session');
    expect($cookie)->not->toBeNull();

    $this->withCookie('atelier_workspace_session', $cookie->getValue())
        ->get(route('workspace.profile.show'))
        ->assertOk()
        ->assertSee('Company profile')
        ->assertDontSee('Enable MFA');

    $this->withCookie('atelier_workspace_session', $cookie->getValue())
        ->patch(route('workspace.profile.update'), [
            'name' => 'Mehta Interiors Studio',
            'contact_name' => 'Aarav Mehta',
            'phone' => '+91 98765 43210',
            'city' => 'Pune',
            'business_type' => 'Interior Design Studio',
            'business_address' => 'Baner Road, Pune',
            'gstin' => '27ABCDE1234F1Z5',
            'registration_reference' => 'PAN12345X',
            'onboarding_notes' => '10-person residential studio',
        ])->assertRedirect(route('workspace.profile.show'));

    $this->withCookie('atelier_workspace_session', $cookie->getValue())
        ->get(route('workspace.profile.show'))
        ->assertOk()
        ->assertSee('Profile completeness')
        ->assertSee('100%');

    $this->withCookie('atelier_workspace_session', $cookie->getValue())
        ->post(route('workspace.logout'));

    $relogin = $this->post(route('workspace.login.store'), [
        'email' => $email,
        'password' => 'StrongPass#2026!',
    ]);
    // Signing in again on a new device asks for the workspace token once. There is no MFA step.
    $relogin->assertRedirect('/login/workspace-token');
    $tenantId = (int) DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('u.email', $email)->value('m.tenant_id');
    $verified = $this->withCookie('atelier_workspace_session', $relogin->getCookie('atelier_workspace_session')->getValue())
        ->post(route('workspace.login.token.verify'), ['workspace_token' => app(WorkspaceDeviceToken::class)->ensureTenantToken($tenantId)['token']]);
    $verified->assertRedirect();

    $reloginCookie = $verified->getCookie('atelier_workspace_session')->getValue();
    $this->withCookie('atelier_workspace_session', $reloginCookie)
        ->get(route('workspace.memberships.index'))
        ->assertOk()
        ->assertSee('Company profile')
        ->assertDontSee('Enable authenticator');
});
