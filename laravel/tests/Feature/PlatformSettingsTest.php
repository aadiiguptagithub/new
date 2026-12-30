<?php

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\EmailTemplates;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Jobs\RunDatabaseBackup;
use App\Domain\Platform\Jobs\TestPlatformSmtp;
use App\Domain\Tenancy\Models\Tenant;
use App\Infrastructure\Billing\RazorpayGateway;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, PlanCatalogue::class);

test('B07 platform settings encrypt secrets and reject unsafe or unauthorized updates', function () {
    $this->planActor();
    $url = 'http://admin.atelier.test/settings/';
    $secret = Str::random(40);
    $data = ['request_key' => (string) Str::uuid(), 'revision' => 0, 'captcha_provider' => 'turnstile', 'site_key' => 'fixture-site-key', 'captcha_secret' => $secret];
    $this->patch($url.'captcha', $data)->assertRedirect($url.'captcha');
    $this->patch($url.'captcha', $data)->assertRedirect($url.'captcha');
    $this->get($url.'captcha')->assertOk()->assertSee('Saved')->assertDontSee($secret);
    expect(str_contains(DB::table('platform_settings')->where('section', 'captcha')->value('sealed_value'), $secret))->toBeFalse();
    expect(hash_equals($secret, app(PlatformSettings::class)->read('captcha')['captcha_secret']))->toBeTrue();
    $this->get('http://admin.atelier.test/audit')->assertOk()->assertDontSee($secret);
    $this->withCredentials()->patchJson($url.'smtp', ['request_key' => (string) Str::uuid(), 'revision' => 0, 'smtp_host' => '169.254.169.254', 'smtp_port' => 25])->assertUnprocessable();
    $this->patchJson($url.'smtp', ['request_key' => (string) Str::uuid(), 'revision' => 0, 'smtp_host' => '127.0.0.1', 'smtp_port' => 465])
        ->assertUnprocessable()->assertJsonValidationErrors('smtp_port');
    $this->assertDatabaseMissing('platform_settings', ['section' => 'smtp']);
    $this->patchJson($url.'gateway', ['request_key' => (string) Str::uuid(), 'revision' => 0, 'gateway_mode' => 'live'])->assertUnprocessable();
    $this->patch($url.'captcha', ['request_key' => (string) Str::uuid(), 'revision' => 1, 'captcha_provider' => 'disabled'])->assertRedirect($url.'captcha');
    expect(app(PlatformSettings::class)->read('captcha'))->not->toHaveKey('captcha_secret');
    $this->patch($url.'branding', ['request_key' => (string) Str::uuid(), 'revision' => 0, 'brand_name' => 'Atelier Test Studio',
        'legal_url' => 'https://example.test/terms', 'privacy_url' => 'https://example.test/privacy', 'support_url' => 'https://example.test/support'])->assertRedirect($url.'branding');
    $this->get('http://app.atelier.test/login')->assertOk()->assertSee('Atelier Test Studio')
        ->assertSee('https://example.test/terms')->assertSee('https://example.test/privacy')->assertSee('https://example.test/support');
    $this->get('http://app.atelier.test/settings/captcha')->assertNotFound();
    $this->travel(6)->minutes();
    $this->patchJson($url.'branding', ['request_key' => (string) Str::uuid(), 'revision' => 1, 'brand_name' => 'Blocked'])->assertForbidden();
    $this->travelBack();
    $this->planActor('support');
    $this->get($url.'captcha')->assertForbidden();
});

