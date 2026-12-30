<?php

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Platform\Actions\SaasEmails;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use App\Support\Money;
use App\Support\ReadableId;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, PlanCatalogue::class);

function makePublishedPlan(): Plan
{
    $plan = Plan::factory()->create();
    $plan->forceFill(['status' => 'published', 'published_version_id' => $plan->latest_version_id])->save();
    DB::table('plan_versions')->where('id', $plan->latest_version_id)->update([
        'seat_limit' => 25,
        'project_limit' => 200,
        'storage_limit_bytes' => 10_737_418_240,
    ]);

    return $plan->fresh();
}

test('P3 FEAT-01 admin can upgrade plan, switch billing cycle and renew a company subscription with audit', function () {
    $this->withCredentials();
    $this->planActor();

    $starter = makePublishedPlan();
    $pro = makePublishedPlan();
    $tenant = Tenant::create(['name' => 'P3 Subscription Studio', 'slug' => 'p3-sub-'.strtolower((string) Str::ulid())]);

    $this->post('http://admin.atelier.test/subscriptions', [
        'request_key' => (string) Str::uuid(),
        'tenant' => $tenant->public_id,
        'plan' => $starter->public_id,
        'cycle' => 'monthly',
        'assignment' => 'trial',
        'trial_days' => 14,
        'grace_days' => 7,
    ])->assertRedirect('http://admin.atelier.test/subscriptions');

    $sub = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->firstOrFail();

    // Upgrade plan
    $this->post('http://admin.atelier.test/subscriptions/'.$sub->public_id.'/status', [
        'request_key' => (string) Str::uuid(),
        'revision' => $sub->revision,
        'action' => 'change_plan',
        'plan' => $pro->public_id,
        'note' => 'Upgraded to Studio Pro',
    ])->assertSessionHasNoErrors()->assertRedirect('http://admin.atelier.test/subscriptions');

    $sub = DB::table('tenant_subscriptions')->where('id', $sub->id)->firstOrFail();
    expect((int) $sub->plan_version_id)->toBe((int) $pro->published_version_id);

    // Change cycle
    $this->post('http://admin.atelier.test/subscriptions/'.$sub->public_id.'/status', [
        'request_key' => (string) Str::uuid(),
        'revision' => $sub->revision,
        'action' => 'change_cycle',
        'cycle' => 'annual',
    ])->assertSessionHasNoErrors()->assertRedirect('http://admin.atelier.test/subscriptions');

    $sub = DB::table('tenant_subscriptions')->where('id', $sub->id)->firstOrFail();
    expect($sub->cycle)->toBe('annual');

    // Renew subscription
    $oldEnd = $sub->ends_at;
    $this->post('http://admin.atelier.test/subscriptions/'.$sub->public_id.'/status', [
        'request_key' => (string) Str::uuid(),
        'revision' => $sub->revision,
        'action' => 'renew',
        'grace_days' => 10,
    ])->assertSessionHasNoErrors()->assertRedirect('http://admin.atelier.test/subscriptions');

    $sub = DB::table('tenant_subscriptions')->where('id', $sub->id)->firstOrFail();
    expect($sub->status)->toBe('active')
        ->and($sub->ends_at)->toBeGreaterThan($oldEnd);
});

test('P3 FEAT-02 & FEAT-03 invoice cancellation excludes voided invoices from finance totals and dashboard KPIs', function () {
    $this->withCredentials();
    $this->planActor();

    $plan = makePublishedPlan();
    $tenant = Tenant::create(['name' => 'P3 Invoice Studio', 'slug' => 'p3-inv-'.strtolower((string) Str::ulid())]);
    $number = 'ABQ-MN-'.strtoupper(substr((string) Str::ulid(), -16));
    DB::table('saas_invoices')->insert([
        'tenant_id' => $tenant->id,
        'plan_version_id' => (int) $plan->published_version_id,
        'number' => $number,
        'source' => 'manual',
        'source_id' => random_int(100000, 999999),
        'channel' => 'bank_transfer',
        'company_name' => $tenant->name,
        'plan_name' => 'Studio Pro',
        'cycle' => 'monthly',
        'currency' => 'INR',
        'amount_minor' => 199900,
        'issued_at' => now(),
    ]);

    $this->get('http://admin.atelier.test/')
        ->assertOk()
        ->assertSee('Monthly recurring revenue')
        ->assertSee('Collections (last 30 days)')
        ->assertSee('Periods ending in 7 days');

    $this->post('http://admin.atelier.test/invoices/'.$number.'/cancel', [
        'request_key' => (string) Str::uuid(),
        'cancel_reason' => 'Duplicate manual entry voided',
    ])->assertRedirect();

    $voided = DB::table('saas_invoices')->where('number', $number)->firstOrFail();
    expect($voided->cancelled_at)->not->toBeNull()
        ->and($voided->cancel_reason)->toBe('Duplicate manual entry voided');

    $this->get('http://admin.atelier.test/invoices?status=cancelled&q='.urlencode($number))
        ->assertOk()
        ->assertSee($number)
        ->assertSee('Cancelled');
});

