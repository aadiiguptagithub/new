<?php

use App\Domain\Boq\SmtpQuotationTransport;
use App\Domain\Platform\Actions\PlatformSmtp;
use App\Domain\Support\Jobs\SendSupportNotification;
use App\Domain\Support\SupportNotifications;
use App\Domain\Support\SupportTickets;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Tests\Support\EntitlementFixture;

uses(DatabaseTransactions::class, EntitlementFixture::class);

beforeEach(function () {
    $this->studio = $this->entitlementFixture(false);
    $this->studio['actor']->forceFill(['email_verified_at' => now()])->save();
    app(TenantContext::class)->set($this->studio['tenant']->id);
    $public = app(SupportTickets::class)->create($this->studio['user']->id, (string) Str::uuid(), 'Notification fixture', 'Private ticket body is never included in mail');
    $this->ticket = DB::table('support_tickets')->where('public_id', $public)->first();
    $this->notification = DB::table('support_notification_outbox')->where('ticket_id', $this->ticket->id)->where('actor_id', $this->studio['actor']->id)->firstOrFail();
});

afterEach(function () {
    app(TenantContext::class)->clear();
});

test('D5-J readiness failure is retriable without losing the support event and successful retry is idempotent', function () {
    $ready = Mockery::mock(SmtpQuotationTransport::class);
    $ready->shouldReceive('ready')->once()->andReturnFalse();
    $smtp = Mockery::mock(PlatformSmtp::class);
    $smtp->shouldNotReceive('send');
    $job = new SendSupportNotification($this->studio['tenant']->id, $this->notification->public_id);
    expect(fn () => $job->handle(app(SupportNotifications::class), $smtp, $ready, app(TenantContext::class)))->toThrow(RuntimeException::class);
    expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
    app(TenantContext::class)->set($this->studio['tenant']->id);
    expect(app(SupportNotifications::class)->query()->where('id', $this->notification->id)->value('state'))->toBe('pending');
    expect(DB::table('support_messages')->where('ticket_id', $this->ticket->id)->count())->toBe(1);
    $ready = Mockery::mock(SmtpQuotationTransport::class);
    $ready->shouldReceive('ready')->once()->andReturnTrue();
    $smtp = Mockery::mock(PlatformSmtp::class);
    $smtp->shouldReceive('send')->once()->with(Mockery::on(fn ($message) => ! str_contains($message->getTextBody(), 'Private ticket body')))
        ->andReturnUsing(fn ($message) => new SentMessage($message, Envelope::create($message)));
    $job->handle(app(SupportNotifications::class), $smtp, $ready, app(TenantContext::class));
    $job->handle(app(SupportNotifications::class), $smtp, $ready, app(TenantContext::class));
    expect(DB::table('support_notification_outbox')->where('id', $this->notification->id)->value('state'))->toBe('sent');
    expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
});

test('D5-J ambiguous SMTP handoff is retained as uncertain and never automatically replayed', function () {
    $ready = Mockery::mock(SmtpQuotationTransport::class);
    $ready->shouldReceive('ready')->once()->andReturnTrue();
    $smtp = Mockery::mock(PlatformSmtp::class);
    $smtp->shouldReceive('send')->once()->andThrow(new RuntimeException('Synthetic transport interruption'));
    $job = new SendSupportNotification($this->studio['tenant']->id, $this->notification->public_id);
    $job->handle(app(SupportNotifications::class), $smtp, $ready, app(TenantContext::class));
    $job->handle(app(SupportNotifications::class), $smtp, $ready, app(TenantContext::class));
    expect(DB::table('support_notification_outbox')->where('id', $this->notification->id)->value('state'))->toBe('uncertain');
});

test('D5-J bounded scheduler recovery queue uniqueness and lock contention retain durable pending work', function () {
    Queue::fake([SendSupportNotification::class]);
    $lock = Cache::lock('atelier:testing:workspace-recovery', 120);
    expect($lock->get())->toBeTrue();
    try {
        $this->artisan('workspace:recover', ['--tenant' => $this->studio['tenant']->id])->assertSuccessful();
        Queue::assertNothingPushed();
    } finally {
        $lock->release();
    }
    $this->artisan('workspace:recover', ['--tenant' => $this->studio['tenant']->id])->assertSuccessful();
    $this->artisan('workspace:recover', ['--tenant' => $this->studio['tenant']->id])->assertSuccessful();
    Queue::assertPushed(SendSupportNotification::class, DB::table('support_notification_outbox')->where('ticket_id', $this->ticket->id)->count());
    expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
    $job = new SendSupportNotification($this->studio['tenant']->id, $this->notification->public_id);
    $payload = json_encode(['support_notification_key' => $job->durableKey()], JSON_THROW_ON_ERROR);
    $row = ['queue' => 'notifications', 'payload' => $payload, 'attempts' => 0, 'available_at' => time(), 'created_at' => time()];
    DB::table('jobs')->insert($row);
    expect(fn () => DB::table('jobs')->insert($row))->toThrow(QueryException::class);
});

test('D5-J exhausted safe retries and worker interruption remain explicit and keep the original message', function () {
    DB::table('support_notification_outbox')->where('id', $this->notification->id)->update(['state' => 'queued']);
    $job = new SendSupportNotification($this->studio['tenant']->id, $this->notification->public_id);
    $job->failed(new RuntimeException('Synthetic exhaustion'));
    expect(DB::table('support_notification_outbox')->where('id', $this->notification->id)->value('state'))->toBe('failed');
    DB::table('support_notification_outbox')->where('id', $this->notification->id)->update(['state' => 'sending', 'started_at' => now()->subMinutes(16)]);
    app(TenantContext::class)->set($this->studio['tenant']->id);
    app(SupportNotifications::class)->recover();
    expect(DB::table('support_notification_outbox')->where('id', $this->notification->id)->value('state'))->toBe('uncertain');
    expect(DB::table('support_messages')->where('ticket_id', $this->ticket->id)->count())->toBe(1);
});