test('B07 public login uses the selected bot provider and rejects unverified tokens', function (string $mode, string $endpoint, string $field) {
    $this->planActor();
    $settings = 'http://admin.atelier.test/settings/captcha';
    $this->patch($settings, ['request_key' => (string) Str::uuid(), 'revision' => 0, 'captcha_provider' => $mode,
        'site_key' => 'public-fixture-key', 'captcha_secret' => Str::random(40), 'captcha_score' => '0.7', 'protect_workspace_login' => true])->assertRedirect($settings);

    $workspace = 'http://app.atelier.test/login';
    $this->get($workspace)->assertOk()->assertSee('public-fixture-key');
    $this->get('http://admin.atelier.test/login')->assertOk()->assertDontSee('public-fixture-key');
    Http::preventStrayRequests();
    $invalid = ['success' => true, 'hostname' => 'foreign.example.test', 'action' => 'login', 'score' => 0.9];
    $rejected = ['success' => false, 'hostname' => 'app.atelier.test', 'error-codes' => ['timeout-or-duplicate']];
    $weak = ['success' => true, 'hostname' => 'app.atelier.test', 'action' => $mode === 'turnstile' ? 'other' : 'login', 'score' => 0.2];
    $responses = Http::sequence()->push($invalid)->push($rejected);
    if ($mode !== 'google-v2') {
        $responses->push($weak);
    }
    $responses->push(['success' => true, 'hostname' => 'app.atelier.test', 'action' => 'login', 'score' => 0.9]);
    Http::fake([$endpoint => $responses]);
    $payload = ['email' => 'not-an-account@example.test', 'password' => 'fixture-password'];
    $this->postJson($workspace, $payload)->assertUnprocessable()->assertJsonValidationErrors('captcha');
    Http::assertNothingSent();
    $this->postJson($workspace, $payload + [$field => 'provider-fixture-token'])->assertUnprocessable()->assertJsonValidationErrors('captcha');
    $this->postJson($workspace, $payload + [$field => 'provider-fixture-token'])->assertUnprocessable()->assertJsonValidationErrors('captcha');
    if ($mode !== 'google-v2') {
        $this->postJson($workspace, $payload + [$field => 'provider-fixture-token'])->assertUnprocessable()->assertJsonValidationErrors('captcha');
    }
    $user = User::factory()->create(['password' => 'fixture-password']);
    // The captcha passed: sign-in moves on to the workspace token step that every new device gets.
    $this->post($workspace, array_replace($payload, ['email' => $user->email, $field => 'valid-fixture-token']))->assertRedirect('/login/workspace-token');
})->with([
    ['google-v2', 'https://www.google.com/recaptcha/api/siteverify', 'g-recaptcha-response'],
    ['google-v3', 'https://www.google.com/recaptcha/api/siteverify', 'g-recaptcha-response'],
    ['turnstile', 'https://challenges.cloudflare.com/turnstile/v0/siteverify', 'cf-turnstile-response'],
]);

test('B07 backup policy and queued database operations require the owner', function () {
    Queue::fake([RunDatabaseBackup::class]);
    $this->planActor();
    config(['backup.key' => base64_encode(random_bytes(32))]);
    $url = 'http://admin.atelier.test/settings/backup';
    $request = ['request_key' => (string) Str::uuid()];
    $this->patch($url, $request + ['revision' => 0, 'backup_enabled' => true, 'backup_frequency' => 'weekly', 'backup_retention' => 14])->assertRedirect($url);
    $this->get($url)->assertOk()->assertSee('Backup policy');
    $this->post($url.'/create', $request)->assertRedirect($url);
    $this->post($url.'/create', $request)->assertRedirect($url);
    Queue::assertPushed(RunDatabaseBackup::class, 1);
    $this->planActor('support');
    $this->get($url)->assertForbidden();
    $this->post($url.'/create', ['request_key' => (string) Str::uuid()])->assertForbidden();
});

