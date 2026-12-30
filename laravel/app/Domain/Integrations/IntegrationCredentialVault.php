<?php

namespace App\Domain\Integrations;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

final class IntegrationCredentialVault
{
    /** @var list<string> */
    public const SECRET_KEYS = [
        'access_token',
        'app_secret',
        'verify_token',
        'webhook_secret',
        'google_key',
        'oauth_client_id',
        'oauth_client_secret',
        'oauth_refresh_token',
        'oauth_access_token',
        'test_event_code',
    ];

    public const UNREADABLE = 'The saved access cannot be opened, because the APP_KEY of the server was changed. Ask the person who runs your server to add the old key to APP_PREVIOUS_KEYS, or save the access token and app secret again.';

    /** Whether something is saved that this server's APP_KEY no longer opens. */
    public function unreadable(?string $ciphertext): bool
    {
        if ($ciphertext === null || trim($ciphertext) === '') {
            return false;
        }
        try {
            Crypt::decryptString($ciphertext);

            return false;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @return array<string, string>
     */
    public function decrypt(?string $ciphertext): array
    {
        if ($ciphertext === null || trim($ciphertext) === '') {
            return [];
        }

        try {
            $raw = Crypt::decryptString($ciphertext);
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                return [];
            }
            $clean = [];
            foreach ($decoded as $key => $value) {
                if (is_string($key) && self::isAllowedSecretKey($key) && is_string($value) && $value !== '') {
                    $clean[$key] = $value;
                }
            }

            return $clean;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Merge incoming non-empty secrets over existing secrets and encrypt.
     * Pass explicit null in $incoming with $allowClearKeys to clear specific secrets.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $incoming
     * @param  list<string>  $allowClearKeys
     */
    public function mergeAndEncrypt(array $existing, array $incoming, array $allowClearKeys = []): ?string
    {
        $merged = [];
        foreach ($existing as $key => $val) {
            if (self::isAllowedSecretKey($key) && is_string($val) && $val !== '') {
                $merged[$key] = $val;
            }
        }

        foreach ($incoming as $key => $value) {
            if (! self::isAllowedSecretKey($key)) {
                continue;
            }
            $trimmed = is_string($value) ? trim($value) : '';
            if ($trimmed !== '') {
                $merged[$key] = $trimmed;
            } elseif (in_array($key, $allowClearKeys, true)) {
                unset($merged[$key]);
            }
        }

        if ($merged === []) {
            return null;
        }

        ksort($merged);

        return Crypt::encryptString(json_encode($merged, JSON_THROW_ON_ERROR));
    }

    private static function isAllowedSecretKey(string $key): bool
    {
        return in_array($key, self::SECRET_KEYS, true)
            || preg_match('/\Apage_token_\d{1,25}\z/', $key) === 1;
    }

    /**
     * Return safe masked summaries (never plain secrets) for UI display.
     *
     * @param  array<string, string>  $secrets
     * @return array<string, array{present: bool, masked: string}>
     */
    public function maskedSummary(array $secrets): array
    {
        $summary = [];
        foreach (self::SECRET_KEYS as $key) {
            $val = $secrets[$key] ?? '';
            $summary[$key] = [
                'present' => $val !== '',
                'masked' => $val !== '' ? self::mask($val) : '',
            ];
        }

        return $summary;
    }

    public static function mask(string $secret): string
    {
        $len = strlen($secret);
        if ($len <= 6) {
            return '••••••••';
        }

        return substr($secret, 0, 3).'••••••••'.substr($secret, -4);
    }

    public static function generateSiteKey(): string
    {
        return 'ssk_'.strtolower(Str::random(24));
    }

    public static function generateToken(string $prefix = 'abq_'): string
    {
        return $prefix.bin2hex(random_bytes(18));
    }
}