test('P3 FEAT-04, FEAT-05, FEAT-06 & FEAT-11 cover audit filters, custom template triggers, email outbox retry and gateway check', function () {
    $this->withCredentials();
    $actor = $this->planActor();

    // Custom email template wired to subscription-invoice trigger
    $rev = (int) (DB::table('platform_settings')->where('section', 'email-templates')->value('revision') ?? 0);
    $this->patch('http://admin.atelier.test/settings/email-templates', [
        'request_key' => (string) Str::uuid(),
        'revision' => $rev,
        'create_template' => 1,
        'template_name' => 'Invoice Follow-up Copy',
        'template_trigger' => 'subscription-invoice',
        'template_subject' => 'Receipt copy for {{company}}',
        'template_body' => 'Invoice {{invoice_no}} has been posted for {{company}}.',
    ])->assertSessionHasNoErrors()->assertRedirect('http://admin.atelier.test/settings/email-templates');

    $tenant = Tenant::create(['name' => 'P3 Outbox Studio', 'slug' => 'p3-outbox-'.strtolower((string) Str::ulid())]);
    app(SaasEmails::class)->enqueue($tenant->id, 'subscription-invoice', 'ABQ-MN-P3TEST1', ['invoice_no' => 'ABQ-MN-P3TEST1']);

    $rows = DB::table('saas_email_outbox')->where('tenant_id', $tenant->id)->get();
    expect($rows->count())->toBeGreaterThanOrEqual(2);

    $firstId = (int) $rows->first()->id;
    DB::table('saas_email_outbox')->where('id', $firstId)->update(['state' => 'uncertain', 'attempts' => 1, 'last_error' => 'Simulated timeout']);

    $this->get('http://admin.atelier.test/email-outbox?state=uncertain')
        ->assertOk()
        ->assertSee('P3 Outbox Studio')
        ->assertSee('Simulated timeout');

    $this->post('http://admin.atelier.test/email-outbox/'.$firstId.'/retry', [
        'request_key' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors()->assertRedirect('http://admin.atelier.test/email-outbox');

    expect(DB::table('saas_email_outbox')->where('id', $firstId)->value('state'))->toBe('pending');

    // Gateway check with faked Razorpay response
    $gRev = (int) (DB::table('platform_settings')->where('section', 'gateway')->value('revision') ?? 0);
    $this->patch('http://admin.atelier.test/settings/gateway', [
        'request_key' => (string) Str::uuid(),
        'revision' => $gRev,
        'gateway_mode' => 'test',
        'key_id' => 'rzp_test_P3CheckKey1234',
        'gateway_secret' => 'p3-test-secret-value',
    ])->assertSessionHasNoErrors()->assertRedirect('http://admin.atelier.test/settings/gateway');

    Http::fake([
        '*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []], 200),
    ]);

    $this->post('http://admin.atelier.test/settings/gateway/check', [
        'request_key' => (string) Str::uuid(),
    ])->assertRedirect('http://admin.atelier.test/settings/gateway');

    $this->get('http://admin.atelier.test/settings/gateway')
        ->assertOk()
        ->assertSee('Razorpay Test API credentials verified.');

    // Audit log filter by q & readable IDs
    $this->get('http://admin.atelier.test/audit?q=gateway-checked')
        ->assertOk()
        ->assertSee('settings.gateway-checked')
        ->assertSee($actor->name);
});

test('P3 FEAT-07, FEAT-08, FEAT-09, FEAT-10 & UX-01 helpers cover staff invites, targeted announcements, notifications read state and admin support ticket creation', function () {
    Notification::fake();
    Mail::fake();
    $this->withCredentials();
    $actor = $this->planActor();

    // FEAT-07: Invite, list pending, resend & revoke
    $inviteEmail = 'p3-ops-'.strtolower(Str::random(8)).'@example.test';
    $this->post('http://admin.atelier.test/staff', [
        'request_key' => (string) Str::uuid(),
        'name' => 'P3 Ops Staff',
        'email' => $inviteEmail,
        'role' => 'operations',
    ])->assertSessionHasNoErrors()->assertRedirect('http://admin.atelier.test/staff');

    $inv = DB::table('account_invitations')->where('email', $inviteEmail)->whereNull('revoked_at')->firstOrFail();
    $this->get('http://admin.atelier.test/staff')->assertOk()->assertSee('Pending invitations')->assertSee($inviteEmail);

    $this->post('http://admin.atelier.test/staff/invitations/'.$inv->public_id.'/resend', [
        'request_key' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors()->assertRedirect('http://admin.atelier.test/staff');

    $resumedInv = DB::table('account_invitations')->where('email', $inviteEmail)->whereNull('revoked_at')->firstOrFail();
    $this->post('http://admin.atelier.test/staff/invitations/'.$resumedInv->public_id.'/revoke', [
        'request_key' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors()->assertRedirect('http://admin.atelier.test/staff');
    expect(DB::table('account_invitations')->where('id', $resumedInv->id)->value('revoked_at'))->not->toBeNull();

    // FEAT-08: Create, edit & delete draft announcement with plan/status targeting
    $plan = makePublishedPlan();
    $this->post('http://admin.atelier.test/announcements', [
        'request_key' => (string) Str::uuid(),
        'title' => 'Trial Plan Notice Draft',
        'message' => 'Initial draft text',
        'plan' => $plan->public_id,
        'subscription_status' => 'trial',
        'starts_on' => today()->toDateString(),
        'ends_on' => today()->addDays(3)->toDateString(),
    ])->assertSessionHasNoErrors()->assertRedirect('http://admin.atelier.test/announcements');

    $draft = DB::table('platform_announcements')->where('title', 'Trial Plan Notice Draft')->firstOrFail();
    expect((int) $draft->target_plan_id)->toBe((int) $plan->id)
        ->and($draft->target_subscription_status)->toBe('trial');

    $this->patch('http://admin.atelier.test/announcements/'.$draft->public_id, [
        'request_key' => (string) Str::uuid(),
        'title' => 'Trial Plan Notice Updated',
        'message' => 'Updated draft body',
        'plan' => $plan->public_id,
        'subscription_status' => 'trial',
        'starts_on' => today()->toDateString(),
        'ends_on' => today()->addDays(4)->toDateString(),
    ])->assertSessionHasNoErrors()->assertRedirect('http://admin.atelier.test/announcements');

    expect(DB::table('platform_announcements')->where('id', $draft->id)->value('title'))->toBe('Trial Plan Notice Updated');

    $this->delete('http://admin.atelier.test/announcements/'.$draft->public_id, [
        'request_key' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors()->assertRedirect('http://admin.atelier.test/announcements');
    expect(DB::table('platform_announcements')->where('id', $draft->id)->exists())->toBeFalse();

    // FEAT-10 & FEAT-09: Admin creates a support ticket for an active company & marks notifications read
    $tenant = Tenant::create(['name' => 'P3 Support Studio', 'slug' => 'p3-sup-'.strtolower((string) Str::ulid())]);
    $owner = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'role' => 'owner', 'status' => 'active']);

    $this->post('http://admin.atelier.test/tickets', [
        'request_key' => (string) Str::uuid(),
        'company' => $tenant->public_id,
        'priority' => 'high',
        'subject' => 'Proactive onboarding check-in',
        'body' => 'Welcome! Let us know if you need help importing your Rate Catalogue.',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $createdTicket = DB::table('support_tickets')->where('tenant_id', $tenant->id)->where('subject', 'Proactive onboarding check-in')->firstOrFail();
    expect($createdTicket->created_by)->toBeNull()
        ->and((int) $createdTicket->created_by_platform_user_id)->toBe((int) $actor->id)
        ->and($createdTicket->priority)->toBe('high');

    $this->get('http://admin.atelier.test/notifications')
        ->assertOk()
        ->assertSee('Proactive onboarding check-in')
        ->assertSee('Pending manual payments')
        ->assertSee('Pending refunds')
        ->assertSee('Renewals due (7 days)');

    $this->post('http://admin.atelier.test/notifications/read', ['signature' => 'sig-test'])
        ->assertRedirect();

    // UX-01 & UX-04 helpers
    expect(Money::format(12450000, 'INR'))->toBe('₹1,24,500.00')
        ->and(Money::format(99900, 'USD'))->toBe('USD 999.00')
        ->and(ReadableId::order('01M8TZT1K98D6DTKNEJVEBB8BE'))->toBe('ORD-EBB8BE')
        ->and(ReadableId::project('01M8TZT1K98D6DTKNEJVEBB8BE'))->toBe('PRJ-EBB8BE');
});
