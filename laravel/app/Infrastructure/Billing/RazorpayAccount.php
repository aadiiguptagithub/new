<?php

namespace App\Infrastructure\Billing;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

final readonly class RazorpayAccount
{
    public function __construct(
        public string $keyId,
        #[SensitiveParameter] private string $secret,
        public ?string $webhookAccountId,
        #[SensitiveParameter] private ?string $webhookSecret,
        private array $legacyFingerprints = [],
        public string $mode = 'test',
    ) {}

    public function fingerprint(): string
    {
        return $this->webhookAccountId === null ? hash('sha256', $this->keyId) : self::merchantFingerprint($this->webhookAccountId, $this->mode);
    }

    public static function merchantFingerprint(string $merchant, string $mode = 'test'): string
    {
        return hash('sha256', 'razorpay:'.$mode.':merchant:'.$merchant);
    }

    public function fingerprints(): array
    {
        return [$this->fingerprint(), ...$this->legacyFingerprints];
    }

    public function ownsFingerprint(string $fingerprint): bool
    {
        return in_array($fingerprint, $this->fingerprints(), true);
    }

    public function matchesCheckoutSignature(string $order, string $payment, #[SensitiveParameter] string $signature): bool
    {
        return hash_equals(hash_hmac('sha256', $order.'|'.$payment, $this->secret), $signature);
    }

    public function canReceiveWebhooks(): bool
    {
        return is_string($this->webhookAccountId) && $this->webhookAccountId !== ''
            && is_string($this->webhookSecret) && $this->webhookSecret !== '';
    }

    public function matchesWebhookSignature(string $raw, #[SensitiveParameter] string $signature): bool
    {
        return is_string($this->webhookSecret) && $this->webhookSecret !== ''
            && hash_equals(hash_hmac('sha256', $raw, $this->webhookSecret), $signature);
    }

    public function client(): PendingRequest
    {
        return Http::baseUrl('https://api.razorpay.com/v1')->acceptJson()->asJson()
            ->withBasicAuth($this->keyId, $this->secret)->withoutRedirecting()->connectTimeout(3)->timeout(8);
    }
}
