<?php

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Identity\Actions\EmailOtp;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\AiConnectController;
use App\Http\Controllers\Website\PublicWidgetController;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function publishedEnquiryForm(int $tenantId): string
{
    $context = app(TenantContext::class);
    $context->set($tenantId);
    try {
        $form = app(LeadForms::class)->publish([
            'kind' => 'lead',
            'title' => 'Consultation form',
            'fields' => app(LeadFormSchema::class)->fields('Project scope | text | required'),
            'origins' => ['https://studio.example'],
            'theme' => 'orange',
        ]);
    } finally {
        $context->clear();
    }

    return 'http://forms.atelier.test/widget/'.$form->public_id;
}

test('a public form cannot reveal an existing customer or replace the contact details staff rely on', function () {
    $company = $this->entitlementFixture();
    $tenantId = $company['tenant']->id;
    $widgetUrl = publishedEnquiryForm($tenantId);
    $headers = ['Origin' => 'https://studio.example'];
    $submit = fn (array $fields) => $this->withHeaders($headers)->postJson($widgetUrl, $fields + [
        'name' => 'Meera Shah', 'consent' => '1', 'request_key' => (string) Str::uuid(), 'answers' => ['field_1' => 'Kitchen'],
    ])->assertCreated();

    // The real customer enquires with a phone number only.
    $submit(['phone' => '+919811100001']);
    $lead = DB::table('leads')->where('tenant_id', $tenantId)->sole();
    expect($lead->email)->toBeNull();

    // Someone who knows that number submits it with their own address.
    $response = $submit(['phone' => '+919811100001', 'email' => 'stranger@example.test']);
    $response->assertJsonMissingPath('lead')->assertJsonStructure(['received', 'reference']);
    expect($response->getContent())->not->toContain($lead->public_id);

    $after = DB::table('leads')->where('tenant_id', $tenantId)->sole();
    expect($after->email)->toBeNull()
        ->and(json_decode((string) $after->alternate_emails, true))->toBe(['stranger@example.test'])
        ->and((int) $after->submission_count)->toBe(2);
});

test('one network cannot use up the daily enquiry allowance of a workspace', function () {
    $company = $this->entitlementFixture();
    $tenantId = $company['tenant']->id;
    $widgetUrl = publishedEnquiryForm($tenantId);
    $payload = fn (string $phone) => ['name' => 'Visitor', 'phone' => $phone, 'consent' => '1', 'request_key' => (string) Str::uuid(), 'answers' => ['field_1' => 'Wardrobe']];
    $key = 'atelier:'.config('app.env').':widget-tenant-ip-day:'.$tenantId.':'.hash('sha256', '198.51.100.7');
    for ($sent = 0; $sent < PublicWidgetController::DAILY_ENQUIRIES_PER_NETWORK; $sent++) {
        RateLimiter::hit($key, 86400);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->withHeaders(['Origin' => 'https://studio.example'])
        ->postJson($widgetUrl, $payload('+919811100011'))->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])->withHeaders(['Origin' => 'https://studio.example'])
        ->postJson($widgetUrl, $payload('+919811100012'))->assertCreated();
    expect(DB::table('leads')->where('tenant_id', $tenantId)->count())->toBe(1);
});

test('password guessing against one account is stopped even when every attempt comes from a new address', function () {
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $attempt = fn (int $n) => $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$n])
        ->postJson('http://app.atelier.test/login', ['email' => $user->email, 'password' => 'wrong-guess-'.$n]);

    for ($n = 1; $n <= 30; $n++) {
        expect($attempt($n)->status())->not->toBe(429);
    }
    $attempt(31)->assertStatus(429);
});

test('rotating the workspace token can make every co-worker prove the new one', function () {
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $studio = Tenant::create(['name' => 'Rotation studio', 'slug' => 'rotate-'.Str::ulid()]);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $studio->id, 'user_id' => $user->id, 'role' => 'sales', 'status' => 'active']);
    $tokens = app(WorkspaceDeviceToken::class);
    $tokens->ensureTenantToken($studio->id);
    $base = 'http://app.atelier.test';

    $this->signIntoPanel($user);
    $this->get($base.'/leads')->assertOk();

    // An ordinary rotation leaves working devices alone.
    $tokens->rotateTenantToken($studio->id);
    $this->get($base.'/leads')->assertOk();

    // After a leak the owner rotates and signs everyone out of the workspace.
    $fresh = $tokens->rotateTenantToken($studio->id, signOutMembers: true)['token'];
    $this->get($base.'/leads')->assertRedirect($base.'/workspace-token');
    $this->post($base.'/workspace-token', ['workspace_token' => $fresh])->assertRedirect();
    $this->get($base.'/leads')->assertOk();
});

test('a workspace cannot exceed its daily AI allowance however many users ask', function () {
    $studio = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    Http::fake();
    $key = 'atelier:'.config('app.env').':ai-workspace-day:'.$studio['tenant']->id;
    for ($sent = 0; $sent < AiConnectController::WORKSPACE_DAILY_REQUESTS; $sent++) {
        RateLimiter::hit($key, 86400);
    }

    $this->postJson('http://app.atelier.test/api/v1/ai/ask', ['prompt' => 'Summarize my current studio leads'])
        ->assertStatus(429)->assertJsonPath('message', 'This workspace has used today\'s AI assistant allowance. It resets within 24 hours.');
    Http::assertNothingSent();
});

test('an emailed code allows a fixed number of guesses and works only once', function () {
    $otp = app(EmailOtp::class);
    $subject = 'subject-'.Str::ulid();
    $key = (fn () => $this->otpCacheKey('login', $subject))->call($otp);
    $hash = (fn () => $this->hash('login', $subject, '482913'))->call($otp);
    $seed = fn () => Cache::store('database')->put($key, [
        'hash' => $hash, 'attempts' => 0, 'max_attempts' => EmailOtp::MAX_ATTEMPTS,
        'expires_at' => now()->timestamp + 300, 'resend_available_at' => 0, 'email' => 'person@example.test',
    ], 300);

    $seed();
    for ($guess = 1; $guess < EmailOtp::MAX_ATTEMPTS; $guess++) {
        expect($otp->verify('login', $subject, '000000'))->toBeFalse();
    }
    expect($otp->state('login', $subject)['attempts_left'])->toBe(1)
        ->and($otp->verify('login', $subject, '482913'))->toBeTrue()
        ->and($otp->verify('login', $subject, '482913'))->toBeFalse();

    // The last wrong guess burns the code: the right one no longer works afterwards.
    $seed();
    for ($guess = 1; $guess <= EmailOtp::MAX_ATTEMPTS; $guess++) {
        expect($otp->verify('login', $subject, '000000'))->toBeFalse();
    }
    expect($otp->verify('login', $subject, '482913'))->toBeFalse();
});
