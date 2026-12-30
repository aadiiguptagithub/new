<?php

namespace App\Domain\Platform\Jobs;

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\EmailTemplates;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\PlatformSmtp;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Throwable;

class TestPlatformSmtp implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 20;

    public array $backoff = [10, 30, 120];

    public function __construct(public string $check)
    {
        $this->onQueue('notifications')->afterCommit();
    }

    public function handle(PlatformSettings $settings): void
    {
        $row = DB::table('platform_mail_checks')->where('public_id', $this->check)->where('status', 'queued')->first();
        if ($row === null) {
            $this->settleInterruptedDelivery();

            return;
        }
        $actor = PlatformUser::query()->where('id', $row->actor_id)->where('status', 'active')->where('role', 'owner')->first();
        $transport = $settings->read('smtp');
        $scheme = $settings->smtpScheme($transport);
        if ($actor === null || ! $actor->hasVerifiedEmail() || $scheme === null
            || ($row->configuration_key !== null && ! hash_equals($row->configuration_key, $settings->smtpConfigurationKey($transport)))) {
            $this->failed();

            return;
        }
        $template = EmailTemplates::library($settings->read('email-templates'))['smtp-test'];
        $smtpSettings = app(PlatformSmtp::class);

        try {
            $mailer = Mail::build($smtpSettings->mailerConfig($transport));
            $smtp = $mailer->getSymfonyTransport();
            if (! $smtp instanceof SmtpTransport) {
                throw new RuntimeException('Unexpected SMTP transport.');
            }
            $smtp->start();
        } catch (Throwable) {
            throw new RuntimeException('SMTP test delivery failed.');
        }

        // Reserve the handoff before sending. An interrupted handoff must never resend automatically.
        $check = DB::table('platform_mail_checks')->where('id', $row->id);
        if ((clone $check)->where('status', 'queued')->update(['status' => 'sending', 'updated_at' => now()]) !== 1) {
            return;
        }

        try {
            $sender = $smtpSettings->sender($transport);
            $sent = $mailer->raw($template['body'], function ($message) use ($actor, $sender, $template, $transport) {
                $message->to($actor->email)->from($sender->getAddress(), $sender->getName())->subject($template['subject']);
                if (isset($transport['smtp_reply_to'])) {
                    $message->replyTo($transport['smtp_reply_to']);
                }
            });
            $status = $sent !== null ? 'sent' : 'failed';
        } catch (Throwable) {
            $status = 'uncertain';
        }

        $check->where('status', 'sending')->update(['status' => $status, 'updated_at' => now()]);
    }

    public function failed(): void
    {
        DB::table('platform_mail_checks')->where('public_id', $this->check)->where('status', 'queued')->update(['status' => 'failed', 'updated_at' => now()]);
        $this->settleInterruptedDelivery();
    }

    private function settleInterruptedDelivery(): void
    {
        DB::table('platform_mail_checks')->where('public_id', $this->check)->where('status', 'sending')
            ->where('updated_at', '<=', now()->subSeconds($this->timeout))
            ->update(['status' => 'uncertain', 'updated_at' => now()]);
    }
}
