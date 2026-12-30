<?php

namespace App\Domain\Identity\Notifications;

use App\Domain\Identity\Panel;
use App\Support\MailPage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class PanelVerifyEmail extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [5, 30, 120];

    public function __construct(public Panel $panel)
    {
        $this->onQueue('notifications')->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = URL::temporarySignedRoute($this->panel->value.'.verification.verify', now()->addMinutes(30), ['publicId' => $notifiable->public_id, 'hash' => sha1($notifiable->getEmailForVerification())]);

        $brand = $this->panel === Panel::Workspace ? MailPage::member($notifiable->email) : MailPage::brand();

        return (new MailMessage)->view('emails.notice', ['brand' => $brand])->subject('Verify your '.MailPage::brand()['name'].' email')->line('Confirm your email address to secure your account.')->action('Verify email', $url)->line('This signed link expires in 30 minutes.');
    }
}
