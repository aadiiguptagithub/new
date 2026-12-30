<?php

namespace App\Domain\Platform\Actions;

use App\Support\MailPage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Throwable;

class PlatformSmtp implements TransportInterface
{
    public function __construct(private PlatformSettings $settings) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($message instanceof Email) {
            MailPage::dress($message);
        }
        $values = $this->settings->read('smtp');
        if (! ($values['smtp_enabled'] ?? false)) {
            $fallback = config('mail.platform_fallback');
            if (app()->isProduction() && in_array($fallback, ['log', 'array'], true)) {
                throw new TransportException('Configure an outbound mailer before sending platform email.');
            }

            return Mail::mailer($fallback)->getSymfonyTransport()->send($message, $envelope);
        }
        if (! $message instanceof Email || ! $this->settings->smtpVerified($values)) {
            throw new TransportException('Shared SMTP requires verified settings.');
        }

        $message = clone $message;
        $sender = $this->sender($values);
        $message->from($sender);
        $message->getHeaders()->remove('Sender');
        $message->getHeaders()->remove('Return-Path');
        if (isset($values['smtp_reply_to'])) {
            $message->replyTo($values['smtp_reply_to']);
        }
        $envelope = new Envelope($sender, ($envelope ?? Envelope::create($message))->getRecipients());

        $cache = Cache::store('database');
        $window = 'atelier:'.config('app.env').':smtp:'.now()->format('YmdHi');
        $cache->add($window, 0, 120);
        $attempts = $cache->increment($window, count($envelope->getRecipients()));
        if ($attempts === false || $attempts > ($values['smtp_per_minute'] ?? 60)) {
            throw new TransportException('The shared SMTP sending limit was reached.');
        }

        try {
            return Mail::build($this->mailerConfig($values))->getSymfonyTransport()->send($message, $envelope);
        } catch (Throwable) {
            throw new TransportException('Shared SMTP delivery failed.');
        }
    }

    public function mailerConfig(array $values): array
    {
        $host = $values['smtp_host'];
        $scheme = $this->settings->smtpScheme($values);

        return ['transport' => 'smtp', 'host' => $host, 'port' => (int) $values['smtp_port'], 'scheme' => $scheme,
            'require_tls' => ! $this->settings->localSmtp($host) || ($values['smtp_encryption'] ?? null) === 'tls',
            'auto_tls' => ($values['smtp_encryption'] ?? null) !== 'none', 'timeout' => 8,
            'username' => $values['smtp_user'] ?? null, 'password' => $values['smtp_password'] ?? null];
    }

    public function sender(array $values): Address
    {
        return new Address($values['smtp_from'] ?? config('mail.from.address'), $values['smtp_from_name'] ?? config('mail.from.name'));
    }

    public function __toString(): string
    {
        return 'platform-smtp';
    }
}
