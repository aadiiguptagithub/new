<?php

namespace App\Domain\Support;

use App\Domain\Boq\SmtpQuotationTransport;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\PlatformSmtp;
use App\Domain\Support\Jobs\SendSupportNotification;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Throwable;

class SupportNotifications
{
    public function __construct(private TenantContext $context) {}

    public function query(): Builder
    {
        return DB::table('support_notification_outbox')->where('tenant_id', $this->context->id());
    }

    public function enqueue(object $ticket, int $event, Panel $origin): void
    {
        $panel = $origin === Panel::Workspace ? Panel::Platform : Panel::Workspace;
        if ($panel === Panel::Platform) {
            $recipients = $ticket->assigned_to !== null
                ? PlatformUser::query()->where('status', 'active')->whereIn('role', ['owner', 'support'])->whereKey($ticket->assigned_to)->pluck('id')
                : collect();
            if ($recipients->isEmpty()) {
                $recipients = PlatformUser::query()->where('status', 'active')->whereIn('role', ['owner', 'support'])->orderBy('id')->limit(20)->pluck('id');
            }
        } else {
            $recipients = DB::table('memberships')->where('tenant_id', $ticket->tenant_id)->where('status', 'active')->where('role', 'owner')->orderBy('id')->limit(100)->pluck('user_id');
        }
        foreach ($recipients as $actor) {
            DB::table('support_notification_outbox')->insertOrIgnore(['public_id' => (string) Str::ulid(), 'tenant_id' => $ticket->tenant_id, 'ticket_id' => $ticket->id,
                'event_id' => $event, 'panel' => $panel->value, 'actor_id' => $actor, 'state' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function recover(): int
    {
        $this->query()->where('state', 'sending')->where('started_at', '<', now()->subMinutes(15))->update(['state' => 'uncertain', 'error_code' => 'handoff_interrupted', 'updated_at' => now()]);
        $count = 0;
        foreach ($this->query()->where(fn ($rows) => $rows->where('state', 'pending')->orWhere(fn ($rows) => $rows->where('state', 'queued')->where('queued_at', '<', now()->subMinutes(10))))->orderBy('id')->limit(50)->get(['id']) as $candidate) {
            DB::transaction(function () use ($candidate, &$count): void {
                $row = $this->query()->where('id', $candidate->id)->lockForUpdate()->firstOrFail();
                if (! in_array($row->state, ['pending', 'queued'], true) || ($row->state === 'queued' && now()->lessThan(CarbonImmutable::parse($row->queued_at)->addMinutes(10)))) {
                    return;
                }
                $job = new SendSupportNotification($row->tenant_id, $row->public_id);
                if (DB::table('jobs')->where(fn ($q) => $q->where('support_notification_key', $job->durableKey())->orWhere('payload', 'like', '%"support_notification_key":"'.addcslashes($job->durableKey(), '\\%_"').'"%'))->exists()) {
                    return;
                }
                $this->query()->where('id', $row->id)->update(['state' => 'queued', 'queued_at' => now(), 'updated_at' => now()]);
                dispatch($job);
                $count++;
            }, 3);
        }

        return $count;
    }

    public function deliver(string $public, PlatformSmtp $smtp, SmtpQuotationTransport $readiness): void
    {
        $row = $this->query()->where('public_id', $public)->first();
        if ($row === null || ! in_array($row->state, ['pending', 'queued'], true)) {
            return;
        }
        if (! $readiness->ready()) {
            $this->query()->where('id', $row->id)->whereIn('state', ['pending', 'queued'])->update(['error_code' => 'smtp_unavailable', 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
            throw new RuntimeException('Verified SMTP is unavailable; notification retained for retry.');
        }
        $recipient = $this->recipient($row);
        if ($recipient === null) {
            $this->query()->where('id', $row->id)->whereIn('state', ['pending', 'queued'])->update(['state' => 'skipped', 'error_code' => 'recipient_unavailable', 'updated_at' => now()]);

            return;
        }
        if ($this->query()->where('id', $row->id)->whereIn('state', ['pending', 'queued'])->update(['state' => 'sending', 'started_at' => now(), 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]) !== 1) {
            return;
        }
        $ticket = DB::table('support_tickets')->where('tenant_id', $this->context->id())->where('id', $row->ticket_id)->firstOrFail(['public_id']);
        $singleHost = config('tenancy.single_host');
        $host = is_string($singleHost) && $singleHost !== ''
            ? $singleHost
            : config($row->panel === 'platform' ? 'tenancy.platform_host' : 'tenancy.workspace_host');
        $scheme = app()->isProduction() ? 'https' : 'http';
        $prefix = is_string($singleHost) && $singleHost !== '' ? ($row->panel === 'platform' ? '/saas-admin' : '/app') : '';
        $port = parse_url((string) config('app.url'), PHP_URL_PORT);
        $message = (new Email)->from(config('mail.from.address'))->to($recipient)->subject('Support ticket update')
            ->text("Your support ticket has an update. Sign in to view it.\n\nOpen the ticket: ".$scheme.'://'.$host.(is_int($port) ? ':'.$port : '').$prefix.'/tickets/'.$ticket->public_id);
        $state = 'uncertain';
        try {
            if ($smtp->send($message) !== null) {
                $state = 'sent';
            }
        } catch (Throwable) {
            // A transport failure can occur after SMTP accepted the handoff. Never automatically resend it.
        }
        $this->query()->where('id', $row->id)->where('state', 'sending')->update(['state' => $state, 'sent_at' => $state === 'sent' ? now() : null,
            'error_code' => $state === 'sent' ? null : 'handoff_uncertain', 'updated_at' => now()]);
    }

    private function recipient(object $row): ?string
    {
        if ($row->panel === Panel::Platform->value) {
            return PlatformUser::query()->whereKey($row->actor_id)->where('status', 'active')->whereNotNull('email_verified_at')->whereIn('role', ['owner', 'support'])->value('email');
        }

        return DB::table('users')->join('memberships', 'memberships.user_id', '=', 'users.id')->join('tenants', 'tenants.id', '=', 'memberships.tenant_id')
            ->where('memberships.tenant_id', $this->context->id())->where('memberships.role', 'owner')->where('memberships.status', 'active')->where('tenants.status', 'active')
            ->where('users.id', $row->actor_id)->where('users.status', 'active')->whereNotNull('users.email_verified_at')->value('users.email');
    }
}