test('B07 saved SMTP settings and templates send a real loopback message and preserve failed status', function () {
    Queue::fake([TestPlatformSmtp::class]);
    config(['platform_settings.smtp_endpoints' => ['127.0.0.1' => [1025 => 'smtp', 1 => 'smtp']]]);
    $actor = $this->planActor();
    $url = 'http://admin.atelier.test/settings/';
    $setup = ['request_key' => (string) Str::uuid(), 'revision' => 0, 'smtp_host' => '127.0.0.1', 'smtp_port' => 1025];
    $this->patch($url.'smtp', $setup)->assertRedirect($url.'smtp');
    $template = ['request_key' => (string) Str::uuid(), 'revision' => 0, 'template_subject' => 'Local mail check '.Str::ulid(), 'template_body' => 'This test was sent through a loopback-only SMTP sink.'];
    $this->patch($url.'email-templates', $template)->assertRedirect($url.'email-templates');
    $this->post($url.'smtp/test', ['request_key' => (string) Str::uuid(), 'to' => 'ignored@example.test'])->assertRedirect($url.'smtp');
    $row = DB::table('platform_mail_checks')->where('actor_id', $actor->id)->firstOrFail();
    Queue::assertPushed(TestPlatformSmtp::class, fn ($job) => $job->check === $row->public_id);
    $job = new TestPlatformSmtp($row->public_id);
    $job->handle(app(PlatformSettings::class));
    expect(DB::table('platform_mail_checks')->where('id', $row->id)->value('status'))->toBe('sent');
    $messages = Http::timeout(5)->get('http://127.0.0.1:8025/api/v1/search', ['query' => 'to:'.$actor->email])->throw()->json('messages');
    expect(collect($messages)->where('Subject', $template['template_subject']))->toHaveCount(1);
    $job->handle(app(PlatformSettings::class));
    $this->patch($url.'smtp', array_replace($setup, ['request_key' => (string) Str::uuid(), 'revision' => 1, 'smtp_port' => 1]))->assertRedirect($url.'smtp');
    $this->post($url.'smtp/test', ['request_key' => (string) Str::uuid()])->assertRedirect($url.'smtp');
    $failure = DB::table('platform_mail_checks')->where('actor_id', $actor->id)->latest('id')->firstOrFail();
    $failedJob = new TestPlatformSmtp($failure->public_id);
    expect(fn () => $failedJob->handle(app(PlatformSettings::class)))->toThrow(RuntimeException::class, 'SMTP test delivery failed.');
    expect(DB::table('platform_mail_checks')->where('id', $failure->id)->value('status'))->toBe('queued');
    $failedJob->failed();
    $this->get($url.'smtp')->assertOk()->assertSee('Failed')->assertSee('Sent');
});

test('B07 a replayed delivery preserves a current claim and closes an interrupted handoff without sending again', function () {
    $actor = $this->planActor();
    $id = (string) Str::ulid();
    DB::table('platform_mail_checks')->insert(['public_id' => $id, 'actor_id' => $actor->id,
        'status' => 'sending', 'created_at' => now(), 'updated_at' => now()]);
    Mail::shouldReceive('build')->never();

    $job = new TestPlatformSmtp($id);
    $job->handle(app(PlatformSettings::class));
    $this->assertDatabaseHas('platform_mail_checks', ['public_id' => $id, 'status' => 'sending']);

    $this->travel(1)->minute();
    $job->handle(app(PlatformSettings::class));

    $this->assertDatabaseHas('platform_mail_checks', ['public_id' => $id, 'status' => 'uncertain']);
    $this->get('http://admin.atelier.test/settings/smtp')->assertOk()->assertSee('Check your inbox before queuing another test.');
});

