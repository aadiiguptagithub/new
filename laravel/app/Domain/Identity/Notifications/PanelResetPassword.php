<?php

namespace App\Domain\Identity\Notifications;

use App\Domain\Identity\Panel;
use App\Support\MailPage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PanelResetPassword extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [5, 30, 120];

    public function __construct(public string $token, public Panel $panel)
    {
        $this->onQueue('notifications')->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = route($this->panel->value.'.password.reset', ['token' => $this->token, 'email' => $notifiable->email]);

        $brand = $this->panel === Panel::Workspace ? MailPage::member($notifiable->email) : MailPage::brand();
        $mail = (new MailMessage)->view('emails.notice', ['brand' => $brand]);
        // A co-worker added a moment ago asked for nothing: the same link sets their first password.
        if ($this->panel === Panel::Workspace && ! $notifiable->hasVerifiedEmail()) {
            return $mail->subject('Set your password for '.$brand['name'])->line('Hi '.$notifiable->name.',')
                ->line('An account was made for you with '.$notifiable->email.'. Choose your password to start.')
                ->action('Set password', $url)
                ->line('This link works once and expires in 30 minutes. After that, open the sign-in page and choose "Forgot password?" to get a new one.');
        }

        return $mail->subject('Reset your '.MailPage::brand()['name'].' password')->line('A password reset was requested for your '.$this->panel->label().' account.')->action('Reset password', $url)->line('This link expires in 30 minutes and can be used once. If you did not request it, no action is needed.');
    }
}
