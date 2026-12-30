<?php

namespace App\Domain\Tenancy\Notifications;

use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Support\MailPage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * Emails the 4-digit PIN that the SaaS Admin issued to a workspace. The PIN is read when the mail
 * is sent, so it is never stored with the queued job and a late email always carries the current PIN.
 */
class WorkspacePinIssued extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    public function __construct(public int $tenantId, public bool $changed = false)
    {
        $this->onQueue('notifications')->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** A company that was deleted or suspended before the mail went out gets no PIN. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return DB::table('tenants')->where('id', $this->tenantId)->where('status', 'active')->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $brand = MailPage::team($this->tenantId);

        return (new MailMessage)
            ->subject(($this->changed ? 'New workspace PIN for ' : 'Your workspace PIN for ').$brand['name'])
            ->view('emails.workspace-pin', [
                'brand' => $brand,
                'changed' => $this->changed,
                'workspacePin' => app(WorkspaceDeviceToken::class)->ensureTenantToken($this->tenantId)['token'],
                'loginUrl' => route('workspace.login'),
            ]);
    }
}
