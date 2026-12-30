<?php

namespace App\Providers;

use App\Domain\Platform\Actions\PlatformSmtp;
use App\Support\MailPage;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;

class PlatformMailServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Mail::extend('platform', fn () => $this->app->make(PlatformSmtp::class));
        // Every email leaves with the same look, and as a page and as plain text.
        Event::listen(MessageSending::class, static function (MessageSending $event): void {
            MailPage::dress($event->message);
        });
    }
}
