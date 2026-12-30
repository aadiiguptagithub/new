<?php

namespace App\Domain\Identity\Notifications;

use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\EmailTemplates;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Support\MailPage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

class AccountInvitation extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [5, 30, 120];

    private ?string $company = null;

    public function __construct(public Panel $panel, public string $invitationId, private string $token, ?string $company = null)
    {
        $this->company = $company;
        $this->onQueue('notifications')->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->view('emails.notice');
        $template = $this->company === null ? null : (app(PlatformSettings::class)->read('email-templates')['library']['workspace-welcome'] ?? null);
        if ($template === null) {
            $mail->subject('Your '.MailPage::brand()['name'].' invitation')->line('You have been invited to set up access to '.$this->panel->label().'.');
        } else {
            $company = preg_replace('/[\r\n]+/', ' ', (string) $this->company);
            $bindings = ['company' => $company];
            $mail->subject(EmailTemplates::render($template['subject'], $bindings))
                ->line(EmailTemplates::render($template['body'], $bindings));
        }

        $pin = $this->workspacePin();
        if ($pin !== null) {
            $mail->line('Your workspace PIN is '.$pin.'. You will be asked for it once when you sign in on a new device.');
        }

        return $mail
            ->action('Accept invitation', route($this->panel->value.'.invitation.show', ['invitation' => $this->invitationId]).'#'.$this->token)
            ->line('This single-use invitation expires in 24 hours.');
    }

    /** Read when the mail is sent, so the queued job never holds the PIN and a late email is still right. */
    private function workspacePin(): ?string
    {
        if ($this->panel !== Panel::Workspace) {
            return null;
        }
        $tenant = DB::table('account_invitations')->where('public_id', $this->invitationId)->value('tenant_id');

        return is_numeric($tenant) ? app(WorkspaceDeviceToken::class)->ensureTenantToken((int) $tenant)['token'] : null;
    }
}
