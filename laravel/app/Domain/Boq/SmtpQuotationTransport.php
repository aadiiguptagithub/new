<?php

namespace App\Domain\Boq;

use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\PlatformSmtp;
use App\Domain\Tenancy\TenantContext;
use App\Support\MailPage;
use RuntimeException;
use Symfony\Component\Mime\Email;

class SmtpQuotationTransport implements QuotationTransport
{
    public function ready(): bool
    {
        $settings = app(PlatformSettings::class);
        $values = $settings->read('smtp');

        return ($values['smtp_enabled'] ?? false) ? $settings->smtpVerified($values)
            : config('mail.platform_fallback') === 'smtp';
    }

    public function send(array $snapshot, string $url, string $pdf, string $reference): void
    {
        if (! $this->ready()) {
            throw new RuntimeException('Verified SMTP is required.');
        }
        $text = 'Your quotation '.$snapshot['number']." is attached. The link below shows it on the web for 7 days.\n\nView quotation: ".$url;
        $message = (new Email)->from(config('mail.from.address'))->to($snapshot['recipient']['email'])
            ->subject($snapshot['number'].' quotation '.$reference)
            ->text($text)->html(MailPage::html('Quotation '.$snapshot['number'], $text, MailPage::studio($snapshot['company'], app(TenantContext::class)->id())))
            ->attachFromPath($pdf, $snapshot['number'].'.pdf', 'application/pdf');
        if (app(PlatformSmtp::class)->send($message) === null) {
            throw new RuntimeException('SMTP did not confirm handoff.');
        }
    }
}
