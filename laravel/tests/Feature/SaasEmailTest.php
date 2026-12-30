<?php

use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\SaasEmails;
use App\Support\DisplayTime;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('SaaS renewal and suspension notifications are queued once and delivered to the verified owner', function () {
    $this->freezeTime();
    ['tenant' => $tenant, 'actor' => $actor, 'user' => $owner] = $this->entitlementFixture();
    config(['mail.default' => 'array']);
    $end = now()->addDays(5);
    DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->update([
        'status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => $end, 'grace_ends_at' => $end,
    ]);
    $this->artisan('renewals:refresh')->assertSuccessful();
    $this->artisan('renewals:refresh')->assertSuccessful();
    $outbox = DB::table('saas_email_outbox')->where('tenant_id', $tenant->id);
    expect((clone $outbox)->where('template', 'subscription-renewal')->count())->toBe(1);
    $this->artisan('platform:send-saas-emails')->assertSuccessful();
    $this->assertDatabaseHas('saas_email_outbox', ['tenant_id' => $tenant->id, 'template' => 'subscription-renewal', 'state' => 'sent']);
    $this->signIntoPanel($actor);
    $url = 'http://admin.atelier.test/companies/'.$tenant->public_id.'/status';
    $payload = ['status' => 'suspended', 'revision' => $tenant->fresh()->revision, 'request_key' => (string) Str::uuid()];
    $this->withCredentials()->postJson($url, $payload)->assertOk();
    $this->postJson($url, $payload)->assertOk();
    expect((clone $outbox)->where('template', 'account-suspension')->count())->toBe(1);
    $this->artisan('platform:send-saas-emails')->assertSuccessful();
    $this->artisan('platform:send-saas-emails')->assertSuccessful();
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    $owned = $messages->filter(fn ($message) => $message->getOriginalMessage()->getTo()[0]->getAddress() === $owner->email)->values();
    expect($owned)->toHaveCount(2)
        ->and($owned[0]->getOriginalMessage()->getSubject())->toContain(DisplayTime::format($end, 'd F Y'))
        ->and($owned[1]->getOriginalMessage()->getTextBody())->toContain($tenant->name);
});

test('SaaS mail does not replay interrupted SMTP handoffs', function () {
    ['tenant' => $tenant] = $this->entitlementFixture(false);
    $emails = app(SaasEmails::class);
    $emails->enqueue($tenant->id, 'subscription-invoice', 'fixture-invoice', ['invoice_no' => 'fixture-invoice']);
    DB::table('saas_email_outbox')->where('tenant_id', $tenant->id)->update(['state' => 'sending', 'updated_at' => now()->subMinutes(16)]);
    $this->artisan('platform:send-saas-emails')->assertSuccessful();
    $this->assertDatabaseHas('saas_email_outbox', ['tenant_id' => $tenant->id, 'state' => 'uncertain']);
});

test('SaaS mail waits for a mail server and leaves once there is one', function (string $environment, string $fallback, int $days, string $state) {
    ['tenant' => $tenant] = $this->entitlementFixture();
    DB::table('saas_email_outbox')->where('state', 'pending')->update(['state' => 'skipped']);
    config(['mail.default' => 'array', 'mail.platform_fallback' => $fallback]);
    app(SaasEmails::class)->planChanged($tenant->id, 'Starter', 'Studio Pro', 'wait', 1);
    $now = fn (): ?string => DB::table('saas_email_outbox')->where('tenant_id', $tenant->id)->value('state');

    $before = app()->environment();
    app()->detectEnvironment(fn (): string => $environment);
    try {
        app(SaasEmails::class)->deliver(app(PlatformSettings::class));
        expect($now())->toBe($environment === 'production' && $fallback === 'log' ? 'pending' : 'sent');
        $this->travel($days)->days();
        config(['mail.platform_fallback' => 'smtp']);
        app(SaasEmails::class)->deliver(app(PlatformSettings::class));
        expect($now())->toBe($state);
    } finally {
        app()->detectEnvironment(fn (): string => $before);
    }
})->with([
    'no SMTP on the live server, switched on the next day' => ['production', 'log', 1, 'sent'],
    'no SMTP on the live server for a week' => ['production', 'log', 7, 'skipped'],
    'the server has its own mailer' => ['production', 'smtp', 0, 'sent'],
    'on a test computer' => ['local', 'log', 0, 'sent'],
]);
