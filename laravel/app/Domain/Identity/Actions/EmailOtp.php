<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Support\MailPage;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

class EmailOtp
{
    public const TTL_SECONDS = 600;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public const SEND_WINDOW_SECONDS = 900;

    public const MAX_SENDS_PER_WINDOW = 5;

    public function __construct(private PlatformSettings $settings) {}

    public function loginEnabled(Panel $panel): bool
    {
        $captcha = $this->settings->read('captcha');
        $key = $panel === Panel::Platform ? 'require_platform_email_otp' : 'require_workspace_email_otp';

        return (bool) ($captcha[$key] ?? false);
    }

    public function registrationEnabled(): bool
    {
        $captcha = $this->settings->read('captcha');

        return (bool) ($captcha['require_registration_email_otp'] ?? false);
    }

    /**
     * @return array{expires_at: int, resend_available_at: int, masked_email: string}
     */
    public function issue(string $purpose, string $subjectKey, string $email, string $name, string $heading, bool $respectCooldown = false): array
    {
        $cache = Cache::store('database');
        $normalizedEmail = mb_strtolower(trim($email));
        $now = now()->timestamp;

        $otpKey = $this->otpCacheKey($purpose, $subjectKey);
        $existing = $cache->get($otpKey);
        if ($respectCooldown && is_array($existing) && ($existing['resend_available_at'] ?? 0) > $now) {
            $wait = (int) $existing['resend_available_at'] - $now;
            throw ValidationException::withMessages([
                'code' => "Please wait {$wait} seconds before requesting a new OTP.",
            ]);
        }

        $windowKey = $this->windowCacheKey($purpose, $normalizedEmail);
        $sentCount = (int) $cache->get($windowKey, 0);
        if ($sentCount >= self::MAX_SENDS_PER_WINDOW) {
            throw ValidationException::withMessages([
                'code' => 'Too many OTP emails requested. Please try again after 15 minutes.',
            ]);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $hash = $this->hash($purpose, $subjectKey, $code);
        $expiresAt = $now + self::TTL_SECONDS;
        $resendAvailableAt = $now + self::RESEND_COOLDOWN_SECONDS;

        $subject = $heading.' · Your verification code';
        $html = view('emails.security-otp', [
            'name' => $name !== '' ? $name : 'there',
            'heading' => $heading,
            'code' => $code,
            'minutes' => intdiv(self::TTL_SECONDS, 60),
            'brand' => $purpose === 'login:'.Panel::Workspace->value ? MailPage::member($normalizedEmail) : MailPage::brand(),
        ])->render();

        try {
            Mail::mailer('platform')->html($html, function ($message) use ($normalizedEmail, $subject): void {
                $message->to($normalizedEmail)->subject($subject);
            });
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'email' => 'Unable to send verification OTP email right now. Please verify SMTP settings or try again later.',
                'code' => 'Unable to send verification OTP email right now. Please verify SMTP settings or try again later.',
            ]);
        }

        $cache->put($otpKey, [
            'hash' => $hash,
            'attempts' => 0,
            'max_attempts' => self::MAX_ATTEMPTS,
            'expires_at' => $expiresAt,
            'resend_available_at' => $resendAvailableAt,
            'email' => $normalizedEmail,
        ], self::TTL_SECONDS);

        if ($sentCount === 0) {
            $cache->put($windowKey, 1, self::SEND_WINDOW_SECONDS);
        } else {
            $cache->put($windowKey, $sentCount + 1, self::SEND_WINDOW_SECONDS);
        }

        return [
            'expires_at' => $expiresAt,
            'resend_available_at' => $resendAvailableAt,
            'masked_email' => $this->maskEmail($normalizedEmail),
        ];
    }

    public function verify(string $purpose, string $subjectKey, string $code): bool
    {
        // One check at a time per code: parallel guesses would otherwise all read the same
        // attempt count and get more tries than MAX_ATTEMPTS allows.
        try {
            return (bool) Cache::lock($this->otpCacheKey($purpose, $subjectKey).':check', 10)
                ->block(5, fn (): bool => $this->verifyOnce($purpose, $subjectKey, $code));
        } catch (LockTimeoutException) {
            return false;
        }
    }

    private function verifyOnce(string $purpose, string $subjectKey, string $code): bool
    {
        $cache = Cache::store('database');
        $otpKey = $this->otpCacheKey($purpose, $subjectKey);
        $record = $cache->get($otpKey);
        $now = now()->timestamp;

        if (! is_array($record) || ($record['expires_at'] ?? 0) < $now) {
            $cache->forget($otpKey);

            return false;
        }

        $attempts = (int) ($record['attempts'] ?? 0);
        $maxAttempts = (int) ($record['max_attempts'] ?? self::MAX_ATTEMPTS);
        if ($attempts >= $maxAttempts) {
            $cache->forget($otpKey);

            return false;
        }

        $expected = (string) ($record['hash'] ?? '');
        $actual = $this->hash($purpose, $subjectKey, trim($code));

        if ($expected !== '' && hash_equals($expected, $actual)) {
            $cache->forget($otpKey);

            return true;
        }

        $record['attempts'] = $attempts + 1;
        $remaining = max(1, (int) $record['expires_at'] - $now);
        if ($record['attempts'] >= $maxAttempts) {
            $cache->forget($otpKey);
        } else {
            $cache->put($otpKey, $record, $remaining);
        }

        return false;
    }

    /**
     * @return array{expires_at: int, resend_available_at: int, attempts_left: int, masked_email: string}|null
     */
    public function state(string $purpose, string $subjectKey): ?array
    {
        $record = Cache::store('database')->get($this->otpCacheKey($purpose, $subjectKey));
        if (! is_array($record)) {
            return null;
        }

        return [
            'expires_at' => (int) ($record['expires_at'] ?? 0),
            'resend_available_at' => (int) ($record['resend_available_at'] ?? 0),
            'attempts_left' => max(0, (int) ($record['max_attempts'] ?? self::MAX_ATTEMPTS) - (int) ($record['attempts'] ?? 0)),
            'masked_email' => $this->maskEmail((string) ($record['email'] ?? '')),
        ];
    }

    public function clear(string $purpose, string $subjectKey): void
    {
        Cache::store('database')->forget($this->otpCacheKey($purpose, $subjectKey));
    }

    public function maskEmail(string $email): string
    {
        $email = trim($email);
        if (! str_contains($email, '@')) {
            return $email;
        }
        [$local, $domain] = explode('@', $email, 2);
        $len = mb_strlen($local);
        $masked = $len <= 2
            ? str_repeat('*', max(1, $len))
            : mb_substr($local, 0, 2).str_repeat('*', min(5, $len - 2));

        return $masked.'@'.$domain;
    }

    private function hash(string $purpose, string $subjectKey, string $code): string
    {
        return hash_hmac('sha256', $purpose.'|'.$subjectKey.'|'.$code, (string) config('app.key'));
    }

    private function otpCacheKey(string $purpose, string $subjectKey): string
    {
        return 'atelier:'.config('app.env').':email_otp:'.$purpose.':'.hash('sha256', $subjectKey);
    }

    private function windowCacheKey(string $purpose, string $normalizedEmail): string
    {
        return 'atelier:'.config('app.env').':email_otp_window:'.$purpose.':'.hash('sha256', $normalizedEmail);
    }
}