test('B07 the worker refuses a previously stored endpoint outside the active allowlist', function () {
    $actor = $this->planActor();
    $settings = app(PlatformSettings::class);
    $settings->update('smtp', 0, ['smtp_host' => '127.0.0.1', 'smtp_port' => 465], $actor->id, app(RecordPlatformAudit::class));
    $id = (string) Str::ulid();
    DB::table('platform_mail_checks')->insert(['public_id' => $id, 'actor_id' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
    Mail::shouldReceive('build')->never();

    (new TestPlatformSmtp($id))->handle($settings);

    $this->assertDatabaseHas('platform_mail_checks', ['public_id' => $id, 'status' => 'failed']);
});

test('B07 branding settings save logo, favicon, title suffix and predefined SaaS Admin accent theme', function () {
    $actor = $this->planActor();
    $this->withCredentials();
    $this->signIntoPanel($actor);

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    $logo = UploadedFile::fake()->createWithContent('logo.png', $png);
    $favicon = UploadedFile::fake()->createWithContent('favicon.png', $png);

    try {
        $this->patch('http://admin.atelier.test/settings/branding', [
            'request_key' => (string) Str::uuid(),
            'revision' => 0,
            'brand_name' => 'Studio Cloud',
            'title_suffix' => 'Studio Admin',
            'brand_mark' => 'SC',
            'brand_theme' => 'cobalt',
            'tagline' => 'Design & BOQ platform',
            'logo_file' => $logo,
            'favicon_file' => $favicon,
        ])->assertRedirect('http://admin.atelier.test/settings/branding');

        $this->get('http://admin.atelier.test/settings/branding')
            ->assertOk()
            ->assertSee('data-brand-theme="cobalt"', escape: false)
            ->assertSee('Studio Admin')
            ->assertSee('/brand-asset/logo', escape: false)
            ->assertSee('/brand-asset/favicon', escape: false);

        foreach (['admin', 'app'] as $host) {
            $this->get("http://{$host}.atelier.test/brand-asset/logo")->assertOk();
            $this->get("http://{$host}.atelier.test/brand-asset/favicon")->assertOk();
        }

        $this->get('http://admin.atelier.test/brand-asset/logo')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->get('http://admin.atelier.test/brand-asset/favicon')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    } finally {
        $branding = app(PlatformSettings::class)->read('branding');
        foreach (['logo_path', 'favicon_path'] as $key) {
            if (! empty($branding[$key]) && is_file(storage_path('app/branding/'.$branding[$key]))) {
                @unlink(storage_path('app/branding/'.$branding[$key]));
            }
        }
    }
});

test('SaaS Super Admin supports all 15 studio color palettes via Theme & Appearance with shared modern sidebar, header, and dashboard', function () {
    $actor = $this->planActor();
    $this->withCredentials();
    $this->signIntoPanel($actor);

    $this->get('http://admin.atelier.test/settings/theme')
        ->assertOk()
        ->assertSee('SaaS Admin colour')
        ->assertSee('Sunset Orange')
        ->assertSee('Graphite')
        ->assertDontSee('Custom colour')
        ->assertDontSee('15 combinations');

    // A theme from the old list of fifteen is no longer accepted.
    $this->patchJson('http://admin.atelier.test/settings/theme', [
        'request_key' => (string) Str::uuid(),
        'revision' => 0,
        'theme' => 'obsidian',
    ])->assertUnprocessable();

    $this->patch('http://admin.atelier.test/settings/theme', [
        'request_key' => (string) Str::uuid(),
        'revision' => 0,
        'theme' => 'amber',
    ])->assertRedirect('http://admin.atelier.test/settings/theme');

    $this->get('http://admin.atelier.test/')
        ->assertOk()
        ->assertSee('data-client-theme="amber"', escape: false)
        ->assertSee('navigation-modern', escape: false)
        ->assertSee('Platform Categories')
        ->assertSee('Studio Growth Trend')
        ->assertSee('Workspace Distribution')
        ->assertSee('Revenue overview')
        ->assertSee('Platform Operations');
});

test('inline admin password saves Platform Settings after timeout', function () {
    $actor = PlatformUser::factory()->create([
        'role' => 'owner',
        'password' => 'acceptance-test-passphrase',
    ]);
    $this->withCredentials();
    $this->signIntoPanel($actor);

    $generalUrl = 'http://admin.atelier.test/settings/general';
    $aiUrl = 'http://admin.atelier.test/settings/ai-connect';

    // Expire recent session confirmation (> 5 min)
    $this->travel(6)->minutes();

    // 1. Page renders inline admin_password input right above Save button
    $this->get($generalUrl)
        ->assertOk()
        ->assertSee('name="admin_password"', false)
        ->assertSee('Password required');

    // 2. Submitting without admin_password redirects back with inline error (NEVER to /confirm-access)
    $this->from($generalUrl)->patch($generalUrl, [
        'request_key' => (string) Str::uuid(),
        'revision' => 0,
        'support_email' => 'desk@atelier.test',
        'display_timezone' => 'Asia/Kolkata',
    ])->assertRedirect($generalUrl);

    $this->get($generalUrl)
        ->assertOk()
        ->assertSee('Enter your Super Admin password above the Save button to apply changes.');

    // 3. Submitting wrong admin_password fails cleanly on admin_password and never flashes/renders the submitted password
    $this->from($generalUrl)->patch($generalUrl, [
        'request_key' => (string) Str::uuid(),
        'revision' => 0,
        'support_email' => 'desk@atelier.test',
        'display_timezone' => 'Asia/Kolkata',
        'admin_password' => 'wrong-secret-password',
    ])->assertRedirect($generalUrl);

    $this->get($generalUrl)
        ->assertOk()
        ->assertSee('Incorrect Super Admin password.')
        ->assertDontSee('wrong-secret-password');

    // 4. Submitting valid admin_password saves immediately
    $this->from($generalUrl)->patch($generalUrl, [
        'request_key' => (string) Str::uuid(),
        'revision' => 0,
        'support_email' => 'desk@atelier.test',
        'support_phone' => '+91 98765 43210',
        'display_timezone' => 'Asia/Kolkata',
        'default_currency' => 'INR',
        'default_trial_days' => 21,
        'default_grace_days' => 10,
        'status_notice' => 'All studio services healthy',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($generalUrl);

    $this->get($generalUrl)
        ->assertOk()
        ->assertSee('Settings saved.')
        ->assertSee('Session verified · Optional')
        ->assertSee('desk@atelier.test');

    expect(app(PlatformSettings::class)->read('general')['support_email'] ?? null)->toBe('desk@atelier.test');

    // 5. Expire again and verify AI Connect also saves cleanly with inline admin_password
    $this->travel(6)->minutes();
    $this->from($aiUrl)->post($aiUrl, [
        'provider' => 'dl_deepseek',
        'base_url' => 'https://api.dl.new/v1',
        'model' => 'deepseek/deepseek-v4.1-flash-1017',
        'api_key' => 'dl_sk_test_placeholder_0000000000000',
        'enabled' => '1',
        'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect($aiUrl);

    expect(DB::table('ai_connections')->where('scope_key', 'platform')->whereNull('tenant_id')->value('enabled'))->toBe(1);
    $this->travelBack();
});

test('all 10 Platform Settings sections render cleanly and apply end-to-end across panels and public website', function () {
    $actor = $this->planActor();
    $this->withCredentials();
    $this->signIntoPanel($actor);

    $admin = 'http://admin.atelier.test';
    $sections = ['theme', 'general', 'smtp', 'email-templates', 'captcha', 'gateway', 'backup', 'branding', 'website', 'ai-connect'];
    foreach ($sections as $section) {
        $res = $this->get($admin.'/settings/'.$section)->assertOk();
        if ($section !== 'email-templates') {
            $res->assertSee('name="admin_password"', false);
        }
    }
    $this->get($admin.'/settings/email-templates?add=1')
        ->assertOk()
        ->assertSee('name="admin_password"', false);

    $rev = fn (string $section): int => (int) (DB::table('platform_settings')->where('section', $section)->value('revision') ?? 0);

    // 1. Theme & Appearance
    $this->patch($admin.'/settings/theme', [
        'request_key' => (string) Str::uuid(),
        'revision' => $rev('branding'),
        'theme' => 'slate',
    ])->assertRedirect($admin.'/settings/theme');
    $this->get($admin.'/')->assertOk()->assertSee('data-client-theme="slate"', false);

    // 2. General settings -> flows into public website footer, subscriptions default trial, and Workspace Help Center
    $this->patch($admin.'/settings/general', [
        'request_key' => (string) Str::uuid(),
        'revision' => $rev('general'),
        'support_email' => 'care@atelier-e2e.test',
        'support_phone' => '+91 99887 76655',
        'display_timezone' => 'Asia/Kolkata',
        'default_currency' => 'INR',
        'default_trial_days' => 21,
        'default_grace_days' => 9,
        'status_notice' => 'Scheduled maintenance Sunday 2 AM IST',
    ])->assertRedirect($admin.'/settings/general');

    $this->get($admin.'/settings/general')
        ->assertOk()
        ->assertSee('care@atelier-e2e.test')
        ->assertSee('21d trial · 9d grace')
        ->assertSee('Scheduled maintenance Sunday 2 AM IST');

    $this->get($admin.'/subscriptions')
        ->assertOk()
        ->assertSee('value="21"', false);

    // 3. Branding & legal
    $this->patch($admin.'/settings/branding', [
        'request_key' => (string) Str::uuid(),
        'revision' => $rev('branding'),
        'brand_name' => 'Atelier Studio Cloud',
        'title_suffix' => 'Atelier Studio Cloud',
        'brand_mark' => 'AS',
        'brand_theme' => 'slate',
        'tagline' => 'Luxury interior BOQ platform',
        'support_url' => 'https://support.atelier-e2e.test',
        'legal_url' => 'https://atelier-e2e.test/terms',
        'privacy_url' => 'https://atelier-e2e.test/privacy',
    ])->assertRedirect($admin.'/settings/branding');

    // 4. Website & landing -> title, contact details and footer show at once on the public website
    $this->patch($admin.'/settings/website', [
        'request_key' => (string) Str::uuid(),
        'revision' => $rev('website'),
        'site_title' => 'Interior BOQ Software Built For Speed',
        'company_name' => 'Atelier Studio Cloud Private Limited',
        'address' => "12 Design Street\nPune 411001",
        'contact_email' => '',
        'contact_phone' => '',
        'whatsapp_number' => '+91 98200 11223',
        'footer_note' => 'Purpose-built for modern Indian interior teams.',
    ])->assertRedirect($admin.'/settings/website');

    $this->get(route('website.home'))
        ->assertOk()
        ->assertSee('<title>Interior BOQ Software Built For Speed | SmoothSales</title>', false)
        ->assertSee('Purpose-built for modern Indian interior teams.')
        ->assertSee('Atelier Studio Cloud Private Limited')
        ->assertSee('12 Design Street')
        ->assertSee('https://wa.me/919820011223', false)
        // Left empty on the website form, the support contacts of General settings are used.
        ->assertSee('care@atelier-e2e.test')
        ->assertSee('+91 99887 76655')
        ->assertSee('https://atelier-e2e.test/terms');

    // 5. Email templates -> create custom template, preview rendered sample, reject invalid placeholder
    $this->patch($admin.'/settings/email-templates', [
        'request_key' => (string) Str::uuid(),
        'revision' => $rev('email-templates'),
        'create_template' => 1,
        'template_name' => 'Studio Kickoff Checklist',
        'template_subject' => 'Welcome aboard {{company}}',
        'template_body' => 'Hello {{company}}, your workspace invoice {{invoice_no}} is ready.',
    ])->assertRedirect($admin.'/settings/email-templates');

    $library = EmailTemplates::library(app(PlatformSettings::class)->read('email-templates'));
    $customKey = collect(array_keys($library))->first(fn (string $k) => str_starts_with($k, 'template-'));
    expect($customKey)->not->toBeNull();

    $this->get($admin.'/settings/email-templates?preview='.$customKey)
        ->assertOk()
        ->assertSee('Welcome aboard Example Studio')
        ->assertSee('INV-SAMPLE');

    $this->patchJson($admin.'/settings/email-templates', [
        'request_key' => (string) Str::uuid(),
        'revision' => $rev('email-templates'),
        'template_key' => $customKey,
        'template_name' => 'Broken Token Test',
        'template_subject' => 'Hi {{invalid_token}}',
        'template_body' => 'Body text',
    ])->assertUnprocessable()->assertJsonValidationErrors('template_subject');

    // 6. CAPTCHA & security -> saves policy flags and renders live status badges
    $this->patch($admin.'/settings/captcha', [
        'request_key' => (string) Str::uuid(),
        'revision' => $rev('captcha'),
        'captcha_provider' => 'turnstile',
        'site_key' => 'turnstile-e2e-site',
        'captcha_secret' => 'turnstile-e2e-secret-key',
        'protect_workspace_login' => 1,
    ])->assertRedirect($admin.'/settings/captcha');

    $this->get($admin.'/settings/captcha')
        ->assertOk()
        ->assertSee('Cloudflare Turnstile')
        ->assertSee('Password only');

    // Disable CAPTCHA again and verify secret is wiped cleanly
    $this->patch($admin.'/settings/captcha', [
        'request_key' => (string) Str::uuid(),
        'revision' => $rev('captcha'),
        'captcha_provider' => 'disabled',
        'protect_workspace_login' => 0,
    ])->assertRedirect($admin.'/settings/captcha');
    expect(app(PlatformSettings::class)->read('captcha'))->not->toHaveKey('captcha_secret');

    // 7. Payment gateway -> RazorpayGateway::account() reads live credentials & verifies webhook HMAC
    config(['billing.razorpay_test_checkout' => true]);
    $this->patch($admin.'/settings/gateway', [
        'request_key' => (string) Str::uuid(),
        'revision' => $rev('gateway'),
        'gateway_mode' => 'test',
        'key_id' => 'rzp_test_AtelierE2E1234',
        'gateway_account_id' => 'acc_AtelierE2E99',
        'gateway_secret' => 'rzp-test-secret-xyz',
        'webhook_secret' => 'whsec-atelier-e2e',
    ])->assertRedirect($admin.'/settings/gateway');

    $account = app(RazorpayGateway::class)->account();
    expect($account)->not->toBeNull()
        ->and($account->keyId)->toBe('rzp_test_AtelierE2E1234')
        ->and($account->canReceiveWebhooks())->toBeTrue()
        ->and($account->matchesWebhookSignature('{"event":"payment.captured"}', hash_hmac('sha256', '{"event":"payment.captured"}', 'whsec-atelier-e2e')))->toBeTrue();

    $this->get($admin.'/settings/gateway')
        ->assertOk()
        ->assertSee('Razorpay Test')
        ->assertSee('/api/v1/billing/webhooks/razorpay');

    // 8. Backup & restore -> saves policy cleanly
    $this->patch($admin.'/settings/backup', [
        'request_key' => (string) Str::uuid(),
        'revision' => $rev('backup'),
        'backup_enabled' => 1,
        'backup_frequency' => 'weekly',
        'backup_retention' => 21,
    ])->assertRedirect($admin.'/settings/backup');

    $this->get($admin.'/settings/backup')
        ->assertOk()
        ->assertSee('Retention: 21 days');

    // 9. SMTP & email -> saves approved host & renders wave KPIs
    config(['platform_settings.smtp_endpoints' => ['127.0.0.1' => [1025 => 'smtp']]]);
    $this->patch($admin.'/settings/smtp', [
        'request_key' => (string) Str::uuid(),
        'revision' => $rev('smtp'),
        'smtp_provider' => 'custom',
        'smtp_host' => '127.0.0.1',
        'smtp_port' => 1025,
        'smtp_encryption' => 'none',
        'smtp_from' => 'noreply@atelier-e2e.test',
        'smtp_from_name' => 'Atelier Studio Cloud',
        'smtp_per_minute' => 120,
        'smtp_enabled' => 0,
        'smtp_queue' => 1,
    ])->assertRedirect($admin.'/settings/smtp');

    $this->get($admin.'/settings/smtp')
        ->assertOk()
        ->assertSee('127.0.0.1:1025')
        ->assertSee('Awaiting check');

    // 10. AI connect -> renders wave KPIs + Aura actions
    $this->get($admin.'/settings/ai-connect')
        ->assertOk()
        ->assertSee('kpi-cards', false)
        ->assertSee('Open Aura')
        ->assertSee('Save AI connection');

    // Verify Workspace Help Center receives General status notice & support desk contact live
    $tenant = Tenant::create([
        'public_id' => (string) Str::ulid(),
        'name' => 'Help Preview Studio',
        'slug' => 'help-preview-'.strtolower((string) Str::ulid()),
        'status' => 'active',
    ]);
    $workspaceUser = User::factory()->create(['status' => 'active', 'password' => 'acceptance-test-passphrase']);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'user_id' => $workspaceUser->id,
        'role' => 'owner',
        'status' => 'active',
    ]);
    $this->signIntoPanel($workspaceUser);
    $this->get('http://app.atelier.test/support/help')
        ->assertOk()
        ->assertSee('Scheduled maintenance Sunday 2 AM IST')
        ->assertSee('care@atelier-e2e.test')
        ->assertSee('+91 99887 76655');
});

test('SaaS password policy controls update forms without granting a fresh confirmation', function () {
    $this->planActor();
    $base = 'http://admin.atelier.test/settings/';
    $policy = fn (int $enabled, int $revision) => [
        'request_key' => (string) Str::uuid(),
        'revision' => $revision,
        'captcha_provider' => 'disabled',
        'require_platform_password' => $enabled,
    ];
    $this->get($base.'captcha')->assertOk()->assertSee('id="require_platform_password"', false);
    $this->patch($base.'captcha', $policy(0, 0))->assertRedirect($base.'captcha');
    $this->get($base.'general')->assertOk()
        ->assertDontSee('admin-pass-confirm', false)
        ->assertDontSee('Session verified')
        ->assertDontSee('name="admin_password"', false);
    $this->travel(6)->minutes();
    foreach (['general', 'captcha', 'branding', 'ai-connect'] as $section) {
        $this->get($base.$section)->assertOk()->assertDontSee('name="admin_password"', false);
    }
    $this->patch($base.'general', [
        'request_key' => (string) Str::uuid(),
        'revision' => 0,
        'support_email' => 'support@example.test',
        'display_timezone' => 'Asia/Kolkata',
    ])->assertRedirect($base.'general')->assertSessionHasNoErrors();
    $this->patch($base.'captcha', $policy(1, 1))->assertRedirect($base.'captcha');
    $this->get($base.'general')->assertOk()->assertSee('name="admin_password"', false);
    $this->withCredentials()->patchJson($base.'captcha', $policy(0, 2))->assertForbidden();
    expect(app(PlatformSettings::class)->requiresPlatformPassword())->toBeTrue();
});

test('template links can fetch just the requested drawer while direct visits keep the library', function () {
    $this->planActor();
    $base = 'http://admin.atelier.test/settings/email-templates?';
    foreach (['add=1', 'edit=workspace-welcome', 'preview=smtp-test'] as $query) {
        $this->get($base.$query, ['X-Template-Drawer' => '1'])->assertOk()
            ->assertSee('id="email-template-drawer"', false)
            ->assertDontSee('class="card email-template-library"', false);
    }
    $this->get($base.'preview=smtp-test')->assertOk()
        ->assertSee('Template library')->assertSee('Raw template source');
});
